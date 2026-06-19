<?php
/**
 * [API: ADAY AVATAR YÜKLEME]
 * Amaç: Adayın profil fotoğrafını StorageService aracılığıyla CDN'e yükleyip 
 *        veri tabanında avatar_url'ini güncellemesi.
 * Güvenlik: JWT zorunlu, dosya MIME tipi, boyutu ve adayı doğrular.
 * 
 * Endpoint: POST /api/candidates/upload-avatar
 * Auth: JWT (scope: candidate)
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/Candidate.php';
require_once __DIR__ . '/../../services/StorageService.php';
require_once __DIR__ . '/../../services/ProfileCompletenessService.php';

// GUARD: POST metodu olmalı
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Sadece POST istekleri kabul edilir.', 405);
}

// JWT Doğrulaması
$user = requireAuth();

if (!isset($user['scope']) || $user['scope'] !== 'candidate') {
    Response::error('Bu işlem için aday yetkisine sahip olmalısınız.', 403);
}

$candidateId = $user['id'];

// Dosyayı kontrol et
if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] === UPLOAD_ERR_NO_FILE) {
    Response::error('Lütfen yüklenecek bir avatar dosyası seçin.', 400);
}

$file = $_FILES['avatar'];

// ─── Özel İsimlendirme Stratejisi (GUID_ilk8 + Telson4) ────────────
$candidateModel = new Candidate();
$candidate = $candidateModel->getProfileById($candidateId);

// Telefon son 4 hane (veya 'user' fallback)
$phone = $candidate['phone'] ?? '';
$phoneSuffix = strlen($phone) >= 4 ? substr($phone, -4) : 'user';
$idPrefix = substr($candidateId, 0, 8);
$customFileName = "avatar_{$idPrefix}_{$phoneSuffix}";

// ─── Storage Service ile CDN'e Yükleme ──────────────────────────────────────
$storageService = new StorageService();
$uploadResult = $storageService->uploadCandidateFile($candidateId, 'avatars', $file, $customFileName);

if (!$uploadResult['success']) {
    Response::error($uploadResult['error'] ?? 'Dosya yükleme hatası.', 400);
}

$cdnUrl = $uploadResult['cdn_url'];

// Cache busting: Tarayıcı/CDN eski görseli cache'den göstermesin diye
// URL'e versiyon parametresi eklenir. DB'ye bu versiyonlu URL kaydedilir.
$cdnUrlVersioned = $cdnUrl . '?v=' . time();

// ─── Mevcut (Eski) Profil Fotoğrafı Silme (Cleanup) ─────────────────────
if (!empty($candidate['avatar_url'])) {
    // Eski URL'deki query string'i ayıkla (?v=xxx) ki saf CDN path karşılaştırması yapılabilsin
    $oldPath = strtok($candidate['avatar_url'], '?');
    if ($oldPath !== $cdnUrl) {
        // Farklı uzantı (jpg→png) — eski dosyayı CDN'den temizle
        try {
            $storageService->deleteFile($oldPath);
        } catch (Exception $e) {
            Logger::warn("Eski avatar silinemedi: " . $e->getMessage());
        }
    }
}

// ─── Veritabanını Güncelle ve Yüzde Hesapla ─────────────────────
try {
    // DB'de avatar_url güncellemesi (versiyonlu URL kaydedilir)
    $candidateModel->entity_update($candidateId, ['avatar_url' => $cdnUrlVersioned]);

    // Güncel profili al ve yüzdeyi tekrar hesapla (Canlı CDN tepkisi)
    $updatedProfile = $candidateModel->getProfileById($candidateId);

    $completenessService = new ProfileCompletenessService();
    $completenessInfo = $completenessService->calculate($updatedProfile);

    Response::success([
        'avatar_url' => $cdnUrlVersioned,
        'completeness' => $completenessInfo
    ], 'Profil fotoğrafınız başarıyla güncellendi.');

} catch (Exception $e) {
    Logger::error("Avatar yükleme sonrası veritabanı hatası (Aday: {$candidateId}): " . $e->getMessage());
    Response::error('Profil kaydedilirken bir hata oluştu.', 500);
}
