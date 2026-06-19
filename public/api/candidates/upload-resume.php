<?php
/**
 * [API: ADAY CV / RESUME YÜKLEME]
 * Amaç: Adayın özgeçmişini StorageService aracılığıyla CDN'e yükleyip 
 *        veri tabanında resume_url'ini güncellemesi.
 * Güvenlik: JWT zorunlu, dosya MIME tipi, boyutu ve adayı doğrular.
 * 
 * Endpoint: POST /api/candidates/upload-resume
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
if (!isset($_FILES['resume']) || $_FILES['resume']['error'] === UPLOAD_ERR_NO_FILE) {
    Response::error('Lütfen yüklenecek bir özgeçmiş (CV) dosyası seçin.', 400);
}

$file = $_FILES['resume'];

// ─── Özel İsimlendirme Stratejisi (GUID_ilk8 + Telson4) ────────────
$candidateModel = new Candidate();
$candidate = $candidateModel->getProfileById($candidateId);

// Telefon son 4 hane (veya 'user' fallback)
$phone = $candidate['phone'] ?? '';
$phoneSuffix = strlen($phone) >= 4 ? substr($phone, -4) : 'user';
$idPrefix = substr($candidateId, 0, 8);
$customFileName = "resume_{$idPrefix}_{$phoneSuffix}";

// ─── Storage Service ile CDN'e Yükleme ──────────────────────────────────────
$storageService = new StorageService();
$uploadResult = $storageService->uploadCandidateFile($candidateId, 'resumes', $file, $customFileName);

if (!$uploadResult['success']) {
    Response::error($uploadResult['error'] ?? 'Dosya yükleme hatası.', 400);
}

$cdnUrl = $uploadResult['cdn_url'];

// Cache busting: Tarayıcı/CDN eski dosyayı cache'den göstermesin diye
$cdnUrlVersioned = $cdnUrl . '?v=' . time();

// ─── Mevcut (Eski) Özgeçmiş Silme (Cleanup) ─────────────────────────────────
if (!empty($candidate['resume_url'])) {
    $oldPath = strtok($candidate['resume_url'], '?');
    if ($oldPath !== $cdnUrl) {
        try {
            $storageService->deleteFile($oldPath);
        } catch (Exception $e) {
            Logger::warn("Eski özgeçmiş silinemedi: " . $e->getMessage());
        }
    }
}

// ─── Veritabanını Güncelle ve Yüzde Hesapla ─────────────────────────────────
try {
    // DB'de resume_url güncellemesi (versiyonlu URL kaydedilir)
    $candidateModel->entity_update($candidateId, ['resume_url' => $cdnUrlVersioned]);

    // Güncel profili al ve yüzdeyi tekrar hesapla (Canlı CDN tepkisi)
    $updatedProfile = $candidateModel->getProfileById($candidateId);

    $completenessService = new ProfileCompletenessService();
    $completenessInfo = $completenessService->calculate($updatedProfile);

    Response::success([
        'resume_url' => $cdnUrlVersioned,
        'completeness' => $completenessInfo
    ], 'Özgeçmişiniz başarıyla yüklendi.');

} catch (Exception $e) {
    Logger::error("Resume yükleme sonrası veritabanı hatası (Aday: {$candidateId}): " . $e->getMessage());
    Response::error('Profil kaydedilirken bir hata oluştu.', 500);
}
