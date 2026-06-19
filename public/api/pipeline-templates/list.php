<?php
/**
 * [MODÜL: PIPELINE ŞABLON LİSTELEME]
 * Amaç: Şirketin tüm pipeline şablonlarını listeler.
 * Güvenlik: JWT + Şirket izolasyonu (company_id JWT'den alınır)
 * 
 * API: GET /api/pipeline-templates/list
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// Şirket ID'si JWT'den alınır — dışarıdan manipüle edilemez
$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

$templateModel = new PipelineTemplate();
$templates = $templateModel->getByCompanyId($companyId);

Response::success($templates);
