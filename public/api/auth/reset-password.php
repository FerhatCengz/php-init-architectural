<?php
/**
 * [MODÜL: ŞİFRE SIFIRLAMA - YENİ ŞİFRE BELİRLE]
 * Amaç: Token ile gelen kullanıcının şifresini sıfırlar.
 * 
 * Endpoint: POST /auth/reset-password
 * Input: { "token": "abc123...", "password": "newPassword123" }
 * 
 * Güvenlik Notları:
 * - Token tek kullanımlık
 * - Token süresi dolmuşsa geçersiz
 * - Şifre en az 8 karakter olmalı
 */

require_once __DIR__ . '/../common.php';

// -----------------------------------------------------------------------------
// GUARD: Sadece POST kabul edilir
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// -----------------------------------------------------------------------------
// INPUT VALIDATION
// -----------------------------------------------------------------------------
$input = getJsonInput();
$valid = Validator::validate($input, [
    'token' => 'required',
    'password' => 'required|min:8'
]);

$token = $valid['token'];
$newPassword = $valid['password'];

$db = DbConnection::getInstance()->getConnection();

try {
    $db->beginTransaction();

    // 1. Token'ı doğrula (hash'lenmiş olarak saklandığı için hash'leyerek ara)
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
        Logger::warn("[RESET_PASSWORD] Geçersiz token kullanımı denendi.");
        Response::error('Geçersiz veya süresi dolmuş sıfırlama bağlantısı.', 400);
    }

    // Token zaten kullanılmış
    if ($resetRecord['used_at'] !== null) {
        Logger::warn("[RESET_PASSWORD] Kullanılmış token: {$resetRecord['email']}");
        Response::error('Bu sıfırlama bağlantısı daha önce kullanılmış.', 400);
    }

    // Token süresi dolmuş
    if (strtotime($resetRecord['expires_at']) < time()) {
        Logger::warn("[RESET_PASSWORD] Süresi dolmuş token: {$resetRecord['email']}");
        Response::error('Sıfırlama bağlantısının süresi dolmuş. Lütfen yeni bir talep oluşturun.', 400);
    }

    // 2. Kullanıcı tablosunu belirle
    $tableMap = [
        'company' => 'company_users',
        'admin' => 'admins',
        'candidate' => 'candidates'
    ];
    $table = $tableMap[$resetRecord['user_type']] ?? 'company_users';

    // 3. Şifreyi güncelle
    $hashedPassword = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);

    $stmt = $db->prepare("UPDATE {$table} SET password_hash = :password WHERE email = :email");
    $stmt->execute([
        ':password' => $hashedPassword,
        ':email' => $resetRecord['email']
    ]);

    if ($stmt->rowCount() === 0) {
        $db->rollBack();
        Logger::error("[RESET_PASSWORD] Kullanıcı bulunamadı: {$resetRecord['email']}");
        Response::error('Kullanıcı bulunamadı.', 404);
    }

    // 4. Token'ı kullanıldı olarak işaretle
    $stmt = $db->prepare("UPDATE password_reset_tokens SET used_at = NOW() WHERE id = :id");
    $stmt->bindValue(':id', $resetRecord['id']);
    $stmt->execute();

    $db->commit();

    Logger::info("[RESET_PASSWORD] Şifre başarıyla sıfırlandı: {$resetRecord['email']}");

    Response::success([
        'message' => 'Şifreniz başarıyla güncellendi. Yeni şifrenizle giriş yapabilirsiniz.'
    ]);

} catch (Exception $e) {
    $db->rollBack();
    Logger::error("[RESET_PASSWORD] Hata: " . $e->getMessage());
    Response::error('Şifre sıfırlanırken bir hata oluştu.', 500);
}
