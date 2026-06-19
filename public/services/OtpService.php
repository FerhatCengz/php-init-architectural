<?php
/**
 * [SERVİS: OTP SERVICE]
 * Amaç: Time-based One-Time Password (TOTP) işlemleri (2FA)
 * Kütüphane: spomky-labs/otphp
 */

require_once __DIR__ . '/../vendor/autoload.php';

use OTPHP\TOTP;

class OtpService
{
    private string $issuer = 'YOUTHLEARN ATS';

    /**
     * Yeni bir TOTP secret oluşturur.
     * 
     * @param string $userLabel Kullanıcı etiketi (örn: email)
     * @return array ['secret' => string, 'uri' => string]
     */
    public function generateSecret(string $userLabel): array
    {
        $totp = TOTP::create();
        $totp->setLabel($userLabel);
        $totp->setIssuer($this->issuer);

        return [
            'secret' => $totp->getSecret(),
            'uri' => $totp->getProvisioningUri()
        ];
    }

    /**
     * Verilen kodu doğrular.
     * 
     * @param string $secret Kullanıcının kayıtlı secret'ı
     * @param string $code Kullanıcının girdiği kod
     * @return bool
     */
    public function verify(string $secret, string $code): bool
    {
        if (empty($secret) || empty($code)) {
            return false;
        }

        try {
            $totp = TOTP::create($secret);
            return $totp->verify($code);
        } catch (Exception $e) {
            Logger::error("[OTP] Doğrulama hatası: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Provisioning URI oluşturur (QR kod için)
     */
    public function getProvisioningUri(string $secret, string $userLabel): string
    {
        $totp = TOTP::create($secret);
        $totp->setLabel($userLabel);
        $totp->setIssuer($this->issuer);

        return $totp->getProvisioningUri();
    }
}
