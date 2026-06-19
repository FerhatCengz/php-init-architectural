<?php
/**
 * ============================================================================
 * ADMIN TOKEN YENİLEME API
 * ============================================================================
 *
 * Endpoint : POST /api/admin/auth/refresh
 * Amaç     : Süresi dolan access token'ı refresh token kullanarak yeniler.
 *
 * GÜVENLİK:
 *   - Refresh Token Rotation: Her kullanımda yeni refresh token üretilir,
 *     eski geçersiz kılınır. Çalınan token tekrar kullanılamaz.
 *   - scope='admin' doğrulaması yapılır — başka scope refresh token'ı reddedilir.
 *
 * FRONTEND KULLANIMI:
 *   adminHttpClient.ts, 401 aldığında bu endpoint'i interceptor üzerinden çağırır.
 *   Ham axios ile yapılır (this.client değil) — sonsuz döngü önlenir.
 *
 * YANIT YAPISI:
 *   { access_token, refresh_token, expires_in, token_type }
 *   (AdminLoginResponseData'dan user alanı olmadan — refresh'te user bilgisi döndürülmez)
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../services/JwtService.php';
require_once __DIR__ . '/../../../services/AuthStrategies.php';

// --------------------------------------------------------------------------
// GUARD: Sadece POST
// --------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// --------------------------------------------------------------------------
// GİRDİ DOĞRULAMA
// --------------------------------------------------------------------------
$input        = getJsonInput();
$refreshToken = $input['refresh_token'] ?? null;

if (!$refreshToken) {
    Response::error('Refresh token gerekli.', 400);
}

// --------------------------------------------------------------------------
// TOKEN DOĞRULAMA
// --------------------------------------------------------------------------
$jwtService   = JwtService::getInstance();
$verification = $jwtService->verifyRefreshToken($refreshToken);

if (!$verification) {
    Logger::warn('[ADMIN_REFRESH] Geçersiz veya süresi dolmuş refresh token.');
    Response::error('Oturum süresi doldu. Lütfen tekrar giriş yapın.', 401);
}

$userId   = $verification['user_id'];
$userType = $verification['user_type'];

// --------------------------------------------------------------------------
// SCOPE KONTROLÜ — Sadece admin token'ları kabul edilir
// --------------------------------------------------------------------------
if ($userType !== 'admin') {
    Logger::warn("[ADMIN_REFRESH] Yanlış scope: {$userType}, user: {$userId}");
    Response::error('Bu endpoint yalnızca admin oturumlarına özeldir.', 403);
}

// --------------------------------------------------------------------------
// TOKEN ROTATION — Eski token'ı iptal et, yenisini oluştur
// --------------------------------------------------------------------------
// ÖNEMLI: Rotation'dan ÖNCE kullanıcıyı çek.
// Rotation sonrası orijinal token geçersiz olacağından doğrulama yapılamaz.
$newRefreshToken = $jwtService->rotateRefreshToken($refreshToken);

if (!$newRefreshToken) {
    Logger::warn("[ADMIN_REFRESH] Token rotate edilemedi — iptal edilmiş olabilir, user: {$userId}");
    Response::error('Geçersiz oturum. Lütfen tekrar giriş yapın.', 401);
}

// --------------------------------------------------------------------------
// KULLANICININ GÜNCEL BİLGİSİNİ ÇEK (Yeni JWT payload için)
// --------------------------------------------------------------------------
$db       = DbConnection::getInstance()->getConnection();
$strategy = new AdminLoginStrategy();
$user     = $strategy->fetchUserById($db, $userId);

if (!$user) {
    Logger::error("[ADMIN_REFRESH] Admin silinmiş veya bulunamadı: {$userId}");
    Response::error('Kullanıcı bulunamadı.', 401);
}

// Pasif hesap kontrolü
if (($user['status'] ?? 'active') !== 'active') {
    Logger::warn("[ADMIN_REFRESH] Pasif hesap refresh denemesi: {$user['email']}");
    Response::error('Hesabınız devre dışı bırakıldı.', 403);
}

// --------------------------------------------------------------------------
// YENİ ACCESS TOKEN OLUŞTUR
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

$accessToken = $jwtService->generateToken($payload);

// --------------------------------------------------------------------------
// YANIT
// --------------------------------------------------------------------------
Logger::info("[ADMIN_REFRESH_SUCCESS] {$user['email']}");

Response::success([
    'access_token'  => $accessToken,
    'refresh_token' => $newRefreshToken,
    'expires_in'    => JwtService::ACCESS_TOKEN_EXPIRATION,
    'token_type'    => 'Bearer',
]);
