<?php
/**
 * [API: 2FA ENABLE]
 * Amaç: Kullanıcının 2FA kurulumunu doğrular ve aktifleştirir.
 * Auth: Login olmuş kullanıcı
 * Method: POST
 */
require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../services/OtpService.php';

// 1. Auth
$user = requireAuth();

// 2. Input
$input = getJsonInput();
$secret = $input['secret'] ?? null;
$code = $input['code'] ?? null;
$type = $user['scope']; // company, candidate, admin

if (empty($secret) || empty($code)) {
    Response::error('Lütfen secret ve doğrulama kodunu gönderin.', 400);
}

// 3. Doğrulama
$otpService = new OtpService();
if (!$otpService->verify($secret, $code)) {
    Response::error('Doğrulama kodu geçersiz.', 400);
}

// 4. DB Güncelleme (Aktifleştirme)
$db = DbConnection::getInstance()->getConnection();
$table = '';

switch ($type) {
    case 'company':
        $table = 'company_users';
        break;
    case 'candidate':
        $table = 'candidates';
        break;
    case 'admin':
        $table = 'admins';
        break;
    default:
        Response::error('Geçersiz kullanıcı tipi.', 400);
}

try {
    $stmt = $db->prepare("UPDATE {$table} SET otp_secret = :secret, otp_enabled = 1 WHERE id = :id");
    $stmt->execute([
        ':secret' => $secret,
        ':id' => $user['id']
    ]);

    Logger::info("[2FA_ENABLED] User: {$user['email']} Type: {$type}");
    Response::success([], '2FA başarıyla aktifleştirildi.');

} catch (Exception $e) {
    Logger::error("[2FA_ERROR] Enable DB update fail: " . $e->getMessage());
    Response::error('Sistem hatası oluştu.', 500);
}
