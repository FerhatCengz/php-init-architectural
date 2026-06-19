<?php
/**
 * ============================================================================
 * AUTH LOGIN API - YOUTHLEARN ATS
 * ============================================================================
 * 
 * AMAÇ: Kullanıcı tipine (admin, company, candidate) göre giriş yapmasını sağlar.
 * 
 * MİMARİ KARAR:
 * - Strategy Pattern kullanıldı. Her kullanıcı tipi kendi login stratejisine sahip.
 * - Single Responsibility: Her strateji sadece kendi tipinin login işlemini yapar.
 * - Open/Closed: Yeni kullanıcı tipi eklemek için sadece yeni strateji class'ı eklenir.
 * 
 * JWT PAYLOAD YAPISI (Tüm tipler için tutarlı):
 * {
 *   "id": "user-uuid",
 *   "email": "user@example.com",
 *   "name": "Ad Soyad",
 *   "scope": "admin|company|candidate",
 *   "role": ["ROLE1", "ROLE2"],
 *   "context": { ... tip'e özgü ek bilgiler ... }
 * }
 * 
 * @version 2.1.0
 * @author YOUTHLEARN Engineering
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/OtpService.php';

// -----------------------------------------------------------------------------
// GUARD: Sadece POST kabul edilir
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// -----------------------------------------------------------------------------
// INPUT VALIDATION
// -----------------------------------------------------------------------------
$input = getJsonInput();
$valid = Validator::validate($input, [
    'email' => 'required|email',
    'password' => 'required'
]);

$type = $input['type'] ?? 'company';
$db = DbConnection::getInstance()->getConnection();

// =============================================================================
// LOGIN STRATEJİLERİ (Strategy Pattern)
// Her kullanıcı tipi için ayrı login mantığı
// =============================================================================

/**
 * Temel Login Stratejisi Interface'i
 * Tüm login stratejileri bu kontratı uygular.
 */
// =============================================================================
// LOGIN STRATEJİLERİ
// =============================================================================
require_once __DIR__ . '/../../services/AuthStrategies.php';

// =============================================================================
// ANA LOGIN AKIŞI
// =============================================================================
try {
    // 1. Strateji Seçimi
    $strategy = LoginStrategyFactory::create($type);

    // 2. Kullanıcıyı Getir
    $user = $strategy->fetchUser($db, $valid['email']);

    // 3. Kullanıcı Kontrolü
    if (!$user) {
        Logger::error("[LOGIN_FAILED] Kullanıcı bulunamadı ({$type}): {$valid['email']}");
        Response::error('E-posta adresi veya şifre hatalı.', 401);
    }

    // 3.5 E-posta Doğrulama Kontrolü
    if (empty($user['email_verified_at'])) {
        Logger::warn("[LOGIN_BLOCKED] E-posta doğrulanmamış ({$type}): {$valid['email']}");
        Response::error('E-posta adresinizi doğrulamadınız. Lütfen giriş yapmadan önce e-posta adresinizi kontrol edin.');
    }

    // 4. Şifre Doğrulama
    if (!password_verify($valid['password'], $user['password_hash'])) {
        Logger::error("[LOGIN_FAILED] Şifre yanlış ({$type}): {$valid['email']}");
        Response::error('E-posta adresi veya şifre hatalı.', 401);
    }

    // 4.5 2FA (OTP) Kontrolü
    if (!empty($user['otp_enabled'])) {
        $otpCode = $input['otp_code'] ?? null;

        if (empty($otpCode)) {
            // Frontend'e 2FA'nın gerekli olduğunu bildir
            Response::error('Lütfen 2FA doğrulama kodunuzu girin.', 403, [
                'require_otp' => true
            ]);
        }

        $otpService = new OtpService();
        if (!$otpService->verify($user['otp_secret'], $otpCode)) {
            Response::error('Geçersiz doğrulama kodu.', 401);
        }
    }

    // 5. Rol ve Context Çıkarımı
    $roles = $strategy->extractRoles($user);
    $context = $strategy->buildContext($user);

    // 6. İsim Hesaplama
    $displayName = $user['name'] ?? trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));

    // 7. JWT Payload Hazırlama
    $payload = [
        'id' => $user['id'],
        'email' => $user['email'],
        'name' => $displayName,
        'scope' => $type,
        'role' => $roles,
        'context' => $context
    ];

    // 8. Token Üretimi (Access Token & Refresh Token)
    $jwtService = JwtService::getInstance();
    $accessToken = $jwtService->generateToken($payload);
    $refreshToken = $jwtService->createRefreshToken($user['id'], $type);

    // 9. Başarılı Log
    Logger::info("[LOGIN_SUCCESS] ({$type}): {$user['email']}");

    // 10. Response Oluşturma
    $responseData = array_merge([
        'access_token' => $accessToken,
        'refresh_token' => $refreshToken,
        'expires_in' => JwtService::ACCESS_TOKEN_EXPIRATION,
        'token_type' => 'Bearer',
        'user' => [
            'id' => $user['id'],
            'email' => $user['email'],
            'name' => $displayName,
            'scope' => $type,
            'role' => $roles,
            'otp_enabled' => !empty($user['otp_enabled']),
            // Mimar Notu: context olmadan frontend RoleGuard permissions'ı bulamaz
            // ve sidebar menü öğeleri login sonrası görünmez (yalnızca refresh'te düzelirdi).
            'context' => $context
        ]
    ], $strategy->buildResponseExtras($user));

    Response::success($responseData, 'Giriş başarılı.');

} catch (InvalidArgumentException $e) {
    // Geçersiz tip hatası
    Response::error($e->getMessage(), 400);

} catch (Exception $e) {
    // Beklenmeyen sistem hatası
    Logger::error("[LOGIN_SYSTEM_ERROR] " . $e->getMessage(), [
        'trace' => $e->getTraceAsString()
    ]);
    Response::error('Bir sistem hatası oluştu.', 500);
}
