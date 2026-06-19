<?php
/**
 * Endpoint: DELETE /api/admin/roles/delete?id={id}
 * Rolü siler. Sistem rolleri ve atanmış (kullanıcısı olan) roller silinemez.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('roles.delete');

$id = adminRolesRequireId(getJsonInput());

$repo     = new AdminRoleRepository();
$existing = $repo->findById($id);
if (!$existing) {
    Response::error('Rol bulunamadı.', 404);
}
if ($existing['isSystem']) {
    Response::error('Sistem rolleri silinemez.', 403);
}
if ($existing['assignedUserCount'] > 0) {
    Response::error('Bu rol bir veya daha fazla admine atanmış; önce atamaları kaldırın.', 409);
}

$repo->delete($id);

Response::success(['id' => $id], 'Rol silindi.');
