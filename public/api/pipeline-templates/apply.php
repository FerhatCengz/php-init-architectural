<?php
/**
 * [MODÜL: PIPELINE ŞABLON UYGULAMA]
 * Amaç: Seçilen şablondaki tüm aşamaları belirtilen ilana uygular (append).
 * Güvenlik: JWT + İlan yönetimi izni + Şirket izolasyonu (Hem şablon hem ilan kontrolü)
 * 
 * API: POST /api/pipeline-templates/apply
 * 
 * Body:
 * {
 *   "template_id": "UUID",
 *   "job_id": "UUID"
 * }
 * 
 * Mimar Notu: Mevcut pipeline'lar silinmez — şablon aşamaları SONUNA eklenir.
 *   Bu sayede adayı olan pipeline'lar zarar görmez.
 */

require_once __DIR__ . '/../common.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$valid = Validator::validate($input, [
    'template_id' => 'required',
    'job_id'      => 'required'
]);

$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

// İlan sahipliği kontrolü — ilan bu şirkete mi ait?
$jobModel = new Job();
$job = $jobModel->entity_readById($valid['job_id']);

if (!$job || $job['company_id'] !== $companyId) {
    Response::error('İlan bulunamadı veya bu şirkete ait değil.', 403);
}

try {
    $templateModel = new PipelineTemplate();
    $result = $templateModel->applyToJob(
        $valid['template_id'],
        $valid['job_id'],
        $companyId
    );

    Response::success($result, 'Şablon ilana başarıyla uygulandı.');

} catch (\InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400);
} catch (\Exception $e) {
    error_log("[KRİTİK_HATA] Pipeline şablon uygulama başarısız: " . $e->getMessage());
    Response::error('Şablon uygulanırken bir hata oluştu.', 500);
}
