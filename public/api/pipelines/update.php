<?php
/**
 * [MODÜL: PIPELINE GÜNCELLEME]
 * Amaç: Mevcut pipeline'ın adını, rengini, tipini veya sırasını günceller.
 * Güvenlik: JWT + Şirket izolasyonu (Pipeline → Job ownership kontrolü)
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_PIPELINES);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('id parametresi gereklidir.', 400);
}

$input = getJsonInput();

// Yetki kontrolü: Pipeline bu şirkete mi ait?
$pipelineModel = new Pipeline();
$record = $pipelineModel->verifyOwnership($id, $user['context']['company_id']);

if (!$record) {
    Response::error('Pipeline bulunamadı veya yetkiniz yok.', 404);
}

// Güncelleme (SQL bilgisi model katmanında)
$updated = $pipelineModel->updatePipeline($id, $input);

if (!$updated) {
    Response::error('Güncellenecek alan belirtilmedi.', 400);
}

Response::success(null, 'Pipeline güncellendi.');
