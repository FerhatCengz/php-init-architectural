<?php
/**
 * Endpoint: GET /api/admin/companies/get?id={companyId}
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('companies.read');

$identifier = trim((string) ($_GET['id'] ?? $_GET['slug'] ?? ''));
if ($identifier === '') {
    Response::error('Şirket ID veya slug zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$company = adminCompaniesFetchByIdentifier($db, $identifier);

if (!$company) {
    Response::error('Şirket bulunamadı.', 404);
}

Response::success($company);
