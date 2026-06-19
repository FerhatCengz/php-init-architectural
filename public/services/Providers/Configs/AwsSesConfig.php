<?php

/**
 * [CONFIG VALUE OBJECT: AWS SES]
 *
 * Amaç: AWS SES driver'ının ihtiyaç duyduğu kimlik bilgilerini ve hesabın
 * AWS SES'te doğrulanmış (verified) domain listesini tipli ve immutable olarak
 * taşır. Asıl gönderici adresi (FromEmail) kampanya kurulumunda kullanıcı
 * tarafından [localPart]@[hesapDomain] formatında belirlenir.
 *
 * @solid
 *   SRP : Yalnızca config alanlarını taşır; mantık yok.
 *   DIP : AwsSesDriver bu sınıfa bağımlıdır, ham diziye değil.
 *
 * Beklenen config_json şeması (DB'de şifreli):
 *   {
 *     "AccessKey":            "AKIA...",                 // ZORUNLU
 *     "SecretKey":            "...",                     // ZORUNLU
 *     "Region":               "eu-central-1",            // ZORUNLU
 *     "Domains":              ["YOUTHLEARN.co",           // ZORUNLU (en az 1)
 *                              "genacademy.co"],         //   verified domain'ler
 *     "FromName":             "GEN Academy",             // OPSİYONEL — UI default'u
 *     "MaxSendRatePerSecond": 14,                        // OPSİYONEL — server-side throttle
 *     "ConfigurationSetName": "TakipKumesi"              // OPSİYONEL — bounce/open tracking
 *   }
 *
 * Mimar Notu: FromEmail artık config'de tutulmaz. Çünkü:
 *   1) Aynı hesap birden fazla verified domain barındırabilir (örn: YOUTHLEARN
 *      hesabı hem YOUTHLEARN.co hem genacademy.co'yu yönetir).
 *   2) Kullanıcı her kampanyada farklı local part kullanmak isteyebilir
 *      (noreply, info, hello, kampanya, vb.).
 *   3) Verified olmayan adres AWS'ten MessageRejected döner; bunu compile-time
 *      önlemek için domain whitelist hesap düzeyinde tutulur.
 */
final class AwsSesConfig
{
    /**
     * AWS SES hesaplarının saniyelik gönderim kotası config_json içinde
     * tanımlanmadığında kullanılacak güvenli varsayılan.
     *
     * Mimar Notu:
     * - Bu değer client'a dönmez ve client payload'ından alınmaz.
     * - Rate limit server-side bir altyapı kuralıdır; kullanıcı arayüzü bu
     *   değeri bilmeden sadece kampanya gönderimini başlatır.
     */
    public const DEFAULT_MAX_SEND_RATE_PER_SECOND = 14.0;

    /**
     * @param string[] $domains AWS SES'te verified domain'ler; gönderici adresi
     *                          bu listenin altında olmak zorundadır.
     */
    public function __construct(
        public readonly string  $accessKey,
        public readonly string  $secretKey,
        public readonly string  $region,
        public readonly array   $domains,
        public readonly string  $fromName,
        public readonly float   $maxSendRatePerSecond,
        public readonly ?string $configurationSetName,
    ) {}

    /**
     * SenderAccount->config dizisinden tipli config üret; eksik zorunlu alan
     * varsa erkenden patlayalım (driver gönderim anında belirsiz hata vermesin).
     *
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $accessKey = (string) ($raw['AccessKey'] ?? '');
        $secretKey = (string) ($raw['SecretKey'] ?? '');
        $region    = (string) ($raw['Region']    ?? '');

        // Domains alanı zorunlu; tekil string verilmişse otomatik array'e çevir.
        $rawDomains = $raw['Domains'] ?? [];
        if (is_string($rawDomains) && $rawDomains !== '') {
            $rawDomains = [$rawDomains];
        }
        $domains = array_values(array_filter(array_map(
            static fn($d) => strtolower(trim((string) $d)),
            (array) $rawDomains
        )));

        if ($accessKey === '' || $secretKey === '' || $region === '' || empty($domains)) {
            throw new RuntimeException(
                '[AWS_SES_CONFIG] Zorunlu alanlar eksik: AccessKey, SecretKey, Region, Domains[].'
            );
        }

        // MaxSendRatePerSecond opsiyoneldir. Eksik, boş, negatif veya numeric
        // olmayan değerlerde gönderimi kırmak yerine güvenli default 14/s kullanılır.
        // Böylece eski config_json kayıtları backward-compatible kalır.
        $rawMaxSendRate = $raw['MaxSendRatePerSecond'] ?? null;
        $maxSendRatePerSecond = is_numeric($rawMaxSendRate) && (float) $rawMaxSendRate > 0
            ? (float) $rawMaxSendRate
            : self::DEFAULT_MAX_SEND_RATE_PER_SECOND;

        return new self(
            accessKey:            $accessKey,
            secretKey:            $secretKey,
            region:               $region,
            domains:              $domains,
            fromName:             (string) ($raw['FromName'] ?? 'YOUTHLEARN'),
            maxSendRatePerSecond: $maxSendRatePerSecond,
            configurationSetName: isset($raw['ConfigurationSetName']) && $raw['ConfigurationSetName'] !== ''
                ? (string) $raw['ConfigurationSetName']
                : null,
        );
    }
}
