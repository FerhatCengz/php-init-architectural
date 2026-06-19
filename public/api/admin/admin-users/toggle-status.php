<?php
/**
 * Endpoint: PATCH /api/admin/admin-users/toggle-status?id={id}
 * Admin kullanıcının durumunu active/inactive arasında değiştirir.
 * Güvenlik: Admin kendi hesabını pasifleştiremez (kendini kilitlemeyi önler).
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'PATCH') {
    Response::error('Method Not Allowed', 405);
}

$admin = AuthMiddleware::requireAdminPermission('adminUsers.toggleStatus');

$input = getJsonInput();
$id    = adminUsersRequireId($input);

$db = DbConnection::getInstance()->getConnection();

$stmt = $db->prepare("SELECT status FROM admins WHERE id = :id");
$stmt->execute([':id' => $id]);
$current = $stmt->fetchColumn();
if ($current === false) {
    Response::error('Admin kullanıcı bulunamadı.', 404);
}

// İstemci açık bir hedef durum gönderebilir; yoksa mevcut durumu tersine çevir.
if (array_key_exists('status', $input)) {
    $next = $input['status'] === 'inactive' ? 'inactive' : 'active';
} else {
    $next = $current === 'active' ? 'inactive' : 'active';
}

if ($next === 'inactive' && $id === ($admin['id'] ?? null)) {
    Response::error('Kendi hesabınızı pasifleştiremezsiniz.', 409);
}

$update = $db->prepare("UPDATE admins SET status = :status WHERE id = :id");
$update->execute([':status' => $next, ':id' => $id]);

Response::success(['id' => $id, 'status' => $next], 'Durum güncellendi.');
