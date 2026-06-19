<?php
/**
 * [MODÜL: PIPELINE LİSTELEME]
 * Amaç: İlana ait pipeline'ları sıralı olarak listeler.
 * Güvenlik: JWT + Şirket izolasyonu (Job ownership kontrolü)
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_PIPELINES);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$jobId = $_GET['job_id'] ?? null;
if (!$jobId) {
    Response::error('job_id parametresi gereklidir.', 400);
}

// Yetki kontrolü: İlan bu şirkete mi ait?
$jobModel = new Job();
$job = $jobModel->entity_readById($jobId);

if (!$job) {
    Response::error('İlan bulunamadı.', 404);
}

if ($job['company_id'] !== $user['context']['company_id']) {
    Response::error('Bu ilanın süreçlerini görüntüleme yetkiniz yok.', 403);
}

// Pipeline listesi (SQL bilgisi model katmanında)
$pipelineModel = new Pipeline();
$pipelines = $pipelineModel->getByJobId($jobId);

Response::success($pipelines);
