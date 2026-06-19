<?php
/**
 * ============================================================================
 * ADMIN PROFİL GÜNCELLEME API
 * ============================================================================
 *
 * Endpoint : PUT /api/admin/auth/profile
 * Amaç     : Giriş yapmış admin'in KENDİ ad ve e-posta bilgisini günceller.
 *
 * MİMARİ KARAR:
 *   Hedef ID her zaman JWT'den alınır (body/param'dan DEĞİL) — admin yalnızca
 *   kendi profilini düzenleyebilir. Rol ve durum burada değişmez; bunlar
 *   admin-users modülünün (adminUsers.update / toggleStatus) sorumluluğundadır.
 *
 *   Doğrulama ve benzersizlik kontrolü admin-users/_helpers.php ile paylaşılır
 *   (DRY) — aynı kurallar tek kaynakta tutulur.
 *
 * YANIT YAPISI:
 *   me.php ile birebir aynı AdminMeData formatı döner; böylece frontend
 *   güncel kullanıcıyı doğrudan store'a yazabilir.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../../services/AuthStrategies.php';
require_once __DIR__ . '/../admin-users/_helpers.php';

// --------------------------------------------------------------------------
// GUARD: Sadece PUT
// --------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
    Response::error('Method Not Allowed', 405);
}

// --------------------------------------------------------------------------
// KİMLİK DOĞRULAMA — Sadece admin scope, kendi ID'si
// --------------------------------------------------------------------------
$jwtUser = AuthMiddleware::authorize(['admin']);
$adminId = $jwtUser['id'];

// --------------------------------------------------------------------------
// INPUT DOĞRULAMA (admin-users ile paylaşılan kurallar)
// --------------------------------------------------------------------------
$input = getJsonInput();
$base  = adminUsersValidateBase($input); // ['fullName' => ..., 'email' => ...]

$db = DbConnection::getInstance()->getConnection();

// Kendi kaydı hariç e-posta benzersiz olmalı
if (adminUsersEmailExists($db, $base['email'], $adminId)) {
    Response::error('Bu e-posta adresi başka bir admin kullanıcısına ait.', 409);
}

// --------------------------------------------------------------------------
// GÜNCELLE — yalnızca ad ve e-posta
// --------------------------------------------------------------------------
$stmt = $db->prepare("UPDATE admins SET name = :name, email = :email WHERE id = :id");
$stmt->bindValue(':id', $adminId);
$stmt->bindValue(':name', $base['fullName']);
$stmt->bindValue(':email', $base['email']);
$stmt->execute();

// --------------------------------------------------------------------------
// GÜNCEL VERİYİ AdminMeData formatında döndür (me.php ile aynı)
// --------------------------------------------------------------------------
$strategy = new AdminLoginStrategy();
$user     = $strategy->fetchUserById($db, $adminId);

if (!$user) {
    Logger::error("[ADMIN_PROFILE] Admin bulunamadı, ID: {$adminId}");
    Response::error('Kullanıcı bulunamadı. Oturum geçersiz.', 401);
}

$roles       = $strategy->extractRoles($user);
$permissions = $strategy->getEffectivePermissions($user);

// ["SUPER_ADMIN"] → [{"id": "super_admin", "name": "SUPER_ADMIN"}]
$rolesFormatted = array_map(
    static function (string $roleName): array {
        return [
            'id'   => strtolower(str_replace([' ', '-'], '_', $roleName)),
            'name' => $roleName,
        ];
    },
    $roles
);

$lastLoginAt = $user['last_login_at'] ?? $user['created_at'];

$meData = [
    'id'                  => $user['id'],
    'fullName'            => $user['name'],
    'email'               => $user['email'],
    'avatarUrl'           => $user['avatar_url'] ?? null,
    'roles'               => $rolesFormatted,
    'effectivePermissions'=> $permissions,
    'status'              => $user['status'] ?? 'active',
    'otpEnabled'          => !empty($user['otp_enabled']),
    'lastLoginAt'         => $lastLoginAt,
    'createdAt'           => $user['created_at'],
];

Logger::info("[ADMIN_PROFILE] Profil güncellendi, ID: {$adminId}");
Response::success($meData, 'Profil bilgileriniz güncellendi.');
