<?php
/**
 * [MODÜL: PIPELINE SIRALAMA]
 * Amaç: Kanban board'daki sütun sırasını günceller (sürükle-bırak).
 * Güvenlik: JWT + Şirket izolasyonu (Job ownership kontrolü)
 * 
 * Mühendislik Notu:
 *   Transaction bloğu ile atomik sıra güncelleme — ya hepsi ya hiçbiri.
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_PIPELINES);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$valid = Validator::validate($input, [
    'job_id' => 'required',
    'order' => 'required'
]);

if (!is_array($valid['order'])) {
    Response::error('order bir dizi olmalıdır.', 400);
}

// Yetki kontrolü: İlan bu şirkete mi ait?
$jobModel = new Job();
$job = $jobModel->entity_readById($valid['job_id']);

if (!$job || $job['company_id'] !== $user['context']['company_id']) {
    Response::error('Yetkisiz erişim.', 403);
}

// Sıralama güncelle (Transaction model katmanında yönetilir)
$pipelineModel = new Pipeline();

try {
    $pipelineModel->reorder($valid['job_id'], $valid['order']);
    Response::success(null, 'Sıralama güncellendi.');
} catch (Exception $e) {
    Logger::error("Pipeline reorder hatası: " . $e->getMessage());
    Response::error('Sıralama güncellenemedi.', 500);
}
