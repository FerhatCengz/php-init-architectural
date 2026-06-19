<?php
require_once __DIR__ . '/../MailDriverInterface.php';
require_once __DIR__ . '/../../Providers/Configs/ElasticEmailConfig.php';

/**
 * [SÜRÜCÜ: ELASTIC EMAIL]
 *
 * Amaç: Elastic Email v2 API'si üzerinden e-posta gönderimi.
 *
 * @solid
 *   SRP : Sadece Elastic Email iletişimi.
 *   DIP : Constructor injection ile ElasticEmailConfig alır — .env'e BAĞIMLI DEĞİL.
 *
 * Mimar Notu: Aynı request'te birden çok Elastic hesabıyla gönderim yapılabilir;
 * her hesabın kendi ApiKey/FromEmail/FromName'i kendi driver instance'ında izole.
 */
class ElasticEmailDriver implements MailDriverInterface
{
    private const API_URL = 'https://api.elasticemail.com/v2/email/send';
    private ElasticEmailConfig $config;

    /**
     * @param ElasticEmailConfig $config Hesap-bazlı config (DB'den decrypt edilmiş)
     */
    public function __construct(ElasticEmailConfig $config)
    {
        $this->config = $config;
    }

    public function getName(): string
    {
        return 'elastic';
    }

    /**
     * Hesap düzeyinde sabit FromEmail YOK; çağıran $options['fromEmail'] ile
     * tam adres iletir. Interface uyumluluğu için ilk verified domain altında
     * 'noreply@' fallback'i döner.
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
     * Hesabın Elastic Email'de doğrulanmış domain listesini döndürür.
     *
     * @return string[]
     */
    public function getVerifiedDomains(): array
    {
        return $this->config->domains;
    }

    public function send(string $to, string $subject, string $body, array $options = []): array
    {
        $fromEmail = (string) ($options['fromEmail'] ?? $this->getFromEmail());
        $fromName  = (string) ($options['fromName']  ?? $this->config->fromName);

        if ($fromEmail === '') {
            return ['success' => false, 'error' => 'Gönderici adresi belirtilmedi (fromEmail).'];
        }

        $params = [
            'apikey'   => $this->config->apiKey,
            'to'       => $to,
            'subject'  => $subject,
            'bodyHtml' => $body,
            'from'     => $fromEmail,
            'fromName' => $fromName,
        ];

        if (!empty($options['textBody'])) {
            $params['bodyText'] = $options['textBody'];
        }

        if (!empty($options['replyTo'])) {
            $params['replyTo'] = $options['replyTo'];
        }

        $hasAttachments = !empty($options['attachments']) && is_array($options['attachments']);

        try {
            $response = $hasAttachments
                ? $this->sendWithAttachments($params, $options['attachments'])
                : $this->sendSimple($params);

            if ($response['success']) {
                return [
                    'success'    => true,
                    'message_id' => $response['message_id'] ?? null,
                    'data'       => $response['data'] ?? [],
                ];
            }

            return [
                'success' => false,
                'error'   => $response['error'] ?? 'Unknown Error',
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private function sendSimple(array $params): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => self::API_URL,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        return $this->executeCurl($ch);
    }

    private function sendWithAttachments(array $params, array $attachments): array
    {
        $postFields = $params;
        $fileIndex  = 1; // Elastic Email expects attachment1, attachment2, ...

        foreach ($attachments as $attachment) {
            if (!empty($attachment['path']) && file_exists($attachment['path'])) {
                $mime  = $attachment['mime'] ?? 'application/octet-stream';
                $name  = $attachment['name'] ?? basename($attachment['path']);
                $cfile = new CURLFile($attachment['path'], $mime, $name);
                $postFields["attachment{$fileIndex}"] = $cfile;
                $fileIndex++;
            }
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => self::API_URL,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postFields, // CURLFile içeren array → multipart/form-data
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        return $this->executeCurl($ch);
    }

    /**
     * @param \CurlHandle|resource $ch
     */
    private function executeCurl($ch): array
    {
        $response = curl_exec($ch);
        $error    = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($error) {
            return ['success' => false, 'error' => "Connection Error: $error"];
        }

        $data = json_decode((string) $response, true) ?? [];

        if (isset($data['success']) && $data['success'] === false) {
            return ['success' => false, 'error' => $data['error'] ?? 'API Error'];
        }

        if ($httpCode >= 400) {
            return ['success' => false, 'error' => "HTTP $httpCode"];
        }

        return [
            'success'    => true,
            'message_id' => $data['data']['messageid'] ?? null,
            'data'       => $data,
        ];
    }

}
