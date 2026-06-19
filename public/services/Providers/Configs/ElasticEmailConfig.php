<?php

/**
 * [CONFIG VALUE OBJECT: ELASTIC EMAIL]
 *
 * Amaç: Elastic Email driver'ının ihtiyaç duyduğu config'i tipli olarak taşır.
 * AwsSesConfig ile aynı mantık: gönderici adresi runtime'da
 * [localPart]@[hesapDomain] olarak inşa edilir; hesap düzeyinde sadece
 * verified domain whitelist tutulur.
 *
 * Beklenen config_json şeması (DB'de şifreli):
 *   {
 *     "ApiKey":   "...",                       // ZORUNLU
 *     "Domains":  ["ogrencikariyeri.com"],     // ZORUNLU (en az 1)
 *     "FromName": "Öğrenci Kariyeri"           // OPSİYONEL — UI default'u
 *   }
 */
final class ElasticEmailConfig
{
    /**
     * @param string[] $domains Elastic Email'de verified domain'ler
     */
    public function __construct(
        public readonly string $apiKey,
        public readonly array  $domains,
        public readonly string $fromName,
    ) {}

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $apiKey = (string) ($raw['ApiKey'] ?? '');

        $rawDomains = $raw['Domains'] ?? [];
        if (is_string($rawDomains) && $rawDomains !== '') {
            $rawDomains = [$rawDomains];
        }
        $domains = array_values(array_filter(array_map(
            static fn($d) => strtolower(trim((string) $d)),
            (array) $rawDomains
        )));

        if ($apiKey === '' || empty($domains)) {
            throw new RuntimeException('[ELASTIC_EMAIL_CONFIG] ApiKey ve Domains[] zorunludur.');
        }

        return new self(
            apiKey:   $apiKey,
            domains:  $domains,
            fromName: (string) ($raw['FromName'] ?? 'YOUTHLEARN'),
        );
    }
}
