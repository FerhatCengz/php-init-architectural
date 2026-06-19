<?php
/**
 * Endpoint: PUT /api/admin/admin-users/update?id={id}
 * Admin kullanıcının ad, e-posta ve rollerini günceller. Parola ve durum burada değişmez.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('adminUsers.update');

$input = getJsonInput();
$id    = adminUsersRequireId($input);
$base  = adminUsersValidateBase($input);

$db = DbConnection::getInstance()->getConnection();

$exists = $db->prepare("SELECT id FROM admins WHERE id = :id");
$exists->execute([':id' => $id]);
if (!$exists->fetchColumn()) {
    Response::error('Admin kullanıcı bulunamadı.', 404);
}

if (adminUsersEmailExists($db, $base['email'], $id)) {
    Response::error('Bu e-posta adresi başka bir admin kullanıcısına ait.', 409);
}

$slugs = adminUsersResolveSlugs($db, $input['roleIds'] ?? $input['roles'] ?? []);

$stmt = $db->prepare("
    UPDATE admins
    SET name = :name, email = :email, role = :role
    WHERE id = :id
");
$stmt->bindValue(':id', $id);
$stmt->bindValue(':name', $base['fullName']);
$stmt->bindValue(':email', $base['email']);
$stmt->bindValue(':role', json_encode($slugs, JSON_UNESCAPED_UNICODE));
$stmt->execute();

$row  = $db->query("SELECT id, name, email, avatar_url, role, status, last_login_at, created_at FROM admins WHERE id = " . $db->quote($id))->fetch(PDO::FETCH_ASSOC);
$user = adminUsersShape($row, adminUsersRoleMap($db), new AdminRoleRepository($db));

Response::success($user, 'Admin kullanıcı güncellendi.');
