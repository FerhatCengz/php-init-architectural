<?php

/**
 * [MODÜL: CONFIG CIPHER]
 *
 * Amaç: sender_accounts.config_json alanı için iki yönlü AES-256-GCM şifreleme.
 * Driver kimlik bilgileri (AccessKey, SecretKey, ApiKey vb.) DB'de ASLA düz metin
 * tutulmaz — DB dump'ı sızsa bile şifreleme anahtarı olmadan deşifre edilemez.
 *
 * @solid
 *   SRP : Bu sınıfın tek sorumluluğu config payload'unu şifrele/çöz.
 *         Anahtar yönetimi (.env okuma), hesap bulma vs. başka sınıflarda.
 *   DIP : Repository/Driver katmanı concrete sınıfa değil, bu sınıfın
 *         static API'sine bağımlıdır; yarın libsodium veya KMS'e geçilse
 *         arayüz korunur.
 *
 * Güvenlik Notları:
 *   - Algoritma: AES-256-GCM (authenticated encryption: tampering tespit eder)
 *   - Anahtar: .env > APP_ENCRYPTION_KEY (32 byte, base64 encoded)
 *   - Format:  base64( IV(12B) || TAG(16B) || CIPHERTEXT ) — tek string
 *   - Şifre çözümü ASLA log'a yazılmaz; sadece gönderim anında bellekte tutulur.
 *
 * Anahtar Oluşturma (manuel, bir kere):
 *   php -r "echo base64_encode(random_bytes(32));"
 *   → çıktıyı .env > APP_ENCRYPTION_KEY satırına yapıştır.
 */
final class ConfigCipher
{
    // OpenSSL şifre adı; GCM 12 byte IV ve 16 byte tag kullanır.
    private const CIPHER  = 'aes-256-gcm';
    private const IV_LEN  = 12;
    private const TAG_LEN = 16;

    /**
     * Verilen anahtar/değer config dizisini şifreler ve DB'ye yazılabilecek
     * tek bir base64 string olarak döner.
     *
     * @param array<string, scalar> $payload Düz metin config (örn: ['AccessKey' => 'AKIA...', 'SecretKey' => '...'])
     * @return string DB'de saklanacak şifreli string (base64)
     * @throws RuntimeException Anahtar eksik/hatalıysa veya şifreleme başarısız olursa
     */
    public static function encrypt(array $payload): string
    {
        $key = self::loadKey();
        $iv  = random_bytes(self::IV_LEN);
        $tag = ''; // GCM tag — encrypt çağrısı doldurur (reference param).

        $plaintext = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($plaintext === false) {
            throw new RuntimeException('[CONFIG_CIPHER] Payload JSON kodlanamadı.');
        }

        // OpenSSL GCM modu — authenticated encryption; tampering tespiti yapar.
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',           // AAD (additional authenticated data) — şu an boş
            self::TAG_LEN
        );

        if ($ciphertext === false) {
            throw new RuntimeException('[CONFIG_CIPHER] Şifreleme başarısız: ' . openssl_error_string());
        }

        // IV || TAG || CIPHERTEXT şeklinde paketleyip tek base64 string'e dönüştür.
        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * DB'den okunan şifreli string'i çözer ve orijinal config dizisini döndürür.
     *
     * @param string $encrypted ConfigCipher::encrypt() ile üretilmiş base64 string
     * @return array<string, scalar> Orijinal config payload'u
     * @throws RuntimeException Anahtar eksik, format bozuk veya tag doğrulama başarısızsa
     */
    public static function decrypt(string $encrypted): array
    {
        $key = self::loadKey();

        $raw = base64_decode($encrypted, true);
        if ($raw === false || strlen($raw) < (self::IV_LEN + self::TAG_LEN + 1)) {
            throw new RuntimeException('[CONFIG_CIPHER] Şifreli string formatı bozuk.');
        }

        // Paketten IV, TAG ve CIPHERTEXT bölümlerini çıkar.
        $iv         = substr($raw, 0, self::IV_LEN);
        $tag        = substr($raw, self::IV_LEN, self::TAG_LEN);
        $ciphertext = substr($raw, self::IV_LEN + self::TAG_LEN);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '' // AAD
        );

        // GCM tag doğrulaması başarısızsa false döner — tampering veya yanlış anahtar.
        if ($plaintext === false) {
            throw new RuntimeException('[CONFIG_CIPHER] Şifre çözme başarısız (yanlış anahtar veya bozuk veri).');
        }

        $decoded = json_decode($plaintext, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('[CONFIG_CIPHER] Çözülen payload JSON değil.');
        }

        return $decoded;
    }

    /**
     * .env > APP_ENCRYPTION_KEY anahtarını base64 decode ederek ham 32 byte'a çevirir.
     *
     * @throws RuntimeException Anahtar tanımsız veya 32 byte değilse
     */
    private static function loadKey(): string
    {
        $raw = (string) EnvLoader::get('APP_ENCRYPTION_KEY', '');
        if ($raw === '') {
            throw new RuntimeException('[CONFIG_CIPHER] APP_ENCRYPTION_KEY .env\'de tanımlı değil.');
        }

        $key = base64_decode($raw, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('[CONFIG_CIPHER] APP_ENCRYPTION_KEY 32 byte base64 olmalı.');
        }

        return $key;
    }
}
