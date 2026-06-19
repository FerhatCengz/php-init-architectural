<?php
/**
 * [MODÜL: SÖZLEŞME LİSTELEME (PANEL)]
 * Amaç: Şirket yönetim panelinde sözleşmeleri listeler (aktif + pasif).
 * Auth: Company (JWT zorunlu), company_id scope
 * Method: GET
 * Querystring: ?type=job|event|both (opsiyonel)
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$user = requireAuth();

if (empty($user['context']['company_id'])) {
    Response::error('Bu endpoint sadece şirket hesapları içindir.', 403);
}

$companyId = $user['context']['company_id'];
$type = $_GET['type'] ?? null;

// Girdi doğrulama — geçersiz tip engellensin
if ($type && !in_array($type, ['job', 'event', 'both'], true)) {
    Response::error("Geçersiz tip. İzin verilenler: job, event, both", 400);
}

$contractModel = new CompanyContract();
$contracts = $contractModel->getAllByCompanyId($companyId, $type);

// Tip dönüşümleri (bool)
foreach ($contracts as &$c) {
    $c['is_required'] = (bool) $c['is_required'];
    $c['is_active'] = (bool) $c['is_active'];
}

Response::success($contracts);
