<?php
/**
 * Endpoint: GET /api/admin/roles/list
 * Tüm admin rollerini izin sayısı ve atanmış admin sayısıyla listeler.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('roles.read');

$repo  = new AdminRoleRepository();
$roles = $repo->list();

Response::success(['roles' => $roles], 'Rol listesi alındı.');
