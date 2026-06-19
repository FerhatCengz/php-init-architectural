<?php
/**
 * PASSWORD UPDATE API
 * Endpoint: /auth/update-password
 * Method: POST
 * 
 * Amaç: Giriş yapmış kullanıcının şifresini günceller.
 * 
 * Güvenlik:
 * - AuthMiddleware ile JWT kontrolü yapılır.
 * - Mevcut şifre doğrulanmadan işlem yapılmaz.
 * - Yeni şifre kurallara uygun olmalıdır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../middleware/AuthMiddleware.php';

// 1. Guard: Method POST olmalı
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// 2. Auth Kontrolü
$user = AuthMiddleware::authenticate();
$userId = $user['id'];
$scope = $user['scope']; // 'admin', 'company', 'candidate'

// 3. Input Validasyonu
$input = getJsonInput();
$valid = Validator::validate($input, [
    'current_password' => 'required',
    'new_password' => 'required|min:6',
    'new_password_confirmation' => 'required'
]);

if ($valid['new_password'] !== $valid['new_password_confirmation']) {
    Response::error('Yeni şifreler eşleşmiyor.', 400);
}

// 4. Scope'a göre tablo belirleme
$table = '';
if ($scope === 'admin') {
    $table = 'admins';
} elseif ($scope === 'company') {
    $table = 'company_users';
} elseif ($scope === 'candidate') {
    $table = 'candidates';
} else {
    Response::error('Geçersiz kullanıcı tipi.', 400);
}

$db = DbConnection::getInstance()->getConnection();

try {
    // 5. Mevcut şifre hash'ini çek
    $stmt = $db->prepare("SELECT password_hash FROM {$table} WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $userId]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$record) {
        Response::error('Kullanıcı bulunamadı.', 404);
    }

    // 6. Mevcut şifreyi doğrula
    if (!password_verify($valid['current_password'], $record['password_hash'])) {
        Response::error('Mevcut şifreniz hatalı.', 400);
    }

    // 7. Yeni şifreyi hash'le ve güncelle
    $newHash = password_hash($valid['new_password'], PASSWORD_DEFAULT);

    $updateStmt = $db->prepare("UPDATE {$table} SET password_hash = :hash WHERE id = :id");
    $updateStmt->execute([
        ':hash' => $newHash,
        ':id' => $userId
    ]);

    // 8. Başarılı yanıt
    Logger::info("[PASSWORD_UPDATE] User ID: {$userId}, Scope: {$scope}");
    Response::success(null, 'Şifreniz başarıyla güncellendi.');

} catch (Exception $e) {
    Logger::error("[PASSWORD_UPDATE_ERROR] " . $e->getMessage());
    Response::error('Bir sistem hatası oluştu.', 500);
}
