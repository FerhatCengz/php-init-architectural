<?php
/**
 * [MODÜL: PIPELINE ŞABLON SİLME]
 * Amaç: Pipeline şablonunu kalıcı olarak siler.
 * Güvenlik: JWT + İlan yönetimi izni + Şirket izolasyonu
 * 
 * API: POST /api/pipeline-templates/delete?id=UUID
 * 
 * Mimar Notu: Şablon silme, aktif pipeline'ları etkilemez.
 *   Şablon zaten uygulanmış ilanlardaki pipeline'lar korunur.
 *   Çünkü apply sırasında aşamalar pipelines tablosuna kopyalanır,
 *   şablona FK bağımlılığı yoktur.
 */

require_once __DIR__ . '/../common.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$templateId = $_GET['id'] ?? null;
if (!$templateId) {
    Response::error('id parametresi gereklidir.', 400);
}

$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

// Sahiplik kontrolü
$templateModel = new PipelineTemplate();
$existing = $templateModel->verifyOwnership($templateId, $companyId);

if (!$existing) {
    Response::error('Şablon bulunamadı veya bu şirkete ait değil.', 404);
}

try {
    $templateModel->deleteTemplate($templateId);
    Response::success(null, 'Şablon başarıyla silindi.');

} catch (\Exception $e) {
    error_log("[KRİTİK_HATA] Pipeline şablon silme başarısız: " . $e->getMessage());
    Response::error('Şablon silinirken bir hata oluştu.', 500);
}
