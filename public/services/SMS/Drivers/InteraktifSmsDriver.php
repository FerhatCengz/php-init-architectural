<?php

/**
 * [SÜRÜCÜ: İNTERAKTİF SMS (1sms.com.tr)]
 *
 * Amaç: Interaktif SMS HTTP API v1 ile iletişimi yönetir.
 * Tüm yetenek interface'lerini implement eder:
 *   - SmsDriverInterface          → send(), getName()
 *   - SupportsBulkSending         → sendToMany()           (1-N tipi)
 *   - SupportsPersonalizedSending → sendPersonalized()     (N-N tipi)
 *   - SupportsCreditCheck         → checkCredit()
 *   - SupportsSenderHeaders       → getDefaultHeader(), getAvailableHeaders()
 *   - SupportsDeliveryReport      → getDeliveryReport()
 *   - SupportsScheduleManagement  → cancelSending(), getCampaignList()
 *   - SupportsSendingCapacity     → getSendingCapacity()
 *
 * API Belgeleri: https://panel.1sms.com.tr (sürüm 1.1.14)
 *
 * @solid
 *   SRP : Bu class yalnızca Interaktif API iletişiminden sorumludur.
 *   DIP : Constructor injection ile InteraktifConfig alır — .env'e BAĞIMLI DEĞİL.
 *         Çok hesaplı mimaride her hesap için ayrı driver instance üretilir.
 *   LSP : SmsManager bu class yerine başka bir driver koyduğunda hiçbir
 *         çağıran kod değişmez (Liskov Substitution).
 *
 * Mimar Notu — Başlık (Header) Seçimi:
 *   - $options['header'] verilirse o kullanılır (kampanya başına seçim).
 *   - Verilmezse config->defaultHeader fallback olur.
 *   - Yeni mimari: kampanya kurulumunda sender_headers tablosundan seçim yapılır,
 *     create.php bunu $options['header'] olarak driver'a iletir.
 */

require_once __DIR__ . '/../SmsDriverInterface.php';
require_once __DIR__ . '/../Capabilities/SupportsBulkSending.php';
require_once __DIR__ . '/../Capabilities/SupportsPersonalizedSending.php';
require_once __DIR__ . '/../Capabilities/SupportsCreditCheck.php';
require_once __DIR__ . '/../Capabilities/SupportsSenderHeaders.php';
require_once __DIR__ . '/../Capabilities/SupportsDeliveryReport.php';
require_once __DIR__ . '/../Capabilities/SupportsScheduleManagement.php';
require_once __DIR__ . '/../../Providers/Configs/InteraktifConfig.php';
require_once __DIR__ . '/../../Providers/Capabilities/SupportsSendingCapacity.php';

class InteraktifSmsDriver implements
    SmsDriverInterface,
    SupportsBulkSending,
    SupportsPersonalizedSending,
    SupportsCreditCheck,
    SupportsSenderHeaders,
    SupportsDeliveryReport,
    SupportsScheduleManagement,
    SupportsSendingCapacity
{
    // ─── API Uç Noktaları ────────────────────────────────────────────────────
    private const BASE_URL      = 'https://api.1sms.com.tr/api';
    private const EP_SEND       = self::BASE_URL . '/smspost/v1';
    private const EP_CREDIT     = self::BASE_URL . '/credit/v1';
    private const EP_ORIGINATOR = self::BASE_URL . '/originator/v1';
    private const EP_DLR        = self::BASE_URL . '/dlr/v1';
    private const EP_CANCEL     = self::BASE_URL . '/cancel/v1';
    private const EP_CAMPAIGNS  = self::BASE_URL . '/campaignidlist/v1';

    // ─── Başarılı API Yanıt Kodu ─────────────────────────────────────────────
    private const SUCCESS_CODE = '00';

    // ─── cURL Zaman Aşımı Ayarları (saniye) ──────────────────────────────────
    // Mimar Notu: Bulk gönderimde tek POST yüzlerce numara içerebilir; sağlayıcının
    // kuyruğa alması 10 sn'yi aşabilir. Toplam timeout uzun tutulur ki "yavaş ama
    // cevap veren" istekler boşuna timeout olmasın. CONNECT_TIMEOUT ise "ulaşamıyorum"
    // durumunu hızlı yakalar. Gerçek cevapsızlık nadir kalır → BatchProcessor retry'i
    // mükerrer SMS riskini minimumda tutar.
    private const SEND_TIMEOUT    = 60;
    private const QUERY_TIMEOUT   = 30;
    private const CONNECT_TIMEOUT = 10;

    // ─── Hata Kodu → Türkçe Açıklama Tablosu ─────────────────────────────────
    private const ERROR_MESSAGES = [
        '77' => 'Son 2 dakika içinde aynı SMS tekrar gönderilmeye çalışıldı.',
        '78' => 'Numara zaten kara listede.',
        '79' => 'Belirtilen DLR ID bulunamadı.',
        '81' => 'Gönderim için yeterli SMS krediniz bulunmuyor.',
        '83' => 'Gönderilecek geçerli numara veya mesaj metni bulunamadı. Numaralar kara listede olabilir.',
        '84' => 'Gönderim tarihi formatı hatalı veya 1 yıldan fazla ileri bir tarih belirtildi.',
        '85' => 'Belirtilen SMS başlığı bulunamadı veya onaylanmamış.',
        '87' => 'Kullanıcı adı veya API şifresi hatalı.',
        '88' => 'İşlem gerçekleştirilemedi.',
        '89' => 'Gönderilen XML verisi parse edilemedi.',
        '91' => 'POST verisi okunamadı veya eksik.',
        '93' => 'Eksik GET parametresi.',
        '95' => 'Bu işlem GET metodu ile yapılmalıdır.',
        '97' => 'Bu işlem POST metodu ile yapılmalıdır.',
        '99' => 'Bilinmeyen sunucu hatası.',
        '60' => 'Gönderi bulunamadı.',
        '61' => 'Gönderi iptal edilemiyor (tamamlanmış veya anında gönderilmiş).',
        '62' => 'Numara kara listede değil.',
        '63' => 'Numara kalıcı kara listede, silinemez.',
    ];

    // ─── İletim Durum Kodları ─────────────────────────────────────────────────
    private const DELIVERY_STATUS = [
        '0' => 'WAITING',
        '5' => 'PENDING',
        '6' => 'FAIL',
        '9' => 'SUCCESS',
    ];

    private InteraktifConfig $config;

    /**
     * @param InteraktifConfig $config Hesap-bazlı kimlik bilgileri (DB'den decrypt edilmiş)
     */
    public function __construct(InteraktifConfig $config)
    {
        $this->config = $config;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SmsDriverInterface
    // ─────────────────────────────────────────────────────────────────────────

    public function getName(): string
    {
        return 'interaktif';
    }

    /**
     * Tek numaraya tek mesaj gönder (1-N XML yapısı ile, tek <no>).
     * $options['send_at'] ile ileri tarih, $options['header'] ile başlık override edilebilir.
     */
    public function send(string $to, string $message, array $options = []): array
    {
        return $this->sendToMany([$to], $message, $options);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SupportsBulkSending
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Aynı mesajı birden fazla numaraya gönder (1-N tipi).
     * Interaktif bu işlemi tek HTTP POST isteğiyle yapar.
     */
    public function sendToMany(array $numbers, string $message, array $options = []): array
    {
        $header = $options['header'] ?? $this->config->defaultHeader;
        $sendAt = $this->formatSendAt($options['send_at'] ?? null);

        // <gsm> bloğu içine tüm numaraları ekle
        $noTags = '';
        foreach ($numbers as $number) {
            $noTags .= '<no>' . htmlspecialchars((string) $number, ENT_XML1) . '</no>';
        }

        $xml  = $this->buildXmlHeader((string) $header, $sendAt);
        $xml .= '<message>';
        $xml .= '<gsm>' . $noTags . '</gsm>';
        $xml .= '<msg><![CDATA[' . $message . ']]></msg>';
        $xml .= '</message>';
        $xml .= '</sms>';

        return $this->postXml(self::EP_SEND, $xml);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SupportsPersonalizedSending
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Her numaraya farklı mesaj gönder (N-N tipi).
     * Interaktif bu işlemi de tek HTTP POST isteğiyle yapar.
     */
    public function sendPersonalized(array $messages, array $options = []): array
    {
        $header = $options['header'] ?? $this->config->defaultHeader;
        $sendAt = $this->formatSendAt($options['send_at'] ?? null);

        // <messages> bloğu içine her numara-mesaj çiftini ekle
        $mbTags = '';
        foreach ($messages as $item) {
            $gsm     = htmlspecialchars((string) ($item['gsm'] ?? ''), ENT_XML1);
            $message = $item['message'] ?? '';
            $mbTags .= '<mb><no>' . $gsm . '</no><msg><![CDATA[' . $message . ']]></msg></mb>';
        }

        $xml  = $this->buildXmlHeader((string) $header, $sendAt);
        $xml .= '<messages>' . $mbTags . '</messages>';
        $xml .= '</sms>';

        return $this->postXml(self::EP_SEND, $xml);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SupportsCreditCheck
    // ─────────────────────────────────────────────────────────────────────────

    public function checkCredit(): array
    {
        $response = $this->getRequest(self::EP_CREDIT, []);
        $parsed   = $this->parseSimpleResponse($response);

        if (!$parsed['success']) {
            return ['success' => false, 'credits' => null, 'error' => $parsed['error']];
        }

        return [
            'success' => true,
            'credits' => (int) $parsed['data'],
            'error'   => null,
        ];
    }

    /**
     * SupportsSendingCapacity
     *
     * @return array{kind: string, quota: array{credits: int}}
     */
    public function getSendingCapacity(): array
    {
        $result = $this->checkCredit();

        if (!($result['success'] ?? false)) {
            throw new RuntimeException($result['error'] ?? 'Kredi sorgulanamadı.');
        }

        return [
            'kind' => 'sms_credit',
            'quota' => [
                'credits' => (int) ($result['credits'] ?? 0),
            ],
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SupportsSenderHeaders
    // ─────────────────────────────────────────────────────────────────────────

    public function getDefaultHeader(): string
    {
        return $this->config->defaultHeader;
    }

    public function getAvailableHeaders(): array
    {
        $response = $this->getRequest(self::EP_ORIGINATOR, []);
        $parsed   = $this->parseSimpleResponse($response);

        if (!$parsed['success'] || empty($parsed['data'])) {
            return [];
        }

        // Yanıt formatı: "00 BASLIK1|BASLIK2|BASLIK3"
        return array_map('trim', explode('|', $parsed['data']));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SupportsDeliveryReport
    // ─────────────────────────────────────────────────────────────────────────

    public function getDeliveryReport(string $dlrId): array
    {
        $response = $this->getRequest(self::EP_DLR, ['id' => $dlrId]);

        if (empty($response)) {
            return ['success' => false, 'completed' => false, 'recipients' => [], 'error' => 'API yanıt vermedi.'];
        }

        // Bilgilendirme kodları (gönderim henüz tamamlanmadı)
        if ($response === '29') {
            return ['success' => false, 'completed' => false, 'recipients' => [], 'error' => 'SMS henüz gönderilmemiş.'];
        }
        if ($response === '27') {
            return ['success' => false, 'completed' => false, 'recipients' => [], 'error' => 'SMS gönderilirken hata oluştu.'];
        }

        // Hata kodları
        $parts = explode(' ', $response, 2);
        $code  = $parts[0];

        if ($code !== '25' && $code !== '23') {
            return [
                'success'    => false,
                'completed'  => false,
                'recipients' => [],
                'error'      => self::ERROR_MESSAGES[$code] ?? "API hatası: $code",
            ];
        }

        $completed  = ($code === '23');
        $recipients = $this->parseDlrRecipients($parts[1] ?? '');

        return [
            'success'    => true,
            'completed'  => $completed,
            'recipients' => $recipients,
            'error'      => null,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SupportsScheduleManagement
    // ─────────────────────────────────────────────────────────────────────────

    public function cancelSending(string $campaignId): array
    {
        $response = $this->getRequest(self::EP_CANCEL, ['id' => $campaignId]);
        $parsed   = $this->parseSimpleResponse($response);

        return [
            'success'    => $parsed['success'],
            'error'      => $parsed['error'],
            'error_code' => $parsed['error_code'],
        ];
    }

    public function getCampaignList(int $page = 0): array
    {
        $response = $this->getRequest(self::EP_CAMPAIGNS, ['page' => $page]);
        $parsed   = $this->parseSimpleResponse($response);

        if (!$parsed['success']) {
            return ['success' => false, 'campaign_ids' => [], 'error' => $parsed['error']];
        }

        // Yanıt formatı: "00 123|456|789"
        $ids = empty($parsed['data']) ? [] : array_map('trim', explode('|', $parsed['data']));

        return [
            'success'      => true,
            'campaign_ids' => $ids,
            'error'        => null,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PRIVATE — XML YARDIMCILARI
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Tüm SMS isteklerinde ortak olan XML başlık bloğunu üret.
     * sendDateTime opsiyoneldir; null ise XML'e eklenmez.
     */
    private function buildXmlHeader(string $header, ?string $sendDateTime): string
    {
        $xml  = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml .= '<sms>';
        $xml .= '<username>' . htmlspecialchars($this->config->username, ENT_XML1) . '</username>';
        $xml .= '<password>' . htmlspecialchars($this->config->password, ENT_XML1) . '</password>';
        $xml .= '<header>' . htmlspecialchars($header, ENT_XML1) . '</header>';
        $xml .= '<validity>' . $this->config->validity . '</validity>';

        if ($sendDateTime !== null) {
            $xml .= '<sendDateTime>' . htmlspecialchars($sendDateTime, ENT_XML1) . '</sendDateTime>';
        }

        return $xml;
    }

    /**
     * $options['send_at'] değerini Interaktif API'nin beklediği
     * "YYYY.M.D.H.i.s" formatına dönüştür.
     */
    private function formatSendAt(mixed $sendAt): ?string
    {
        if (empty($sendAt)) {
            return null;
        }

        try {
            $dt = ($sendAt instanceof DateTime)
                ? $sendAt
                : new DateTime((string) $sendAt);

            // Interaktif formatı: nokta ile ayrılmış, sıfır dolgusuz
            return implode('.', [
                $dt->format('Y'),
                (int) $dt->format('n'),
                (int) $dt->format('j'),
                (int) $dt->format('G'),
                (int) $dt->format('i'),
                (int) $dt->format('s'),
            ]);
        } catch (Exception $e) {
            Logger::warn('[INTERAKTIF_SMS] send_at formatı çözümlenemedi: ' . $e->getMessage());
            return null;
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PRIVATE — HTTP İSTEKLERİ
    // ─────────────────────────────────────────────────────────────────────────

    private function postXml(string $url, string $xml): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $xml,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: text/xml; charset=UTF-8'],
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::SEND_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $response = curl_exec($ch);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($error) {
            Logger::error("[INTERAKTIF_SMS] cURL bağlantı hatası: $error");
            return $this->errorResponse(null, "Bağlantı hatası: $error");
        }

        return $this->parseSendResponse((string) $response);
    }

    /**
     * HTTP GET isteği yap (kimlik bilgileri otomatik eklenir).
     *
     * @param array<string, scalar> $params username/password hariç ek parametreler
     */
    private function getRequest(string $url, array $params): string
    {
        $query = http_build_query(array_merge([
            'username' => $this->config->username,
            'password' => $this->config->password,
        ], $params));

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url . '?' . $query,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::QUERY_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $response = curl_exec($ch);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($error) {
            Logger::error("[INTERAKTIF_SMS] GET cURL hatası ($url): $error");
            return '';
        }

        return trim((string) $response);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PRIVATE — YANIT AYRIŞTIRICILARI
    // ─────────────────────────────────────────────────────────────────────────

    private function parseSendResponse(string $raw): array
    {
        $raw   = trim($raw);
        $parts = explode(' ', $raw, 2);
        $code  = $parts[0];

        if ($code === self::SUCCESS_CODE) {
            return [
                'success'    => true,
                'dlr_id'     => trim($parts[1] ?? ''),
                'driver'     => $this->getName(),
                'error'      => null,
                'error_code' => null,
            ];
        }

        return $this->errorResponse($code);
    }

    private function parseSimpleResponse(string $raw): array
    {
        $raw   = trim($raw);
        $parts = explode(' ', $raw, 2);
        $code  = $parts[0];

        if ($code === self::SUCCESS_CODE) {
            return [
                'success'    => true,
                'data'       => trim($parts[1] ?? ''),
                'error'      => null,
                'error_code' => null,
            ];
        }

        $error = $this->errorResponse($code);

        return [
            'success'    => false,
            'data'       => '',
            'error'      => $error['error'],
            'error_code' => $error['error_code'],
        ];
    }

    private function parseDlrRecipients(string $raw): array
    {
        $recipients = [];
        $blocks     = explode('|', trim($raw));

        foreach ($blocks as $block) {
            $block = trim($block);
            if (empty($block)) {
                continue;
            }

            $lastSpace = strrpos($block, ' ');
            if ($lastSpace === false) {
                continue;
            }

            $gsm        = trim(substr($block, 0, $lastSpace));
            $statusCode = trim(substr($block, $lastSpace + 1));

            $recipients[] = [
                'gsm'    => $gsm,
                'status' => self::DELIVERY_STATUS[$statusCode] ?? 'UNKNOWN',
            ];
        }

        return $recipients;
    }

    private function errorResponse(?string $code, ?string $overrideMessage = null): array
    {
        $message = $overrideMessage
            ?? ($code !== null ? (self::ERROR_MESSAGES[$code] ?? "API hatası: $code") : 'Bilinmeyen hata.');

        return [
            'success'    => false,
            'dlr_id'     => null,
            'driver'     => $this->getName(),
            'error'      => $message,
            'error_code' => $code,
        ];
    }
}
