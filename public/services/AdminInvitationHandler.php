<?php

/**
 * Admin panel kullanıcılarına ait davetlerin veri erişim davranışını yönetir.
 *
 * Sınıf yalnızca admins tablosunu bilir. Genel davet servisi bu tabloyu veya
 * admin'e özel gösterim metinlerini bilmediği için hesap türleri birbirinden
 * bağımsız geliştirilebilir.
 */
class AdminInvitationHandler implements InvitationHandlerInterface
{
    public function __construct(private PDO $db)
    {
    }

    public function find(string $token, string $email): ?array
    {
        $stmt = $this->db->prepare("
            SELECT
                email,
                name AS user_name
            FROM admins
            WHERE verification_token = :token
              AND LOWER(email) = LOWER(:email)
              AND email_verified_at IS NULL
            LIMIT 1
        ");
        $stmt->execute([
            ':token' => $token,
            ':email' => $email,
        ]);

        $invite = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invite) {
            return null;
        }

        return [
            'email' => $invite['email'],
            'user_name' => $invite['user_name'],
            'company_name' => 'YOUTHLEARN Admin Paneli',
            'company_logo' => null,
            'account_type' => 'admin',
        ];
    }

    public function accept(string $token, string $email, string $passwordHash): bool
    {
        /*
         * Daveti önce SELECT edip daha sonra yalnızca id ile güncellemek yarış
         * koşulu oluşturur. Tüketilebilir davet koşullarını doğrudan UPDATE
         * içinde tutarak token'ın tek kullanımlık olmasını veritabanı seviyesinde
         * garanti ediyoruz.
         */
        $stmt = $this->db->prepare("
            UPDATE admins
            SET
                password_hash = :password_hash,
                email_verified_at = NOW(),
                verification_token = NULL
            WHERE verification_token = :token
              AND LOWER(email) = LOWER(:email)
              AND email_verified_at IS NULL
        ");
        $stmt->execute([
            ':password_hash' => $passwordHash,
            ':token' => $token,
            ':email' => $email,
        ]);

        return $stmt->rowCount() === 1;
    }
}
