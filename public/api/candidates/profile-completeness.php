<?php
/**
 * [API: ADAY PROFİL DOLULUK ORANI]
 * Amaç: JWT ile doğrulanmış adayın profil doluluk oranını döner.
 * Başvuru yapabilmek için %75 eşiğini geçmesi gerekir.
 *
 * Endpoint: GET /api/candidates/profile-completeness
 * Auth: JWT (scope: candidate)
 *
 * Mühendislik Notu (SRP):
 *   Hesaplama mantığı ProfileCompletenessService'e devredilmiştir.
 *   Bu dosya sadece HTTP katmanı sorumluluğu taşır.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/Candidate.php';
require_once __DIR__ . '/../../services/ProfileCompletenessService.php';

// GUARD: Sadece GET kabul edilir
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// JWT Doğrulaması — Sadece giriş yapmış kullanıcılar erişebilir
$user = requireAuth();

// Aday ID'si: JWT payload'dan veya query string'den alınabilir
// Mimar Notu: Aday kendi profilini sorguluyorsa JWT'den, 
// şirket başka bir adayı sorguluyorsa query'den alınır.
$candidateId = $_GET['id'] ?? $user['id'] ?? null;

if (empty($candidateId)) {
    Response::error('Aday ID bulunamadı.', 400);
}

// ─── Model Katmanı: Veriyi Getir ────────────────────────────────────────────
$candidateModel = new Candidate();
$candidate = $candidateModel->getProfileById($candidateId);

if (!$candidate) {
    Response::error('Aday bulunamadı.', 404);
}

// ─── Servis Katmanı: Doluluk Oranını Hesapla ────────────────────────────────
$completenessService = new ProfileCompletenessService();
$result = $completenessService->calculate($candidate);

Response::success(
    $result,
    $result['is_eligible']
    ? 'Profiliniz başvuru için yeterli düzeyde tamamlanmış.'
    : 'Başvuru yapabilmek için profilinizi en az %' . $result['threshold'] . ' oranında tamamlamanız gerekmektedir.'
);
