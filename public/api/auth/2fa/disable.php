<?php
/**
 * [API: 2FA DISABLE]
 * Amaç: 2FA'yı pasif hale getirir.
 * Guvenlik: Kullanıcı şifresini tekrar girmeli.
 */
require_once __DIR__ . '/../../common.php';

$user = requireAuth();
$input = getJsonInput();
$password = $input['password'] ?? null;
$type = $user['scope'];

if (empty($password)) {
    Response::error('Güvenlik için şifrenizi girmeniz gerekmektedir.', 400);
}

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

// 1. Kullanıcıyı ve şifresini tekrar çek
$stmt = $db->prepare("SELECT password_hash FROM {$table} WHERE id = :id");
$stmt->execute([':id' => $user['id']]);
$userData = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$userData || !password_verify($password, $userData['password_hash'])) {
    Response::error('Şifre hatalı.', 401);
}

// 2. Pasifleştir
try {
    $stmt = $db->prepare("UPDATE {$table} SET otp_secret = NULL, otp_enabled = 0 WHERE id = :id");
    $stmt->execute([':id' => $user['id']]);

    Logger::info("[2FA_DISABLED] User: {$user['email']}");
    Response::success([], '2FA devre dışı bırakıldı.');

} catch (Exception $e) {
    Response::error('Sistem hatası.', 500);
}
