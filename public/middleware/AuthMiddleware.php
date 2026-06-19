<?php
// middleware/AuthMiddleware.php

require_once __DIR__ . '/../services/JwtService.php';
require_once __DIR__ . '/../services/AdminRoleRepository.php';

class AuthMiddleware
{
    /**
     * İsteğin JWT token içerip içermediğini kontrol eder.
     * @return array Decoded user data
     */
    public static function authenticate()
    {
        $headers = getallheaders();
        $authHeader = isset($headers['Authorization']) ? $headers['Authorization'] : (isset($headers['authorization']) ? $headers['authorization'] : null);

        if (!$authHeader) {
            self::unauthorizedResponse('Authorization header eksik.');
        }

        if (!preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
            self::unauthorizedResponse('Token formatı geçersiz.');
        }

        $token = $matches[1];
        $payload = JwtService::getInstance()->validateToken($token);

        if (!$payload) {
            self::unauthorizedResponse('Geçersiz veya süresi dolmuş token.');
        }

        return $payload;
    }

    /**
     * Kullanıcının belirli bir scope ve role sahip olup olmadığını kontrol eder.
     * Kullanım: AuthMiddleware::authorize(['admin'], ['SUPER_ADMIN'])
     */
    public static function authorize(array $allowedScopes = [], array $allowedRoles = [])
    {
        $user = self::authenticate();

        // 1. Scope Kontrolü (admin, company, candidate)
        if (!empty($allowedScopes) && !in_array($user['scope'], $allowedScopes)) {
            self::forbiddenResponse('Bu alana erişim yetkiniz yok (Scope).');
        }

        // 2. Role Kontrolü (Çoklu Rol Desteği)
        if (!empty($allowedRoles)) {
            $userRoles = $user['role'];

            // user['role'] artık bir array olmalı.
            // Eski string formatında geldiyse array'e çevirelim (backward compatibility)
            if (is_string($userRoles)) {
                $userRoles = [$userRoles];
            }
            if (!is_array($userRoles)) {
                $userRoles = [];
            }

            // Kesişim var mı? (User rollerinden EN AZ BİRİ allowedRoles içinde mi?)
            $hasRole = !empty(array_intersect($userRoles, $allowedRoles));

            if (!$hasRole) {
                self::forbiddenResponse('Bu işlem için yetkiniz yetersiz (Role).');
            }
        }

        return $user;
    }

    /**
     * ADMIN YETKİ GUARD'LARI (tek yetkili enforcement noktası)
     * ------------------------------------------------------------------
     * Tüm admin endpoint'leri erişim kararını buradan alır. Daha önce bu mantık
     * ~13 yere kopyalanmıştı; tek kaynağa toplandı (DRY/SRP/OCP).
     *
     * Karar `context.permissions` (JWT efektif izinleri) üzerinden verilir.
     * SUPER_ADMIN kısa-devresi YALNIZCA burada yaşar: süper admin'in token'ı
     * henüz yeni bir izni içermese bile (katalog büyüdüğünde) her zaman geçer.
     */

    /** Request-ömürlü izin memo'su: rol seti (slug) → efektif izinler. */
    private static array $permCache = [];

    /**
     * Admin'in belirli bir izne sahip olup olmadığını döndürür (403 ATMAZ).
     * Koşullu filtreleme (ör. dashboard metrikleri) için de kullanılır.
     *
     * KAYNAK: İzinler token'ın (bayatlayabilen) context.permissions'ından DEĞİL,
     * token'ın rol slug'larından DB'den CANLI çözülür → /me ve frontend ile tam tutarlı;
     * rol aktifleme/izin düzenleme/iptal anında etkili olur. Rol seti istek içinde
     * değişmediği için sonuç memoize edilir (istek başına tek sorgu).
     */
    public static function adminHasPermission(array $admin, string $permission): bool
    {
        $roles = $admin['role'] ?? [];
        if (is_string($roles)) {
            $roles = [$roles];
        }

        if (in_array('SUPER_ADMIN', $roles, true)) {
            return true; // ← SUPER_ADMIN bypass — enforcement'taki TEK nokta
        }

        $key = implode(',', $roles);
        if (!isset(self::$permCache[$key])) {
            self::$permCache[$key] = (new AdminRoleRepository())->effectivePermissionsForSlugs($roles);
        }

        return in_array($permission, self::$permCache[$key], true);
    }

    /**
     * Admin scope + tek izin zorunlu. Yoksa 403 ile durur.
     * @return array Decoded admin payload
     */
    public static function requireAdminPermission(string $permission): array
    {
        $admin = self::authorize(['admin']);

        if (self::adminHasPermission($admin, $permission)) {
            return $admin;
        }

        self::forbiddenResponse('Bu işlem için yetkiniz yok.', [
            'requiredPermissions' => [$permission],
            'permissionMode' => 'all',
        ], 'INSUFFICIENT_PERMISSION');
    }

    /**
     * Admin scope + verilen izinlerden EN AZ BİRİ. Yoksa 403 ile durur.
     * @return array Decoded admin payload
     */
    public static function requireAdminAnyPermission(array $permissions): array
    {
        $admin = self::authorize(['admin']);

        foreach ($permissions as $permission) {
            if (self::adminHasPermission($admin, $permission)) {
                return $admin;
            }
        }

        self::forbiddenResponse('Bu işlem için yetkiniz yok.', [
            'requiredPermissions' => array_values($permissions),
            'permissionMode' => 'any',
        ], 'INSUFFICIENT_PERMISSION');
    }

    /**
     * ŞİRKET-SCOPE izin kontrolü (RoleManager izinleri).
     * Token'ın context.permissions'ında verilen izin yoksa 403 ile durur.
     * Kullanım: AuthMiddleware::hasPermission(RoleManager::PERM_COMPANY_UPDATE)
     *
     * NOT: Admin tarafı için adminHasPermission/requireAdminPermission kullanılır;
     * bu metot şirket panelinin (jobs/events/companies/team/...) guard'ıdır.
     */
    public static function hasPermission(string $permission)
    {
        $user = self::authenticate();
        $permissions = $user['context']['permissions'] ?? [];

        if (!in_array($permission, $permissions)) {
            self::forbiddenResponse("Bu işlem için yetkiniz yok. (Gerekli izin: {$permission})");
        }

        return $user;
    }

    /**
     * ŞİRKET-TÜRÜ YETENEK GUARD'I (CompanyCapabilities — default-deny)
     * ------------------------------------------------------------------
     * Kullanıcı-rolü kontrolünün (hasPermission/RoleManager) ÜSTÜNE oturan ikinci
     * katman. Hesabın TÜRÜNE göre (company / club) bir işlemin yapılabilir olup
     * olmadığına karar verir. Örn: bir kulüp (type='club') OWNER bile olsa ilan
     * yayınlayamaz — çünkü 'job' yeteneği club tipinde tanımlı değildir.
     *
     * GÜVENLİK: Tür JWT'den DEĞİL, company_id ile DB'den CANLI çözülür (istek başına
     * memoize). Böylece tür eklenmeden önce üretilmiş veya manipüle edilmiş token'lar
     * bu kapıyı bypass edemez. Bilinmeyen/eksik tür => default-deny.
     *
     * Kullanım:
     *   $user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE); // rol
     *   AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_JOB); // tür
     *
     * @return array Decoded company payload
     */
    public static function requireCompanyCapability(string $capability): array
    {
        $user = self::authenticate();
        $companyId = $user['context']['company_id'] ?? null;
        $type = self::resolveCompanyType($companyId);

        if (!CompanyCapabilities::allows($type, $capability)) {
            self::forbiddenResponse(
                'Bu hesap türü bu işlemi gerçekleştiremez.',
                ['companyType' => $type, 'capability' => $capability],
                'ENTITY_TYPE_FORBIDDEN'
            );
        }

        return $user;
    }

    /** Request-ömürlü şirket türü memo'su: company_id → type. */
    private static array $companyTypeCache = [];

    /**
     * company_id için hesap türünü ('company' | 'club') DB'den canlı çözer (memoized).
     * company_id yoksa veya kayıt bulunamazsa, default-deny mantığını tetikleyecek
     * şekilde boş string döner (CompanyCapabilities::allows bunu false'a çevirir).
     */
    public static function resolveCompanyType(?string $companyId): string
    {
        if (!$companyId) {
            return '';
        }

        if (!array_key_exists($companyId, self::$companyTypeCache)) {
            $db = DbConnection::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT type FROM companies WHERE id = :id LIMIT 1");
            $stmt->bindValue(':id', $companyId);
            $stmt->execute();
            $type = $stmt->fetchColumn();
            self::$companyTypeCache[$companyId] = ($type !== false && $type !== null) ? (string) $type : '';
        }

        return self::$companyTypeCache[$companyId];
    }

    private static function unauthorizedResponse($message)
    {
        header('Content-Type: application/json');
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => $message]);
        exit;
    }

    private static function forbiddenResponse($message, ?array $details = null, ?string $errorCode = null)
    {
        header('Content-Type: application/json');
        http_response_code(403);
        $response = ['status' => 'error', 'message' => $message];

        if ($errorCode !== null) {
            $response['errorCode'] = $errorCode;
        }

        if ($details !== null) {
            $response['details'] = $details;
        }

        echo json_encode($response, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
