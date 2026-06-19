<?php
/**
 * Endpoint: GET /api/admin/admin-users/list
 * Admin panel kullanıcılarını rolleri ve efektif izinleriyle listeler.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('adminUsers.read');

$db = DbConnection::getInstance()->getConnection();

$rows = $db->query("
    SELECT id, name, email, avatar_url, role, status, last_login_at, created_at
    FROM admins
    ORDER BY created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

$roleMap = adminUsersRoleMap($db);
$repo    = new AdminRoleRepository($db);

$users = array_map(
    static fn(array $row) => adminUsersShape($row, $roleMap, $repo),
    $rows
);

Response::success(['users' => $users], 'Admin kullanıcı listesi alındı.');
