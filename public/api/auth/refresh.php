<?php
/**
 * REFRESH TOKEN API
 * Endpoint: /auth/refresh
 * Method: POST
 * 
 * Amaç: Süresi dolan Access Token'ı yenilemek.
 * Güvenlik: Refresh Token Rotation kullanır (Her kullanımda token yenilenir).
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/JwtService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// 1. Input Al
$input = getJsonInput();
$refreshToken = $input['refresh_token'] ?? null;

if (!$refreshToken) {
    Response::error('Refresh token gerekli.', 400);
}

// 2. Token Verification & User Info
$jwtService = JwtService::getInstance();

// ÖNCE token'ı doğrula ve kullanıcı bilgilerini al.
// Çünkü rotate ettikten sonra token revoke edilmiş olacağı için doğrulayamayız.
$verification = $jwtService->verifyRefreshToken($refreshToken);

if (!$verification) {
    Response::error('Geçersiz oturum.', 401);
}

$userId = $verification['user_id'];
$userType = $verification['user_type'];

// 3. Token Rotation
$newRefreshToken = $jwtService->rotateRefreshToken($refreshToken);

if (!$newRefreshToken) {
    // Geçersiz veya süresi dolmuş veya iptal edilmiş token
    Response::error('Geçersiz oturum. Lütfen tekrar giriş yapın.', 401);
}

// 4. Yeni Access Token Üretimi

// 4. Yeni Access Token Üretimi

// LoginStrategyFactory kullanarak kullanıcının güncel bilgilerini veritabanından çek
require_once __DIR__ . '/../../services/AuthStrategies.php';
require_once __DIR__ . '/../../db/DbConnection.php'; // DB connection için

$db = DbConnection::getInstance()->getConnection();
$user = LoginStrategyFactory::fetchUserById($db, $userType, $userId);

if (!$user) {
    // Kullanıcı silinmiş olabilir
    Response::error('Kullanıcı bulunamadı.', 401);
}

// Stratejiyi al
$strategy = LoginStrategyFactory::create($userType);

// Rol ve Context Çıkarımı (Tıpkı login.php'deki gibi)
$roles = $strategy->extractRoles($user);
$context = $strategy->buildContext($user);

// İsim Hesaplama
$displayName = $user['name'] ?? trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));

// Tam Payload oluştur
$payload = [
    'id' => $user['id'],
    'email' => $user['email'],
    'name' => $displayName,
    'scope' => $userType,
    'role' => $roles,
    'context' => $context
];

// Yeni Access Token
$accessToken = $jwtService->generateToken($payload);

Logger::info("[REFRESH_SUCCESS] User: {$userId}");

Response::success([
    'access_token' => $accessToken,
    'refresh_token' => $newRefreshToken,
    'expires_in' => JwtService::ACCESS_TOKEN_EXPIRATION,
    'token_type' => 'Bearer'
]);
