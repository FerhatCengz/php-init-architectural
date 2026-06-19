<?php
/**
 * [MODÜL: ŞİFRE SIFIRLAMA - TOKEN KONTROL]
 * Amaç: Şifre sıfırlama sayfasında token'ın geçerliliğini kontrol eder.
 * 
 * Endpoint: GET /auth/validate-reset-token
 * Input: ?token=abc123...
 * 
 * Yanıt:
 * 200 OK -> { "success": true, "message": "Token geçerli." }
 * 400 Bad Request -> { "success": false, "message": "Token geçersiz veya süresi dolmuş." }
 */

require_once __DIR__ . '/../common.php';

// -----------------------------------------------------------------------------
// GUARD: Sadece GET kabul edilir
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// -----------------------------------------------------------------------------
// INPUT VALIDATION
// -----------------------------------------------------------------------------
$token = $_GET['token'] ?? null;

if (!$token) {
    Response::error('Token parametresi zorunludur.', 400);
}

$db = DbConnection::getInstance()->getConnection();

try {
    // 1. Token'ı hash'leyerek ara
    $hashedToken = hash('sha256', $token);

    $stmt = $db->prepare("
        SELECT id, email, user_type, expires_at, used_at 
        FROM password_reset_tokens 
        WHERE token = :token 
        LIMIT 1
    ");
    $stmt->bindValue(':token', $hashedToken);
    $stmt->execute();
    $resetRecord = $stmt->fetch(PDO::FETCH_ASSOC);

    // Token bulunamadı
    if (!$resetRecord) {
        Response::error('Geçersiz sıfırlama bağlantısı.', 400);
    }

    // Token zaten kullanılmış
    if ($resetRecord['used_at'] !== null) {
        Response::error('Bu bağlantı daha önce kullanılmış.', 400);
    }

    // Token süresi dolmuş
    if (strtotime($resetRecord['expires_at']) < time()) {
        Response::error('Bağlantının süresi dolmuş. Lütfen yeni bir talep oluşturun.', 400);
    }

    // Token geçerli
    Response::success([
        'message' => 'Token geçerli.',
        'email' => $resetRecord['email'] // Güvenlik riski varsa kaldırılabilir, ama UX için iyi olabilir
    ]);

} catch (Exception $e) {
    Logger::error("[VALIDATE_TOKEN] Hata: " . $e->getMessage());
    Response::error('Doğrulama sırasında bir hata oluştu.', 500);
}
