<?php
/**
 * ============================================================================
 * [MODÜL: KULLANICI PROFİL GÜNCELLEME]
 * ============================================================================
 *
 * Endpoint : POST /api/users/update.php
 * Amaç     : Oturum açmış kullanıcının kendi profil bilgilerini günceller.
 *
 * Güncellenebilir alanlar (Whitelist yaklaşımı — OWASP Mass Assignment koruması):
 *   company scope → name, title, avatar_url  (company_users tablosu)
 *
 * MİMARİ KARAR (SRP): Bu endpoint YALNIZCA profil alanlarını günceller.
 *   E-posta değişikliği  → /users/request-email-change.php (Magic Link akışı)
 *   Şifre değişikliği  → /auth/update-password.php
 *   2FA yönetimi      → /auth/2fa/
 *   Şirket profili   → /companies/update.php
 */

require_once __DIR__ . '/../common.php';

// Yalnızca POST ve PUT kabul edilir
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    Response::error('Method Not Allowed', 405);
}

// JWT doğrulama — kullanıcı kimliğini al
$authUser = AuthMiddleware::authenticate();
$userId = $authUser['id'];
$scope = $authUser['scope'];

// Sadece company scope destekleniyor (company_users tablosu)
// MİMARİ KARAR: Farklı scope'lar için strateji pattern eklenebilir (OCP).
if ($scope !== 'company') {
    Response::error('Bu işlem yalnızca şirket kullanıcıları için geçerlidir.', 403);
}

$input = getJsonInput();

// E-postayı bu endpoint ile güncellemeye çalışanları bilgilendir (SRP koruması)
if (isset($input['email'])) {
    Response::error(
        'E-posta adresi bu endpoint ile güncellenemez. Lütfen “E-posta Değiştir” akışını kullanın.',
        400
    );
}

// Güvenlik: Yalnızca izin verilen alanlar güncellenir (OWASP Mass Assignment)
// email bu listede KASITLI OLARAK yoktur — Magic Link akışı gerektirir.
$allowedFields = ['name', 'title', 'avatar_url'];
$updateData = array_intersect_key($input, array_flip($allowedFields));

if (empty($updateData)) {
    Response::error('Güncellenecek alan bulunamadı.', 400);
}

// name boş olamaz
if (isset($updateData['name']) && trim($updateData['name']) === '') {
    Response::error('Ad Soyad boş bırakılamaz.', 422);
}

// Güncelleme işlemi
$model = new CompanyUser();
$result = $model->entity_update($userId, $updateData);

if (!$result) {
    Response::error('Profil güncellenemedi. Lütfen tekrar deneyin.', 500);
}

// Güncel veriyi geri döndür (frontend Redux store güncellemesi için)
$updatedUser = $model->entity_readById($userId);

Response::success([
    'name' => $updatedUser['name'] ?? null,
    'title' => $updatedUser['title'] ?? null,
    'avatar_url' => $updatedUser['avatar_url'] ?? null,
], 'Profil bilgileri başarıyla güncellendi.');

