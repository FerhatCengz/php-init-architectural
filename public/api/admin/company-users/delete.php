<?php

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('companyUsers.delete');

$input = getJsonInput();
$companyIdentifier = trim((string) ($input['company'] ?? ($_GET['company'] ?? '')));
$userId = trim((string) ($input['id'] ?? ($_GET['id'] ?? '')));

if ($companyIdentifier === '' || $userId === '') {
    Response::error('Şirket ve kullanıcı ID zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$company = adminCompanyUserResolveCompany($db, $companyIdentifier);
$existing = adminCompanyUserFetch($db, (string) $company['id'], $userId);

if (!$existing) {
    Response::error('Şirket kullanıcısı bulunamadı.', 404);
}

adminCompanyUserEnsureOwnerIntegrity($db, (string) $company['id'], $existing['roles'], null);

$stmt = $db->prepare('DELETE FROM company_users WHERE id = :id AND company_id = :companyId LIMIT 1');
$stmt->bindValue(':id', $userId);
$stmt->bindValue(':companyId', $company['id']);
$stmt->execute();

Response::success(null, 'Şirket kullanıcısı silindi.');
