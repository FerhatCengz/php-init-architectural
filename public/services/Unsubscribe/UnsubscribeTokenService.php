<?php

/**
 * HMAC tabanlı unsubscribe token üretimi ve doğrulaması.
 * Stateless — veritabanı kaydı gerektirmez.
 *
 * Format: base64url( email | hmac_sha256(email, secret) )
 */
class UnsubscribeTokenService
{
    public static function generate(string $email): string
    {
        $secret = EnvLoader::get('JWT_SECRET', '');
        $hmac   = hash_hmac('sha256', $email, $secret);
        return self::base64urlEncode($email . '|' . $hmac);
    }

    /**
     * @return string|false  Email adresi veya doğrulama başarısızsa false
     */
    public static function validate(string $token): string|false
    {
        $decoded = self::base64urlDecode($token);
        if ($decoded === false) {
            return false;
        }

        $pos = strrpos($decoded, '|');
        if ($pos === false) {
            return false;
        }

        $email         = substr($decoded, 0, $pos);
        $providedHmac  = substr($decoded, $pos + 1);

        if (empty($email) || empty($providedHmac)) {
            return false;
        }

        $secret        = EnvLoader::get('JWT_SECRET', '');
        $expectedHmac  = hash_hmac('sha256', $email, $secret);

        if (!hash_equals($expectedHmac, $providedHmac)) {
            return false;
        }

        return $email;
    }

    private static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64urlDecode(string $data): string|false
    {
        $padded = str_pad(strtr($data, '-_', '+/'), strlen($data) + (4 - strlen($data) % 4) % 4, '=');
        return base64_decode($padded, strict: true);
    }
}
