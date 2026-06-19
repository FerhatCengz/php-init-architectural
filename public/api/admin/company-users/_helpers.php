<?php

require_once __DIR__ . '/../companies/_helpers.php';

if (!defined('YOUTHLEARN_ADMIN_COMPANY_USER_HELPERS')) {
    define('YOUTHLEARN_ADMIN_COMPANY_USER_HELPERS', true);

    function adminCompanyUserRoles(): array
    {
        return [
            [
                'id' => 'OWNER',
                'label' => 'Kurucu',
                'description' => 'Şirket profilini, ekip üyelerini, ilanları ve etkinlikleri yönetebilir.',
                'permissions' => RoleManager::getPermissions(['OWNER']),
                'exclusive' => true,
            ],
            [
                'id' => 'ADMIN',
                'label' => 'Yönetici',
                'description' => 'Ekip üyelerini, ilanları ve etkinlikleri yönetebilir.',
                'permissions' => RoleManager::getPermissions(['ADMIN']),
                'exclusive' => true,
            ],
            [
                'id' => 'JOB_MANAGER',
                'label' => 'İşe Alım Yöneticisi',
                'description' => 'İş ilanlarını ve aday başvurularını yönetebilir.',
                'permissions' => RoleManager::getPermissions(['JOB_MANAGER']),
                'exclusive' => false,
            ],
            [
                'id' => 'EVENT_MANAGER',
                'label' => 'Etkinlik Yöneticisi',
                'description' => 'Etkinlikleri ve katılımcı listelerini yönetebilir.',
                'permissions' => RoleManager::getPermissions(['EVENT_MANAGER']),
                'exclusive' => false,
            ],
        ];
    }

    function adminCompanyUserAllowedRoleIds(): array
    {
        return array_map(static fn(array $role): string => $role['id'], adminCompanyUserRoles());
    }

    function adminCompanyUserValidateRoles($roles): array
    {
        if (!is_array($roles)) {
            Response::error('Rol alanı liste formatında olmalıdır.', 422);
        }

        $roles = array_values(array_unique(array_filter(array_map(
            static fn($role): string => trim((string) $role),
            $roles
        ))));

        if (empty($roles)) {
            Response::error('En az bir rol seçilmelidir.', 422);
        }

        $invalidRoles = array_diff($roles, adminCompanyUserAllowedRoleIds());
        if (!empty($invalidRoles)) {
            Response::error('Geçersiz rol tespit edildi: ' . implode(', ', $invalidRoles), 422);
        }

        if (in_array('OWNER', $roles, true) && count($roles) > 1) {
            Response::error('Kurucu rolü tek başına atanmalıdır.', 422);
        }

        if (in_array('ADMIN', $roles, true) && count($roles) > 1) {
            Response::error('Yönetici rolü tek başına atanmalıdır.', 422);
        }

        return $roles;
    }

    function adminCompanyUserResolveCompany(PDO $db, string $identifier): array
    {
        $stmt = $db->prepare('SELECT id, name, slug, logo_url AS logoUrl FROM companies WHERE id = :id OR slug = :slug LIMIT 1');
        $stmt->bindValue(':id', $identifier);
        $stmt->bindValue(':slug', $identifier);
        $stmt->execute();
        $company = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$company) {
            Response::error('Şirket bulunamadı.', 404);
        }

        return $company;
    }

    function adminCompanyUserFetch(PDO $db, string $companyId, string $userId): ?array
    {
        $stmt = $db->prepare("
            SELECT
                id,
                company_id AS companyId,
                name,
                email,
                title,
                role,
                avatar_url AS avatarUrl,
                email_verified_at AS emailVerifiedAt,
                created_at AS createdAt,
                updated_at AS updatedAt
            FROM company_users
            WHERE id = :id AND company_id = :companyId
            LIMIT 1
        ");
        $stmt->bindValue(':id', $userId);
        $stmt->bindValue(':companyId', $companyId);
        $stmt->execute();
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            return null;
        }

        $user['roles'] = json_decode((string) ($user['role'] ?? '[]'), true) ?: [];
        unset($user['role']);

        return $user;
    }

    function adminCompanyUserOwnerCount(PDO $db, string $companyId): int
    {
        $stmt = $db->prepare("SELECT COUNT(*) FROM company_users WHERE company_id = :companyId AND JSON_CONTAINS(role, '\"OWNER\"')");
        $stmt->bindValue(':companyId', $companyId);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    function adminCompanyUserEnsureOwnerIntegrity(PDO $db, string $companyId, array $currentRoles, ?array $nextRoles = null): void
    {
        if (!in_array('OWNER', $currentRoles, true)) {
            return;
        }

        $keepsOwner = $nextRoles !== null && in_array('OWNER', $nextRoles, true);
        if ($keepsOwner) {
            return;
        }

        if (adminCompanyUserOwnerCount($db, $companyId) <= 1) {
            Response::error('Şirkette en az bir Kurucu rolü kalmalıdır.', 422);
        }
    }

    function adminCompanyUserEmailExists(PDO $db, string $email, ?string $excludeId = null): bool
    {
        $sql = 'SELECT id FROM company_users WHERE email = :email';
        if ($excludeId !== null) {
            $sql .= ' AND id != :excludeId';
        }
        $sql .= ' LIMIT 1';

        $stmt = $db->prepare($sql);
        $stmt->bindValue(':email', $email);
        if ($excludeId !== null) {
            $stmt->bindValue(':excludeId', $excludeId);
        }
        $stmt->execute();

        return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
    }
}
