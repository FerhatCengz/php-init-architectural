<?php
/**
 * ============================================================================
 * ADMIN GİRİŞ API
 * ============================================================================
 *
 * Endpoint : POST /api/admin/auth/login
 * Amaç     : Yalnızca admin kullanıcılarına özgü giriş akışı.
 *
 * NEDEN AYRI BİR ENDPOINT? (SRP)
 *   /api/auth/login genel amaçlı (admin + company + candidate).
 *   Bu endpoint sadece admin scope'u için tasarlandı:
 *   - type alanı gerektirmez (her zaman admin)
 *   - AdminMeData formatında zengin kullanıcı verisi döner
 *   - Admin paneli frontend'inin beklediği yanıt yapısıyla birebir uyumlu
 *
 * YANIT YAPISI (AdminLoginResponseData):
 *   {
 *     access_token, refresh_token, expires_in, token_type,
 *     user: AdminMeData { id, fullName, email, avatarUrl, roles,
 *                         effectivePermissions, status, lastLoginAt, createdAt }
 *   }
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../services/JwtService.php';
require_once __DIR__ . '/../../../services/AuthStrategies.php';
require_once __DIR__ . '/../../../services/OtpService.php';

// --------------------------------------------------------------------------
// GUARD: Sadece POST
// --------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// --------------------------------------------------------------------------
// GİRDİ DOĞRULAMA
// --------------------------------------------------------------------------
$input = getJsonInput();

$valid = Validator::validate($input, [
    'email'    => 'required|email',
    'password' => 'required',
]);

// --------------------------------------------------------------------------
// KULLANICI GETİR (Admin stratejisi — sadece admins tablosu)
// --------------------------------------------------------------------------
$db       = DbConnection::getInstance()->getConnection();
$strategy = new AdminLoginStrategy();
$user     = $strategy->fetchUser($db, $valid['email']);

if (!$user) {
    Logger::warn("[ADMIN_LOGIN_FAILED] Bulunamadı: {$valid['email']}");
    Response::error('E-posta adresi veya şifre hatalı.', 401);
}

// --------------------------------------------------------------------------
// HESAP DURUMU KONTROLÜ
// --------------------------------------------------------------------------
// status kolonunu DB'den okuyoruz; yoksa (eski migration) 'active' varsayımı
$accountStatus = $user['status'] ?? 'active';

if ($accountStatus !== 'active') {
    Logger::warn("[ADMIN_LOGIN_BLOCKED] Pasif hesap: {$valid['email']}");
    Response::error('Hesabınız devre dışı bırakıldı. Lütfen sistem yöneticisiyle iletişime geçin.', 403);
}

// --------------------------------------------------------------------------
// E-POSTA DOĞRULAMA KONTROLÜ
// --------------------------------------------------------------------------
if (empty($user['email_verified_at'])) {
    Logger::warn("[ADMIN_LOGIN_BLOCKED] E-posta doğrulanmamış: {$valid['email']}");
    Response::error('E-posta adresiniz doğrulanmamış.', 403);
}

// --------------------------------------------------------------------------
// ŞİFRE DOĞRULAMA
// --------------------------------------------------------------------------
if (!password_verify($valid['password'], $user['password_hash'])) {
    Logger::warn("[ADMIN_LOGIN_FAILED] Yanlış şifre: {$valid['email']}");
    Response::error('E-posta adresi veya şifre hatalı.', 401);
}

// --------------------------------------------------------------------------
// 2FA (OTP) KONTROLÜ
// --------------------------------------------------------------------------
// otp_enabled açıksa, şifre doğru olsa bile OTP kodu zorunludur.
// Kod yoksa frontend'e require_otp ile ikinci adımı bildiririz; kod yanlışsa 401.
if (!empty($user['otp_enabled'])) {
    $otpCode = $input['otp_code'] ?? null;

    if (empty($otpCode)) {
        Logger::info("[ADMIN_LOGIN_OTP] 2FA kodu bekleniyor: {$valid['email']}");
        Response::error('Lütfen 2FA doğrulama kodunuzu girin.', 403, [
            'require_otp' => true,
        ]);
    }

    $otpService = new OtpService();
    if (!$otpService->verify($user['otp_secret'], $otpCode)) {
        Logger::warn("[ADMIN_LOGIN_FAILED] Geçersiz 2FA kodu: {$valid['email']}");
        Response::error('Geçersiz doğrulama kodu.', 401);
    }
}

// --------------------------------------------------------------------------
// JWT ÜRET
// --------------------------------------------------------------------------
$roles   = $strategy->extractRoles($user);
$context = $strategy->buildContext($user);

$payload = [
    'id'      => $user['id'],
    'email'   => $user['email'],
    'name'    => $user['name'],
    'scope'   => 'admin',
    'role'    => $roles,
    'context' => $context,
];

$jwtService   = JwtService::getInstance();
$accessToken  = $jwtService->generateToken($payload);
$refreshToken = $jwtService->createRefreshToken($user['id'], 'admin');

// --------------------------------------------------------------------------
// SON GİRİŞ ZAMANI GÜNCELLE
// --------------------------------------------------------------------------
// last_login_at kolonu yoksa sessizce atla (migration henüz çalışmamışsa)
try {
    $stmt = $db->prepare("UPDATE admins SET last_login_at = NOW() WHERE id = :id");
    $stmt->execute([':id' => $user['id']]);
} catch (\Exception $e) {
    Logger::warn('[ADMIN_LOGIN] last_login_at güncellenemedi: ' . $e->getMessage());
}

// --------------------------------------------------------------------------
// AdminMeData formatında kullanıcı verisi oluştur
// --------------------------------------------------------------------------
$permissions    = $strategy->getEffectivePermissions($user);
$rolesFormatted = array_map(
    static function (string $roleName): array {
        return [
            'id'   => strtolower(str_replace([' ', '-'], '_', $roleName)),
            'name' => $roleName,
        ];
    },
    $roles
);

$userData = [
    'id'                  => $user['id'],
    'fullName'            => $user['name'],
    'email'               => $user['email'],
    'avatarUrl'           => $user['avatar_url'] ?? null,
    'roles'               => $rolesFormatted,
    'effectivePermissions'=> $permissions,
    'status'              => $accountStatus,
    'otpEnabled'          => !empty($user['otp_enabled']),
    'lastLoginAt'         => date('c'),         // az önce giriş yapıldı
    'createdAt'           => $user['created_at'],
];

// --------------------------------------------------------------------------
// YANIT
// --------------------------------------------------------------------------
Logger::info("[ADMIN_LOGIN_SUCCESS] {$user['email']}");

Response::success([
    'access_token'  => $accessToken,
    'refresh_token' => $refreshToken,
    'expires_in'    => JwtService::ACCESS_TOKEN_EXPIRATION,
    'token_type'    => 'Bearer',
    'user'          => $userData,
], 'Giriş başarılı.');
