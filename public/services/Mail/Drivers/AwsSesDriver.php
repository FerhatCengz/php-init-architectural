<?php
require_once __DIR__ . '/../MailDriverInterface.php';
require_once __DIR__ . '/../AwsSesRateLimiter.php';
require_once __DIR__ . '/../../Providers/Configs/AwsSesConfig.php';
require_once __DIR__ . '/../../Providers/Capabilities/SupportsSendingCapacity.php';

use Aws\Ses\SesClient;
use Aws\Exception\AwsException;

/**
 * [SÜRÜCÜ: AMAZON SES]
 *
 * Amaç: AWS SES API'si üzerinden e-posta gönderimi.
 *
 * @solid
 *   SRP : Sadece AWS SES iletişimi.
 *   DIP : Constructor injection ile AwsSesConfig alır — .env'e BAĞIMLI DEĞİL.
 *         (Önceki sürümde EnvLoader'dan okuyordu; çok-hesaplı mimariye geçişte
 *          her hesap kendi config'iyle driver instance'ı üretir.)
 *
 * Mimar Notu: Aynı request'te birden çok AWS hesabıyla gönderim yapılabilir;
 * her biri ayrı driver instance'ı olur, birbirinin kimlik bilgilerini etkilemez.
 */
class AwsSesDriver implements MailDriverInterface, SupportsSendingCapacity
{
    private ?SesClient        $client = null;
    private AwsSesConfig      $config;
    private int               $senderAccountId;
    private AwsSesRateLimiter $rateLimiter;

    /**
     * @param AwsSesConfig $config           Hesap-bazlı kimlik bilgileri (DB'den decrypt edilmiş)
     * @param int          $senderAccountId  sender_accounts.id — rate limiter izolasyonu için
     */
    public function __construct(AwsSesConfig $config, int $senderAccountId)
    {
        $this->config          = $config;
        $this->senderAccountId = $senderAccountId;
        $this->rateLimiter     = new AwsSesRateLimiter();

        try {
            $this->client = new SesClient([
                'version'     => 'latest',
                'region'      => $config->region,
                'credentials' => [
                    'key'    => $config->accessKey,
                    'secret' => $config->secretKey,
                ],
            ]);
        } catch (Exception $e) {
            Logger::error('[AWS_SES] Client başlatma hatası: ' . $e->getMessage());
        }
    }

    /**
     * AWS SES'in hesap-bazlı saniyelik gönderim limitini server-side uygular.
     * Tüm gönderim yolları (sync simple, sync raw, async) bu metodu API çağrısından
     * HEMEN ÖNCE çağırır. Aksi halde Guzzle havuzu paralel istekler bırakır ve SES
     * "Maximum sending rate exceeded" döndürür.
     */
    private function throttle(): void
    {
        $this->rateLimiter->waitForSlot(
            $this->senderAccountId,
            $this->config->maxSendRatePerSecond
        );
    }

    public function getName(): string
    {
        return 'ses';
    }

    /**
     * Hesap düzeyinde sabit FromEmail YOK (verified domain'ler birden fazla olabilir).
     * Çağıran her gönderimde $options['fromEmail'] ile tam adres geçmelidir.
     * Bu metot interface uyumluluğu için kalır; ilk verified domain altında
     * 'noreply@' adresi varsayılan olarak döner — gerçek üretimde çağıran override eder.
     */
    public function getFromEmail(): string
    {
        $firstDomain = $this->config->domains[0] ?? '';
        return $firstDomain === '' ? '' : "noreply@{$firstDomain}";
    }

    public function getFromName(): string
    {
        return $this->config->fromName;
    }

    /**
     * Hesabın AWS SES'te doğrulanmış domain listesini döndürür (UI için).
     *
     * @return string[]
     */
    public function getVerifiedDomains(): array
    {
        return $this->config->domains;
    }

    /**
     * Hesabın AWS SES gönderim limitlerini döndürür (UI bilgilendirme için).
     *
     * AWS `GetSendQuota` çağrısının sonucudur; gerçek-zamanlıya yakındır
     * (SentLast24Hours rolling 24 saat penceresidir). SES-özel bir yetenektir,
     * bu yüzden MailDriverInterface'e değil yalnızca bu driver'a aittir.
     *
     * @return array{max_24h: float, sent_24h: float, max_send_rate: float}
     * @throws RuntimeException Client başlatılamadıysa veya AWS hatası varsa
     */
    public function getSendQuota(): array
    {
        if (!$this->client) {
            throw new RuntimeException('AWS Client başlatılamadı.');
        }

        try {
            $result = $this->client->getSendQuota();

            return [
                'max_24h'       => (float) $result['Max24HourSend'],
                'sent_24h'      => (float) $result['SentLast24Hours'],
                'max_send_rate' => (float) $result['MaxSendRate'],
            ];
        } catch (AwsException $e) {
            Logger::error('[AWS_SES] GetSendQuota Hatası: ' . $e->getMessage());
            throw new RuntimeException($e->getAwsErrorMessage() ?: $e->getMessage());
        }
    }

    /**
     * SupportsSendingCapacity
     *
     * @return array{kind: string, quota: array{max_24h: float, sent_24h: float, max_send_rate: float}}
     */
    public function getSendingCapacity(): array
    {
        return [
            'kind'  => 'aws_ses',
            'quota' => $this->getSendQuota(),
        ];
    }

    public function send(string $to, string $subject, string $body, array $options = []): array
    {
        if (!$this->client) {
            return ['success' => false, 'error' => 'AWS Client Başlatılamadı'];
        }

        $fromEmail = (string) ($options['fromEmail'] ?? $this->getFromEmail());
        $fromName  = (string) ($options['fromName']  ?? $this->config->fromName);

        if ($fromEmail === '') {
            return ['success' => false, 'error' => 'Gönderici adresi belirtilmedi (fromEmail).'];
        }

        $source = '=?UTF-8?B?' . base64_encode($fromName) . "?= <$fromEmail>";

        // Ek dosya varsa RawEmail kullan
        if (!empty($options['attachments'])) {
            return $this->sendRawEmail($to, $subject, $body, $source, $options);
        }

        // Ek dosya yoksa SimpleEmail kullan (Daha hızlı ve basit)
        return $this->sendSimpleEmail($to, $subject, $body, $source, $options);
    }

    private function sendSimpleEmail(string $to, string $subject, string $body, string $source, array $options): array
    {
        try {
            $params = [
                'Destination' => [
                    'ToAddresses'  => [$to],
                    'CcAddresses'  => $options['cc']  ?? [],
                    'BccAddresses' => $options['bcc'] ?? [],
                ],
                'ReplyToAddresses' => isset($options['replyTo']) ? [$options['replyTo']] : [],
                'Source'  => $source,
                'Message' => [
                    'Body' => [
                        'Html' => ['Charset' => 'UTF-8', 'Data' => $body],
                        'Text' => ['Charset' => 'UTF-8', 'Data' => $options['textBody'] ?? strip_tags($body)],
                    ],
                    'Subject' => ['Charset' => 'UTF-8', 'Data' => $subject],
                ],
            ];

            // ConfigurationSet hesap config'inde tanımlıysa SES'e ilet (bounce/open tracking).
            if ($this->config->configurationSetName !== null) {
                $params['ConfigurationSetName'] = $this->config->configurationSetName;
            }

            $this->throttle();
            $result = $this->client->sendEmail($params);

            return [
                'success'    => true,
                'message_id' => $result['MessageId'],
                'data'       => $result->toArray(),
            ];
        } catch (AwsException $e) {
            Logger::error('[AWS_SES] Gönderim Hatası: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getAwsErrorMessage()];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private function sendRawEmail(string $to, string $subject, string $body, string $source, array $options): array
    {
        try {
            // MIME Yapısı Oluşturma
            $boundary    = uniqid((string) rand(), true);
            $rawMessage  = "To: $to\n";
            $rawMessage .= "From: $source\n";
            if (!empty($options['replyTo'])) {
                $rawMessage .= 'Reply-To: ' . $options['replyTo'] . "\n";
            }
            $rawMessage .= 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\n";
            $rawMessage .= "MIME-Version: 1.0\n";
            $rawMessage .= "Content-Type: multipart/mixed; boundary=\"$boundary\"\n\n";

            // Body
            $rawMessage .= "--$boundary\n";
            $rawMessage .= "Content-Type: text/html; charset=UTF-8\n";
            $rawMessage .= "Content-Transfer-Encoding: base64\n\n";
            $rawMessage .= chunk_split(base64_encode($body)) . "\n";

            // Attachments
            foreach ($options['attachments'] as $attachment) {
                $filename = $attachment['name'];
                $content  = '';

                if (isset($attachment['path'])) {
                    if (file_exists($attachment['path'])) {
                        $content = file_get_contents($attachment['path']);
                        if ($content === false) {
                            Logger::error('[AWS_SES] Attachment okunamadı: ' . $attachment['path']);
                            continue;
                        }
                    } else {
                        Logger::error('[AWS_SES] Attachment dosyası bulunamadı: ' . $attachment['path']);
                    }
                } elseif (isset($attachment['content'])) {
                    $content = $attachment['content']; // Base64 decoded raw content
                }

                if ($content) {
                    $rawMessage .= "--$boundary\n";
                    $rawMessage .= 'Content-Type: ' . ($attachment['mime'] ?? 'application/octet-stream') . "; name=\"$filename\"\n";
                    $rawMessage .= "Content-Description: $filename\n";
                    $rawMessage .= "Content-Disposition: attachment; filename=\"$filename\"; size=" . strlen($content) . ";\n";
                    $rawMessage .= "Content-Transfer-Encoding: base64\n\n";
                    $rawMessage .= chunk_split(base64_encode($content)) . "\n";
                }
            }

            $rawMessage .= "--$boundary--";

            $params = [
                'RawMessage'  => ['Data' => $rawMessage],
                'Source'      => $source,
                'Destinations' => array_merge([$to], $options['cc'] ?? [], $options['bcc'] ?? []),
            ];

            if ($this->config->configurationSetName !== null) {
                $params['ConfigurationSetName'] = $this->config->configurationSetName;
            }

            $this->throttle();
            $result = $this->client->sendRawEmail($params);

            return [
                'success'    => true,
                'message_id' => $result['MessageId'],
                'data'       => $result->toArray(),
            ];
        } catch (AwsException $e) {
            Logger::error('[AWS_SES] Raw Gönderim Hatası: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getAwsErrorMessage()];
        }
    }

}
