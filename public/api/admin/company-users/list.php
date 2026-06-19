<?php

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('companyUsers.read');

$companyIdentifier = trim((string) ($_GET['company'] ?? ''));
if ($companyIdentifier === '') {
    Response::error('Şirket zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();
$company = adminCompanyUserResolveCompany($db, $companyIdentifier);

$stmt = $db->prepare("
    SELECT
        id,
        company_id AS companyId,
        name,
        email,
        title,
        role,
        avatar_url AS avatarUrl,
        email_verified_at AS emailVerifiedAt,
        created_at AS createdAt,
        updated_at AS updatedAt
    FROM company_users
    WHERE company_id = :companyId
    ORDER BY created_at DESC
");
$stmt->bindValue(':companyId', $company['id']);
$stmt->execute();
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($users as &$user) {
    $user['roles'] = json_decode((string) ($user['role'] ?? '[]'), true) ?: [];
    unset($user['role']);
}
unset($user);

Response::success([
    'company' => $company,
    'users' => $users,
    'roles' => adminCompanyUserRoles(),
]);
