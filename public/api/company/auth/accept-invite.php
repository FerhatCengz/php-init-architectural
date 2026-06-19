<?php
/**
 * [API: DAVET KABUL & PAROLA BELİRLEME]
 * Amaç: Kullanıcının davet token'ı ile parolasını belirlemesini sağlar.
 * Güvenlik: Token kontrolü yapar, tek kullanımlık.
 */
require_once __DIR__ . '/../../common.php';

$input = getJsonInput();
$valid = Validator::validate($input, [
    'token' => 'required',
    'password' => 'required|min:6'
]);

// Token ile kullanıcıyı bul (SQL bilgisi model katmanında)
$companyUserModel = new CompanyUser();
$user = $companyUserModel->findByToken($valid['token']);

if (!$user) {
    Response::error('Geçersiz veya süresi dolmuş davet bağlantısı.', 404);
}

// Parolayı güncelle ve hesabı aktif et
try {
    $passwordHash = password_hash($valid['password'], PASSWORD_BCRYPT);
    $companyUserModel->activateByToken($user['id'], $passwordHash);

    Response::success([], 'Parolanız başarıyla oluşturuldu. Şimdi giriş yapabilirsiniz.');

} catch (Exception $e) {
    Logger::error("Davet kabul hatası: " . $e->getMessage());
    Response::error('Bir hata oluştu.', 500);
}
