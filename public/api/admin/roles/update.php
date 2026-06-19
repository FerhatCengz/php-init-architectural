<?php
/**
 * Endpoint: PUT /api/admin/roles/update?id={id}
 * Mevcut rolü günceller. Sistem rolleri (is_system=1) düzenlenemez. Slug değişmez.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('roles.update');

$input = getJsonInput();
$id    = adminRolesRequireId($input);

$repo     = new AdminRoleRepository();
$existing = $repo->findById($id);
if (!$existing) {
    Response::error('Rol bulunamadı.', 404);
}
if ($existing['isSystem']) {
    Response::error('Sistem rolleri düzenlenemez.', 403);
}

$payload = adminRolesValidatePayload($input);
$role    = $repo->update($id, $payload['name'], $payload['description'], $payload['status'], $payload['permissions']);

Response::success($role, 'Rol güncellendi.');
