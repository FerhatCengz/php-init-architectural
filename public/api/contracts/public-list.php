<?php
/**
 * [MODÜL: SÖZLEŞME HALKA AÇIK LİSTE]
 * Amaç: Adayların başvuru öncesi şirketin sözleşmelerini görüntülemesi.
 * Auth: Public (JWT opsiyonel — anonim erişim mümkün)
 * Method: GET
 * Querystring: ?company_id=UUID&type=job|event (zorunlu)
 *
 * Mühendislik Notu:
 *   Bu endpoint SADECE aktif ve zorunlu sözleşmeleri döner.
 *   Adayın başvuru formunda hangi sözleşmeleri kabul etmesi
 *   gerektiğini belirlemek için kullanılır.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId = trim($_GET['company_id'] ?? '');
$type = trim($_GET['type'] ?? '');

if (empty($companyId)) {
    Response::error('company_id parametresi gereklidir.', 400);
}

if (empty($type) || !in_array($type, ['job', 'event'], true)) {
    Response::error('type parametresi gereklidir (job veya event).', 400);
}

$contractModel = new CompanyContract();
$contracts = $contractModel->getActiveByCompanyId($companyId, $type);

// Bool dönüşümü
foreach ($contracts as &$c) {
    $c['is_required'] = (bool) $c['is_required'];
}

Response::success($contracts);
