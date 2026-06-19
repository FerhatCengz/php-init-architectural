<?php

/**
 * [MODÜL: OAUTH GİRİŞ]
 * Endpoint: POST /api/auth/oauth-login
 * 
 * Amaç: Adayların OAuth sağlayıcıları (Google vb.) ile sisteme kayıt olması veya giriş yapmasını sağlar.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../services/OAuth/OAuthTokenVerifier.php';
require_once __DIR__ . '/../../services/AuthStrategies.php';
require_once __DIR__ . '/../../models/OAuthIdentity.php';
require_once __DIR__ . '/../../models/Candidate.php';

// GUARD
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();
$valid = Validator::validate($input, [
    'provider' => 'required'
]);

$provider = $valid['provider'];

try {
    // 1. Token/Code Doğrulama (Strategy Pattern)
    $verifier = OAuthTokenVerifierFactory::create($provider);

    // Google: ['provider'=>'google', 'id_token'=>'...']
    // LinkedIn: ['provider'=>'linkedin', 'code'=>'...', 'redirect_uri'=>'...']
    $payload = $verifier->verify($input);

    $db = DbConnection::getInstance()->getConnection();
    // Transaction başlatalım (Yeni kullanıcı/linkleme işlemleri için)
    $db->beginTransaction();

    $oauthModel = new OAuthIdentity();
    $candidateModel = new Candidate();

    $candidateId = null;
    $isNewUser = false;
    $linkedExisting = false;

    // 2. OAuth Kimliği Mevcut Mu Kontrolü
    $existingIdentity = $oauthModel->findByProviderAndId($provider, $payload->providerId);

    if ($existingIdentity) {
        // Zaten kayıtlı bir kimlik var. User id'sini al.
        $candidateId = $existingIdentity['candidate_id'];
        $oauthModel->updateLastLogin($existingIdentity['id']);
    } else {
        // 3. Kimlik yok. E-posta ile Candidate tablosunda eşleşme ara.
        $existingCandidate = $candidateModel->findByEmail($payload->email);

        if ($existingCandidate) {
            // Mevcut hesaba bu kimliği BAĞLA
            $candidateId = $existingCandidate['id'];
            $oauthModel->linkIdentity($candidateId, $provider, $payload);
            $linkedExisting = true;
        } else {
            // 4. Hiçbir yerde kayıt yok. YENİ Aday oluştur.
            // İsimleri ayır (Google tek parça "name" veya "given_name" vs verebiliyor, DTO'dan alıyoruz)
            $parts = explode(' ', $payload->name, 2);
            $firstName = $parts[0] ?: 'User';
            $lastName = $parts[1] ?? '.';

            $candidateId = $candidateModel->createFromOAuth(
                $payload->email,
                $firstName,
                $lastName,
                $payload->avatar,
                $provider
            );
            $oauthModel->linkIdentity($candidateId, $provider, $payload);
            $isNewUser = true;
        }
    }

    $db->commit();

    // 5. Normal Login Prosedürü = JWT Üretimi
    // Candidate stratejisini kullanarak rol ve context alacağız.
    $strategy = LoginStrategyFactory::create('candidate');
    // $user = $strategy->fetchUser($db, $payload->email);

    $user = $strategy->fetchUserById($db, $candidateId);

    if (!$user) {
        throw new Exception("Kullanıcı oluşturuldu ancak veritabanından okunamadı.");
    }

    $roles = $strategy->extractRoles($user);
    $context = $strategy->buildContext($user);

    $displayName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
    if (empty($displayName)) $displayName = $user['name'] ?? 'User';

    // JWT Payload Hazırlama
    $jwtPayload = [
        'id' => $user['id'],
        'email' => $user['email'],
        'name' => $displayName,
        'scope' => 'candidate',
        'role' => $roles,
        'context' => $context
    ];

    $jwtService = JwtService::getInstance();
    $accessToken = $jwtService->generateToken($jwtPayload);
    // Refresh token modeli $user['id'] için
    $refreshToken = $jwtService->createRefreshToken($user['id'], 'candidate');

    Logger::info("[OAUTH_LOGIN_SUCCESS] ({$provider}): {$payload->email} (New: " . ($isNewUser ? 'Yes' : 'No') . ")");

    Response::success([
        'access_token' => $accessToken,
        'refresh_token' => $refreshToken,
        'expires_in' => JwtService::ACCESS_TOKEN_EXPIRATION,
        'token_type' => 'Bearer',
        'is_new_user' => $isNewUser,
        'linked_existing' => $linkedExisting,
        'user' => [
            'id' => $user['id'],
            'email' => $user['email'],
            'name' => $displayName,
            'scope' => 'candidate',
            'role' => $roles,
            'context' => $context,
            'avatar_url' => $user['avatar_url'] ?? null
        ]
    ], 'Giriş başarılı.');
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400);
} catch (OAuthException $e) {
    Logger::warn("[OAUTH_AUTH_FAILED] {$e->getMessage()}");
    Response::error($e->getMessage(), 401);
} catch (Exception $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    Logger::error("[OAUTH_SYSTEM_ERROR] " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
    Response::error('Bir sistem hatası oluştu.', 500);
}
