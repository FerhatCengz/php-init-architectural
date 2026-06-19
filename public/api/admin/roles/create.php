<?php
/**
 * Endpoint: POST /api/admin/roles/create
 * Yeni admin rolü oluşturur (is_system=0). slug, ad'dan türetilir.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('roles.create');

$payload = adminRolesValidatePayload(getJsonInput());

$repo = new AdminRoleRepository();
$role = $repo->create(
    $payload['name'],
    $payload['description'],
    $payload['status'],
    $payload['permissions']
);

Response::success($role, 'Rol oluşturuldu.', 201);
