<?php
/**
 * ME API
 * Endpoint: /auth/me
 * Method: GET
 * 
 * Amaç: Access Token'ın geçerliliğini kontrol eder ve kullanıcı bilgisini döner.
 * 
 * Mühendislik Notu: JWT payload yalnızca temel bilgileri içerir.
 * Company scope kullanıcıları için, Company modeli ile zenginleştirilmiş
 * veri döndürülür. Bu sayede frontend cookie'de user saklamak zorunda kalmaz.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../middleware/AuthMiddleware.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// 1. Auth Kontrolü — JWT payload'ı döner
$jwtUser = AuthMiddleware::authenticate();

// 2. DB'den Güncel Veriyi Çek (Strateji kullanarak)
// JWT içindeki veriler (özellikle otp_enabled) eski olabilir.
$db = DbConnection::getInstance()->getConnection();
require_once __DIR__ . '/../../services/AuthStrategies.php';

$freshUser = null;
try {
    $freshUser = LoginStrategyFactory::fetchUserById($db, $jwtUser['scope'], $jwtUser['id']);
} catch (Exception $e) {
    Logger::warn("[ME] Fresh user data update failed: " . $e->getMessage());
}

// 3. User Objesini Birleştir / Güncelle
if ($freshUser) {
    // JWT'den gelen temel bilgileri koru ama DB'den gelen güncel bilgileri ekle/üzerine yaz
    // Özellikle otp_enabled bilgisini ekle
    $jwtUser['otp_enabled'] = !empty($freshUser['otp_enabled']);

    // İsim/Rol değişikliği varsa onları da güncelleyebiliriz
    if (isset($freshUser['name']))
        $jwtUser['name'] = $freshUser['name'];
} else {
    $jwtUser['otp_enabled'] = false; // Fallback
}

$user = $jwtUser;

// 4. Scope'a göre zenginleştirme (Enrichment)
if (isset($user['scope'])) {
    if ($user['scope'] === 'company') {
        // 4a. User Details — company_users tablosundan title ve avatar
        if (isset($freshUser)) {
            $user['details'] = [
                'title' => $freshUser['title'] ?? null,
                'avatar_url' => $freshUser['avatar_url'] ?? null,
            ];
        }

        // 4b. Full Company Data
        $companySlug = $user['context']['company_slug'] ?? null; // JWT context'ten gelir

        if ($companySlug) {
            try {
                $companyModel = new Company();
                $companyData = $companyModel->getBySlug($companySlug);

                if ($companyData) {
                    $user['company'] = $companyData;
                }
            } catch (Exception $e) {
                Logger::warn("[ME] Company verisi çekilemedi: " . $e->getMessage());
            }
        }
    } elseif ($user['scope'] === 'candidate' && isset($freshUser)) {
        // Adaylar için profil verileri zenginleştirmesi (CV, Avatar, vb.)
        $user['profile'] = [
            'phone' => $freshUser['phone'] ?? null,
            'gender' => $freshUser['gender'] ?? null,
            'avatar_url' => $freshUser['avatar_url'] ?? null,
            'resume_url' => $freshUser['resume_url'] ?? null,
            'university' => $freshUser['university'] ?? null,
            'department' => $freshUser['department'] ?? null,
            'grade' => $freshUser['grade'] ?? null,
            'graduation_year' => $freshUser['graduation_year'] ?? null,
            'socials' => isset($freshUser['socials']) && is_string($freshUser['socials']) ? json_decode($freshUser['socials'], true) : ($freshUser['socials'] ?? null)
        ];

        // Mevcut context verisini güncel database hali ile ez (JWT eskiyebilir)
        $user['context'] = [
            'university' => $freshUser['university'] ?? null,
            'department' => $freshUser['department'] ?? null,
            'grade' => $freshUser['grade'] ?? null
        ];
    }
}

Response::success([
    'user' => $user
]);
