<?php
/**
 * Endpoint: DELETE /api/admin/admin-users/delete?id={id}
 * Admin kullanıcıyı kalıcı olarak siler.
 * Güvenlik: Admin kendi hesabını ve son aktif SUPER_ADMIN hesabını silemez.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    Response::error('Method Not Allowed', 405);
}

$admin = AuthMiddleware::requireAdminPermission('adminUsers.delete');

$input = getJsonInput();
$id    = adminUsersRequireId($input);

if ($id === ($admin['id'] ?? null)) {
    Response::error('Kendi admin hesabınızı silemezsiniz.', 409);
}

$db = DbConnection::getInstance()->getConnection();

$stmt = $db->prepare("SELECT id, role, status FROM admins WHERE id = :id LIMIT 1");
$stmt->execute([':id' => $id]);
$target = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$target) {
    Response::error('Admin kullanıcı bulunamadı.', 404);
}

$targetRoles = json_decode($target['role'] ?? '[]', true) ?: [];
$isTargetActiveSuperAdmin = ($target['status'] ?? 'active') === 'active'
    && in_array('SUPER_ADMIN', $targetRoles, true);

if ($isTargetActiveSuperAdmin) {
    $activeSuperAdminCount = (int) $db
        ->query("
            SELECT COUNT(*)
            FROM admins
            WHERE status = 'active'
              AND JSON_CONTAINS(role, JSON_QUOTE('SUPER_ADMIN'))
        ")
        ->fetchColumn();

    if ($activeSuperAdminCount <= 1) {
        Response::error('Son aktif Süper Admin kullanıcısı silinemez.', 409);
    }
}

$delete = $db->prepare("DELETE FROM admins WHERE id = :id LIMIT 1");
$delete->execute([':id' => $id]);

Response::success(['id' => $id], 'Admin kullanıcı silindi.');
