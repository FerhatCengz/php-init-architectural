<?php
/**
 * [API: ADAY PROFİL GÜNCELLEME]
 * Amaç: Adayın kendi profilindeki temel bilgileri (ad, telefon, eğitim vb.) güncellemesi.
 * Güvenlik: JWT zorunludur. Kritik veriler (email, şifre) whitelist dışında tutularak korunur.
 * 
 * Endpoint: POST /api/candidates/update
 * Auth: JWT (scope: candidate)
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/Candidate.php';
require_once __DIR__ . '/../../services/ProfileCompletenessService.php';

// GUARD: GET isteklerini engelle
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    Response::error('Method Not Allowed. Use POST or PUT', 405);
}

// JWT Doğrulaması — Sadece giriş yapmış aday kendi profilini güncelleyebilir
$user = requireAuth();

// Güvenlik: Sadece 'candidate' yetkisine sahip kullanıcılar erişebilir
if (!isset($user['scope']) || $user['scope'] !== 'candidate') {
    Response::error('Bu işlem için aday yetkisine sahip olmalısınız.', 403);
}

$candidateId = $user['id'];

if (empty($candidateId)) {
    Response::error('Geçerli bir aday oturumu bulunamadı.', 401);
}

// JSON girdisini al
$input = getJsonInput();

// ─── Güvenlik & Whitelist Katmanı ──────────────────────────────────────────
// Update işlemine sadece izin verilen alanlar dahil edilebilir.
// email, password_hash, email_verified_at gibi kritik/sistem verileri asla güncellenemez.
$allowedFields = [
    'first_name',
    'last_name',
    'phone',
    'gender',
    'university',
    'department',
    'grade',
    'graduation_year',
    'avatar_url',
    'resume_url',
    'socials'
];

$VALID_GRADES  = ['Hazırlık', '1. Sınıf', '2. Sınıf', '3. Sınıf', '4. Sınıf', '5. Sınıf', '6. Sınıf', 'Yeni Mezun', 'Mezun', 'Yüksek Lisans', 'Doktora'];
$VALID_GENDERS = ['Kadın', 'Erkek', 'Belirtmek İstemiyorum'];

$updateData = [];

foreach ($allowedFields as $field) {
    if (array_key_exists($field, $input)) {
        // 'socials' bir JSON objesi olmalı, o yüzden string'e çevrilerek veritabanına atılır.
        if ($field === 'socials') {
            $updateData[$field] = is_array($input[$field]) ? json_encode($input[$field], JSON_UNESCAPED_UNICODE) : $input[$field];
        } else {
            $val = trim((string) $input[$field]);
            if ($val === '') {
                $updateData[$field] = null;
            } elseif ($field === 'grade') {
                // Geçersiz grade değerlerini (örn. cinsiyet değerleri) NULL'a indir
                $updateData[$field] = in_array($val, $VALID_GRADES, true) ? $val : null;
            } elseif ($field === 'gender') {
                $updateData[$field] = in_array($val, $VALID_GENDERS, true) ? $val : 'Belirtmek İstemiyorum';
            } else {
                $updateData[$field] = $val;
            }
        }
    }
}

// Güncellenecek bir veri yoksa işlem yapmaya gerek yok
if (empty($updateData)) {
    Response::success([], 'Değiştirilecek herhangi bir veri gönderilmedi.');
}

// ─── Veritabanı Güncelleme İşlemi ───────────────────────────────────────────
try {
    $candidateModel = new Candidate();

    // AdvancedBaseModel içerisindeki güvenli PDO update metodu
    $candidateModel->entity_update($candidateId, $updateData);

    // Güncel profil verisini ve doluluk oranını tekrar çek
    $updatedProfile = $candidateModel->getProfileById($candidateId);

    $completenessService = new ProfileCompletenessService();
    $completenessInfo = $completenessService->calculate($updatedProfile);

    // Başarılı yanıt
    Response::success([
        'profile' => $updatedProfile,
        'completeness' => $completenessInfo
    ], 'Profil bilgileriniz başarıyla güncellendi.');

} catch (Exception $e) {
    Logger::error("Aday Profil Güncelleme Hatası (ID: {$candidateId}): " . $e->getMessage());
    Response::error('Güncelleme sırasında sistemsel bir hata oluştu.', 500);
}
