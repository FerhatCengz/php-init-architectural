<?php
/**
 * ============================================================================
 * ADMIN ME API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/auth/me
 * Amaç     : Giriş yapmış admin'in güncel profil ve yetki bilgisini döner.
 *
 * MİMARİ KARAR:
 *   Bu endpoint yalnızca scope='admin' olan JWT'leri kabul eder.
 *   Şirket veya aday token'ıyla 403 döner — scope izolasyonu bilinçli.
 *
 * FRONTEND KULLANIMI:
 *   AdminAuthContext bu endpoint'i useAdminMe hook'u üzerinden çağırır.
 *   staleTime: 5 dakika → gereksiz istek yapılmaz.
 *   Token yenileme (refresh) sonrası da bu endpoint yeniden çağrılmaz;
 *   login'de dönen user verisi me cache'ine yazılır.
 *
 * YANIT YAPISI (AdminMeData):
 *   { id, fullName, email, avatarUrl, roles, effectivePermissions,
 *     status, lastLoginAt, createdAt }
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../../../services/AuthStrategies.php';

// --------------------------------------------------------------------------
// GUARD: Sadece GET
// --------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// --------------------------------------------------------------------------
// KİMLİK DOĞRULAMA — Sadece admin scope
// --------------------------------------------------------------------------
// authorize() scope kontrolü yapar; admin değilse 403 döner
$jwtUser = AuthMiddleware::authorize(['admin']);

// --------------------------------------------------------------------------
// VERİTABANINDAN GÜNCEL VERİYİ ÇEK
// --------------------------------------------------------------------------
// JWT içindeki veriler stale olabilir (rol değişikliği, şifre sıfırlama vb.)
// Her /me isteğinde DB'den taze veri çekerek tutarsızlıkları önlüyoruz.
$db       = DbConnection::getInstance()->getConnection();
$strategy = new AdminLoginStrategy();
$user     = $strategy->fetchUserById($db, $jwtUser['id']);

if (!$user) {
    Logger::error("[ADMIN_ME] Admin bulunamadı, ID: {$jwtUser['id']}");
    Response::error('Kullanıcı bulunamadı. Oturum geçersiz.', 401);
}

// --------------------------------------------------------------------------
// HESAP DURUMU KONTROLÜ
// --------------------------------------------------------------------------
$accountStatus = $user['status'] ?? 'active';

if ($accountStatus !== 'active') {
    Logger::warn("[ADMIN_ME] Pasif hesap erişimi engellendi: {$user['email']}");
    Response::error('Hesabınız devre dışı. Lütfen sistem yöneticisiyle iletişime geçin.', 403);
}

// --------------------------------------------------------------------------
// AdminMeData formatında yanıt oluştur
// --------------------------------------------------------------------------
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

// last_login_at yoksa created_at ile doldur (migration öncesi uyumluluk)
$lastLoginAt = $user['last_login_at'] ?? $user['created_at'];

$meData = [
    'id'                  => $user['id'],
    'fullName'            => $user['name'],
    'email'               => $user['email'],
    'avatarUrl'           => $user['avatar_url'] ?? null,
    'roles'               => $rolesFormatted,
    'effectivePermissions'=> $permissions,
    'status'              => $accountStatus,
    'otpEnabled'          => !empty($user['otp_enabled']),
    'lastLoginAt'         => $lastLoginAt,
    'createdAt'           => $user['created_at'],
];

// --------------------------------------------------------------------------
// YANIT
// --------------------------------------------------------------------------
Response::success($meData);
