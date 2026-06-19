<?php
/**
 * [MODÜL: AKILLI PİPELINE ÖNERİLERİ]
 * 
 * Amaç: İş ilanının tipine göre Kanban board'a eklenebilecek
 * akıllı pipeline aşama önerilerini döndürür.
 * 
 * Güvenlik: JWT + Şirket izolasyonu (Job ownership kontrolü)
 * 
 * API: GET /api/pipelines/suggest?job_id=UUID
 * 
 * Response:
 * {
 *   "suggestions": [
 *     { "name": "Teknik Mülakat", "color": "#4f46e5", "description": "..." },
 *     ...
 *   ],
 *   "existing_count": 3,
 *   "job_type": "Tam Zamanlı"
 * }
 * 
 * Mimar Notu (DRY): İş mantığı PipelineSuggestionService'de merkezileştirildi.
 *   Bu endpoint sadece girdi doğrulama, yetki kontrolü ve response sarmalama yapar.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/PipelineSuggestionService.php';

// [1] JWT Kimlik Doğrulama
$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_PIPELINES);

// [2] HTTP Metod Kontrolü — Sadece GET kabul edilir
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// [3] Parametre Doğrulama
$jobId = $_GET['job_id'] ?? null;
if (!$jobId) {
    Response::error('job_id parametresi gereklidir.', 400);
}

// [4] Şirket ID'si — JWT context'inden alınır (Multi-tenancy güvenliği)
$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

// [5] Akıllı Öneri Motoru — Tüm iş mantığı servis katmanında (SRP)
try {
    $result = PipelineSuggestionService::getSuggestions($jobId, $companyId);
    Response::success($result);
} catch (\Exception $e) {
    // Beklenmeyen hata durumunda kullanıcıya genel mesaj, loga detay
    error_log("[KRİTİK_HATA] Pipeline öneri servisi başarısız: " . $e->getMessage());
    Response::error('Öneriler yüklenirken bir hata oluştu. Lütfen tekrar deneyin.', 500);
}
