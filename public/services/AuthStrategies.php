<?php
/**
 * AUTH LOGIN STRATEGIES
 * 
 * Amaç: Farklı kullanıcı tipleri (admin, company, candidate) için giriş işlemlerini yönetir.
 * Strategy Pattern ve Factory Pattern kullanılır.
 */

// =============================================================================
// LOGIN STRATEJİLERİ (Strategy Pattern)
// Her kullanıcı tipi için ayrı login mantığı
// =============================================================================

/**
 * Temel Login Stratejisi Interface'i
 * Tüm login stratejileri bu kontratı uygular.
 */
interface LoginStrategyInterface
{
    /**
     * Kullanıcıyı email ile veritabanından getirir.
     * @return array|null Kullanıcı verisi veya null
     */
    public function fetchUser(PDO $db, string $email): ?array;

    /**
     * Kullanıcıyı ID ile veritabanından getirir.
     * @return array|null Kullanıcı verisi veya null
     */
    public function fetchUserById(PDO $db, string $id): ?array;

    /**
     * Kullanıcının rollerini döndürür (JSON decode edilmiş array).
     * @return array
     */
    public function extractRoles(array $user): array;

    /**
     * JWT payload'a eklenecek context bilgisini oluşturur.
     * Her tip için farklı (Şirket bilgileri, admin permissions vb.)
     * @return array
     */
    public function buildContext(array $user): array;

    /**
     * Response'a eklenecek ek veriyi oluşturur.
     * @return array
     */
    public function buildResponseExtras(array $user): array;
}

// -----------------------------------------------------------------------------
// ADMIN STRATEJİSİ
// -----------------------------------------------------------------------------
class AdminLoginStrategy implements LoginStrategyInterface
{
    /**
     * Geçerli tüm admin izinleri (domain.action) — izin KATALOĞU.
     * admin-permissions.ts ile senkronize tutulmalıdır (tests/admin-permissions-sync ile doğrulanır).
     * Rol oluşturma/güncellemede whitelist olarak da kullanılır.
     */
    public const ALL_PERMISSIONS = [
        'dashboard.read',
        'companies.read', 'companies.create', 'companies.update', 'companies.toggleStatus',
        'companyUsers.read', 'companyUsers.create', 'companyUsers.update', 'companyUsers.delete',
        'jobs.read', 'jobs.approve', 'jobs.delete',
        'students.read', 'students.update',
        'events.read', 'events.create', 'events.update', 'events.approve',
        'campaigns.read', 'campaigns.create', 'campaigns.update', 'campaigns.delete', 'campaigns.toggleStatus',
        'roles.read', 'roles.create', 'roles.update', 'roles.delete',
        'adminUsers.read', 'adminUsers.create', 'adminUsers.update', 'adminUsers.toggleStatus', 'adminUsers.delete',
        'notifications.smsSend', 'notifications.smsRead', 'notifications.mailSend',
        'audit.read',
    ];

    public function fetchUser(PDO $db, string $email): ?array
    {
        // status, last_login_at, avatar_url — 2026-05-05 migrasyonu ile eklendi
        $stmt = $db->prepare("
            SELECT id, email, password_hash, name, role, permissions,
                   otp_secret, otp_enabled, email_verified_at,
                   status, last_login_at, avatar_url, created_at
            FROM admins
            WHERE email = :email
            LIMIT 1
        ");
        $stmt->execute([':email' => $email]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function fetchUserById(PDO $db, string $id): ?array
    {
        // status, last_login_at, avatar_url — 2026-05-05 migrasyonu ile eklendi
        $stmt = $db->prepare("
            SELECT id, email, password_hash, name, role, permissions,
                   otp_secret, otp_enabled, email_verified_at,
                   status, last_login_at, avatar_url, created_at
            FROM admins
            WHERE id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function extractRoles(array $user): array
    {
        return json_decode($user['role'], true) ?? [];
    }

    /**
     * Admin'in efektif izin listesini döndürür. login.php ve me.php'nin
     * effectivePermissions alanı için tek kaynak.
     *
     * KAYNAK: İzinler artık admin'in ROLLERİNDEN türetilir (admin_roles →
     * admin_role_permissions). admins.permissions kolonu DEPRECATE'tir; okunmaz.
     *
     *   - SUPER_ADMIN  → kataloğun tamamı (bypass; rol izin satırı tutmaz).
     *   - diğer roller → AdminRoleRepository ile aktif rollerin izin birleşimi.
     */
    public function getEffectivePermissions(array $user): array
    {
        $roles = $this->extractRoles($user);

        if (in_array('SUPER_ADMIN', $roles, true)) {
            return self::ALL_PERMISSIONS;
        }

        if (empty($roles)) {
            return [];
        }

        return (new AdminRoleRepository())->effectivePermissionsForSlugs($roles);
    }

    public function buildContext(array $user): array
    {
        // Admin için context: Özel yetkiler (permissions)
        return [
            'permissions' => $this->getEffectivePermissions($user),
        ];
    }

    public function buildResponseExtras(array $user): array
    {
        return [
            'admin' => [
                'permissions' => json_decode($user['permissions'] ?? '[]', true)
            ]
        ];
    }
}

// -----------------------------------------------------------------------------
// COMPANY (ŞİRKET ÇALIŞANI) STRATEJİSİ
// -----------------------------------------------------------------------------
class CompanyLoginStrategy implements LoginStrategyInterface
{
    public function fetchUser(PDO $db, string $email): ?array
    {
        // Yorum: JOIN ile şirket bilgilerini de çekiyoruz (N+1 sorguyu önlemek için)
        $stmt = $db->prepare("
            SELECT 
                cu.id, cu.email, cu.password_hash, cu.name, cu.title, cu.role, 
                cu.avatar_url, cu.company_id, cu.otp_secret, cu.otp_enabled, cu.email_verified_at,
                c.slug AS company_slug,
                c.name AS company_name,
                c.logo_url AS company_logo,
                c.is_verified AS company_verified,
                c.type AS company_type,
                ru.name AS company_university
            FROM company_users cu
            JOIN companies c ON cu.company_id = c.id
            LEFT JOIN club_profiles cp ON cp.company_id = c.id
            LEFT JOIN ref_universities ru ON ru.id = cp.university_id
            WHERE cu.email = :email
            LIMIT 1
        ");
        $stmt->execute([':email' => $email]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function fetchUserById(PDO $db, string $id): ?array
    {
        $stmt = $db->prepare("
            SELECT 
                cu.id, cu.email, cu.password_hash, cu.name, cu.title, cu.role, 
                cu.avatar_url, cu.company_id, cu.otp_secret, cu.otp_enabled, cu.email_verified_at,
                c.slug AS company_slug,
                c.name AS company_name,
                c.logo_url AS company_logo,
                c.is_verified AS company_verified,
                c.type AS company_type,
                ru.name AS company_university
            FROM company_users cu
            JOIN companies c ON cu.company_id = c.id
            LEFT JOIN club_profiles cp ON cp.company_id = c.id
            LEFT JOIN ref_universities ru ON ru.id = cp.university_id
            WHERE cu.id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function extractRoles(array $user): array
    {
        return json_decode($user['role'], true) ?? [];
    }

    public function buildContext(array $user): array
    {
        // Rolleri al
        $roles = $this->extractRoles($user);

        // İzinleri hesapla
        // Autoloader handles RoleManager if it is in services/
        $permissions = RoleManager::getPermissions($roles);

        // Company için context: Şirket bilgileri ve İzinler
        // NOT: company_type yalnızca GÖRÜNÜRLÜK içindir (frontend menü/aksiyon gizleme).
        // Yetki ENFORCEMENT'ı bu değere GÜVENMEZ — AuthMiddleware::requireCompanyCapability
        // türü her zaman DB'den canlı çözer (bayat/manipüle token bypass edemez).
        return [
            'company_id' => $user['company_id'],
            'company_slug' => $user['company_slug'],
            'company_name' => $user['company_name'],
            'company_logo' => $user['company_logo'],
            'company_type' => $user['company_type'] ?? 'company',
            'permissions' => $permissions // Yeni eklenen permissions
        ];
    }

    public function buildResponseExtras(array $user): array
    {
        return [
            'company' => [
                'id' => $user['company_id'],
                'slug' => $user['company_slug'],
                'name' => $user['company_name'],
                'logo_url' => $user['company_logo'],
                'is_verified' => (bool) $user['company_verified'],
                'type' => $user['company_type'] ?? 'company',
                'university' => $user['company_university'] ?? null
            ],
            'user_details' => [
                'title' => $user['title'] ?? null,
                'avatar_url' => $user['avatar_url'] ?? null
            ]
        ];
    }
}

// -----------------------------------------------------------------------------
// CANDIDATE (ADAY/ÖĞRENCİ) STRATEJİSİ
// -----------------------------------------------------------------------------
class CandidateLoginStrategy implements LoginStrategyInterface
{
    public function fetchUser(PDO $db, string $email): ?array
    {
        $stmt = $db->prepare("
            SELECT 
                id, email, password_hash, first_name, last_name, phone, gender,
                avatar_url, resume_url, socials, university, department, grade, graduation_year,
                otp_secret, otp_enabled, email_verified_at
            FROM candidates 
            WHERE email = :email 
            LIMIT 1
        ");
        $stmt->execute([':email' => $email]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function fetchUserById(PDO $db, string $id): ?array
    {
        $stmt = $db->prepare("
            SELECT 
                id, email, password_hash, first_name, last_name, phone, gender,
                avatar_url, resume_url, socials, university, department, grade, graduation_year,
                otp_secret, otp_enabled, email_verified_at
            FROM candidates 
            WHERE id = :id 
            LIMIT 1
        ");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function extractRoles(array $user): array
    {
        // Adayların rolü sabittir
        return ['CANDIDATE'];
    }

    public function buildContext(array $user): array
    {
        // Candidate için context: Eğitim bilgileri
        return [
            'university' => $user['university'] ?? null,
            'department' => $user['department'] ?? null,
            'grade' => $user['grade'] ?? null
        ];
    }

    public function buildResponseExtras(array $user): array
    {
        return [
            'profile' => [
                'phone' => $user['phone'] ?? null,
                'gender' => $user['gender'] ?? null,
                'avatar_url' => $user['avatar_url'] ?? null,
                'resume_url' => $user['resume_url'] ?? null,
                'university' => $user['university'] ?? null,
                'department' => $user['department'] ?? null,
                'grade' => $user['grade'] ?? null,
                'graduation_year' => $user['graduation_year'] ?? null,
                'socials' => isset($user['socials']) ? json_decode($user['socials'], true) : null
            ]
        ];
    }
}

// =============================================================================
// STRATEGY FACTORY
// Tip'e göre doğru stratejiyi seçer (Factory Pattern)
// =============================================================================
class LoginStrategyFactory
{
    private const STRATEGIES = [
        'admin' => AdminLoginStrategy::class,
        'company' => CompanyLoginStrategy::class,
        'candidate' => CandidateLoginStrategy::class
    ];

    public static function create(string $type): LoginStrategyInterface
    {
        if (!isset(self::STRATEGIES[$type])) {
            throw new InvalidArgumentException("Geçersiz giriş türü: {$type}");
        }

        $strategyClass = self::STRATEGIES[$type];
        return new $strategyClass();
    }

    public static function getSupportedTypes(): array
    {
        return array_keys(self::STRATEGIES);
    }

    /**
     * ID ile kullanıcıyı getirir (Refresh Token flow için)
     */
    public static function fetchUserById(PDO $db, string $type, string $id): ?array
    {
        $strategy = self::create($type);
        return $strategy->fetchUserById($db, $id);
    }
}
