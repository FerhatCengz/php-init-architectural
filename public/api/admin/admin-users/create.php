<?php
/**
 * Endpoint: POST /api/admin/admin-users/create
 * Yeni admin kullanıcı oluşturur. Geçici parola + doğrulama tokenı üretilir;
 * kullanıcı davet/parola belirleme akışıyla erişim kazanır (company-users deseni).
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../../../services/Mail/MailManager.php';
require_once __DIR__ . '/../../../services/EmailTemplate.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('adminUsers.create');

$input = getJsonInput();
$base  = adminUsersValidateBase($input);
$isActive = ($input['isActive'] ?? true) ? 'active' : 'inactive';

$db = DbConnection::getInstance()->getConnection();

if (adminUsersEmailExists($db, $base['email'])) {
    Response::error('Bu e-posta adresi zaten bir admin kullanıcısına ait.', 409);
}

$slugs = adminUsersResolveSlugs($db, $input['roleIds'] ?? $input['roles'] ?? []);

$id           = GuidHelper::generate();
$token        = bin2hex(random_bytes(32));
$tempPassword = bin2hex(random_bytes(16));

$stmt = $db->prepare("
    INSERT INTO admins (id, name, email, role, password_hash, status, verification_token, email_verified_at)
    VALUES (:id, :name, :email, :role, :passwordHash, :status, :verificationToken, NULL)
");
$stmt->bindValue(':id', $id);
$stmt->bindValue(':name', $base['fullName']);
$stmt->bindValue(':email', $base['email']);
$stmt->bindValue(':role', json_encode($slugs, JSON_UNESCAPED_UNICODE));
$stmt->bindValue(':passwordHash', password_hash($tempPassword, PASSWORD_BCRYPT));
$stmt->bindValue(':status', $isActive);
$stmt->bindValue(':verificationToken', $token);
$stmt->execute();

// Davet e-postası — best-effort, hata akışı bloke etmez (company-users deseni).
try {
    $verifyLink = EnvLoader::get('FRONTEND_URL') . '/#/davet-kabul?token=' . $token . '&email=' . urlencode($base['email']);
    $mailManager = new MailManager();
    $htmlBody = '<p>YOUTHLEARN Admin paneline davet edildiniz.</p>'
        . '<p><a href="' . htmlspecialchars($verifyLink) . '">Daveti kabul edip parolanızı belirleyin</a></p>';
    $mailManager->send($base['email'], 'YOUTHLEARN - Admin Paneli Daveti', $htmlBody);
} catch (Exception $mailError) {
    Logger::error('[ADMIN_USER_INVITE] Davet e-postası gönderilemedi: ' . $mailError->getMessage());
}

$row  = $db->query("SELECT id, name, email, avatar_url, role, status, last_login_at, created_at FROM admins WHERE id = " . $db->quote($id))->fetch(PDO::FETCH_ASSOC);
$user = adminUsersShape($row, adminUsersRoleMap($db), new AdminRoleRepository($db));

Response::success($user, 'Admin kullanıcı oluşturuldu.', 201);
