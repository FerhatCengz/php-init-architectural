<?php

/**
 * [CONFIG VALUE OBJECT: INTERAKTIF SMS]
 *
 * Amaç: Interaktif SMS (1sms.com.tr) driver'ının ihtiyaç duyduğu config'i taşır.
 *
 * Beklenen config_json şeması (DB'de şifreli):
 *   {
 *     "Username":      "okiletisim",      // ZORUNLU — API kullanıcı adı
 *     "Password":      "<API_SECRET>",    // ZORUNLU — API SECRET (web şifresi DEĞİL)
 *     "DefaultHeader": "OK GENCLIK",      // OPSİYONEL — hesabın varsayılan başlığı (fallback)
 *     "Validity":      2880               // OPSİYONEL — mesaj geçerlilik süresi (dakika)
 *   }
 *
 * Mimar Notu: Asıl başlık seçimi sender_headers tablosundan gelir; bu alan
 * yalnızca driver eski API kontratı için bir fallback sağlar.
 */
final class InteraktifConfig
{
    public function __construct(
        public readonly string $username,
        public readonly string $password,
        public readonly string $defaultHeader,
        public readonly int    $validity,
    ) {}

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $username = (string) ($raw['Username'] ?? '');
        $password = (string) ($raw['Password'] ?? '');

        if ($username === '' || $password === '') {
            throw new RuntimeException('[INTERAKTIF_CONFIG] Username ve Password zorunludur.');
        }

        return new self(
            username:      $username,
            password:      $password,
            defaultHeader: (string) ($raw['DefaultHeader'] ?? ''),
            validity:      (int) ($raw['Validity'] ?? 2880),
        );
    }
}
