<?php
/**
 * [MODÜL: PIPELINE ŞABLON DETAYI]
 * Amaç: Tek bir pipeline şablonunun detayını döner.
 * Güvenlik: JWT + Şirket izolasyonu (verifyOwnership)
 * 
 * API: GET /api/pipeline-templates/get?id=UUID
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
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

$templateModel = new PipelineTemplate();
$template = $templateModel->getById($templateId, $companyId);

if (!$template) {
    Response::error('Şablon bulunamadı veya bu şirkete ait değil.', 404);
}

Response::success($template);
