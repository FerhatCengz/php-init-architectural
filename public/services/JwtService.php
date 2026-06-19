<?php
// services/JwtService.php

require_once __DIR__ . '/../helpers/EnvLoader.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../db/DbConnection.php';
require_once __DIR__ . '/../helpers/GuidHelper.php';

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class JwtService
{
    private static $instance = null;
    private $secret;
    private $issuer;
    private $audience;
    private $expiration;

    // Sabitler
    public const ACCESS_TOKEN_EXPIRATION = 900; // 15 dakika
    public const REFRESH_TOKEN_EXPIRATION = 604800; // 7 gün

    private function __construct()
    {
        EnvLoader::load();
        $this->secret = EnvLoader::get('JWT_SECRET', 'default_secret_key');
        $this->issuer = EnvLoader::get('JWT_ISSUER', 'YOUTHLEARN');
        $this->audience = EnvLoader::get('JWT_AUDIENCE', 'YOUTHLEARN');
        $this->expiration = self::ACCESS_TOKEN_EXPIRATION;
    }

    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new JwtService();
        }
        return self::$instance;
    }

    /**
     * Access Token üretir (Stateless - 15dk)
     */
    public function generateToken($payload)
    {
        $issuedAt = time();
        $expire = $issuedAt + self::ACCESS_TOKEN_EXPIRATION;

        $tokenPayload = array_merge([
            'iss' => $this->issuer,
            'aud' => $this->audience,
            'iat' => $issuedAt,
            'nbf' => $issuedAt,
            'exp' => $expire,
        ], $payload);

        return JWT::encode($tokenPayload, $this->secret, 'HS256');
    }

    /**
     * Refresh Token üretir ve veritabanına kaydeder (Stateful - 7 gün)
     */
    public function createRefreshToken(string $userId, string $userType): string
    {
        $token = bin2hex(random_bytes(32)); // 64 karakterli hex string
        $hash = hash('sha256', $token);

        $db = DbConnection::getInstance()->getConnection();
        $stmt = $db->prepare("
            INSERT INTO refresh_tokens (id, token_hash, user_id, user_type, expires_at)
            VALUES (:id, :hash, :uid, :utype, DATE_ADD(NOW(), INTERVAL 7 DAY))
        ");

        $stmt->execute([
            ':id' => GuidHelper::generate(),
            ':hash' => $hash,
            ':uid' => $userId,
            ':utype' => $userType
        ]);

        return $token;
    }

    /**
     * Refresh Token doğrular
     * @return array|false [user_id, user_type] veya hata durumunda false
     */
    public function verifyRefreshToken(string $token)
    {
        $hash = hash('sha256', $token);
        $db = DbConnection::getInstance()->getConnection();

        // Token geçerli mi? (Revoke edilmemiş ve süresi dolmamış)
        $stmt = $db->prepare("
            SELECT * FROM refresh_tokens 
            WHERE token_hash = :hash 
            AND revoked_at IS NULL 
            AND expires_at > NOW() 
            LIMIT 1
        ");
        $stmt->execute([':hash' => $hash]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$record) {
            // Güvenlik Kontrolü: Eğer bu token revoke edilmişse ve kullanılmaya çalışılıyorsa,
            // bu bir çalıntı girişimidir! Token rotation zincirindeki tüm tokenları iptal etmeliyiz.
            $this->checkTheftAttempt($hash);
            return false;
        }

        return [
            'user_id' => $record['user_id'],
            'user_type' => $record['user_type']
        ];
    }

    /**
     * Token Rotation: Eskiyi iptal et, yeniyi ver.
     */
    public function rotateRefreshToken(string $oldToken): ?string
    {
        $oldHash = hash('sha256', $oldToken);
        $verify = $this->verifyRefreshToken($oldToken);

        if (!$verify) {
            return null;
        }

        $userId = $verify['user_id'];
        $userType = $verify['user_type'];

        // 1. Yeni Token Oluştur
        $newToken = bin2hex(random_bytes(32));
        $newHash = hash('sha256', $newToken);
        $newId = GuidHelper::generate();

        $db = DbConnection::getInstance()->getConnection();

        try {
            $db->beginTransaction();

            // 2. Yeni tokenı kaydet
            $stmtInsert = $db->prepare("
                INSERT INTO refresh_tokens (id, token_hash, user_id, user_type, expires_at)
                VALUES (:id, :hash, :uid, :utype, DATE_ADD(NOW(), INTERVAL 7 DAY))
            ");
            $stmtInsert->execute([
                ':id' => $newId,
                ':hash' => $newHash,
                ':uid' => $userId,
                ':utype' => $userType
            ]);

            // 3. Eski tokenı iptal et (Revoke) ve zinciri bağla
            $stmtUpdate = $db->prepare("
                UPDATE refresh_tokens 
                SET revoked_at = NOW(), replaced_by_token_hash = :new_hash 
                WHERE token_hash = :old_hash
            ");
            $stmtUpdate->execute([
                ':new_hash' => $newHash,
                ':old_hash' => $oldHash
            ]);

            $db->commit();
            return $newToken;

        } catch (Exception $e) {
            $db->rollBack();
            error_log("[JwtService] Rotation Hatası: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Tokenı manuel iptal eder (Logout için)
     */
    public function revokeRefreshToken(string $token): bool
    {
        $hash = hash('sha256', $token);
        $db = DbConnection::getInstance()->getConnection();

        $stmt = $db->prepare("UPDATE refresh_tokens SET revoked_at = NOW() WHERE token_hash = :hash");
        return $stmt->execute([':hash' => $hash]);
    }

    /**
     * Hırsızlık Kontrolü: İptal edilmiş bir token tekrar kullanılırsa zinciri patlat.
     */
    private function checkTheftAttempt(string $hash)
    {
        $db = DbConnection::getInstance()->getConnection();

        // Bu hash revoke edilmiş mi?
        $stmt = $db->prepare("SELECT * FROM refresh_tokens WHERE token_hash = :hash AND revoked_at IS NOT NULL");
        $stmt->execute([':hash' => $hash]);
        $theft = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($theft) {
            error_log("!!! [SECURITY ALERT] TOKEN THEFT DETECTED !!! User: " . $theft['user_id']);

            // Kullanıcının TÜM active sessionlarını öldür (Refresh tokenlarını sil/revoke et)
            // Bu sert bir önlem ama gereklidir.
            $stmtDelete = $db->prepare("UPDATE refresh_tokens SET revoked_at = NOW() WHERE user_id = :uid AND revoked_at IS NULL");
            $stmtDelete->execute([':uid' => $theft['user_id']]);
        }
    }

    public function validateToken($token)
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret, 'HS256'));
            return json_decode(json_encode($decoded), true);
        } catch (Exception $e) {
            // error_log("[JwtService] Token Hatası: " . $e->getMessage());
            return false;
        }
    }
}
