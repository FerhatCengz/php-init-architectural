<?php
/**
 * ============================================================================
 * ADMIN KULLANICI ORTAK YARDIMCILARI
 * ============================================================================
 *
 * Adminler ekranının (api/admin/admin-users/*) yetki kontrolü, rol slug çözümü,
 * doğrulama ve UI şekli burada toplanır.
 *
 * MİMARİ NOT:
 *   FE rol ID'leri (admin_roles.id) gönderir; admins.role JSON'unda SLUG saklanır.
 *   Bu katman ID↔slug dönüşümünü yapar.
 */

require_once __DIR__ . '/../../../services/AuthStrategies.php';
require_once __DIR__ . '/../../../services/AdminRoleRepository.php';

/** slug => ['id'=>, 'name'=>] eşlemesi (rol çözümü ve UI şekli için). */
function adminUsersRoleMap(PDO $db): array
{
    $rows = $db->query("SELECT id, slug, name FROM admin_roles")->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    foreach ($rows as $r) {
        $map[$r['slug']] = ['id' => $r['id'], 'name' => $r['name']];
    }
    return $map;
}

/**
 * FE'den gelen rol ID'lerini doğrular ve admins.role için slug listesine çevirir.
 * En az bir rol zorunlu; geçersiz ID → 422.
 *
 * @return string[] slug listesi
 */
function adminUsersResolveSlugs(PDO $db, $roleIds): array
{
    if (!is_array($roleIds) || empty($roleIds)) {
        Response::error('En az bir rol seçilmelidir.', 422);
    }
    $roleIds = array_values(array_unique(array_filter(array_map(
        static fn($v) => is_string($v) ? trim($v) : '',
        $roleIds
    ), static fn($v) => $v !== '')));

    if (empty($roleIds)) {
        Response::error('En az bir rol seçilmelidir.', 422);
    }

    $placeholders = implode(',', array_fill(0, count($roleIds), '?'));
    $stmt = $db->prepare("SELECT id, slug FROM admin_roles WHERE id IN ($placeholders)");
    $stmt->execute($roleIds);
    $found = $stmt->fetchAll(PDO::FETCH_KEY_PAIR); // id => slug

    $missing = array_diff($roleIds, array_keys($found));
    if (!empty($missing)) {
        Response::error('Geçersiz rol seçimi.', 422);
    }

    $slugs = array_values($found);
    if (in_array('SUPER_ADMIN', $slugs, true) && count($slugs) > 1) {
        Response::error('Süper Admin rolü başka rollerle birlikte atanamaz.', 422);
    }

    return $slugs;
}

function adminUsersValidateBase(array $input): array
{
    $fullName = trim((string) ($input['fullName'] ?? $input['name'] ?? ''));
    if (mb_strlen($fullName, 'UTF-8') < 2) {
        Response::error('Ad soyad zorunludur.', 422);
    }

    $email = trim((string) ($input['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        Response::error('Geçerli bir e-posta adresi giriniz.', 422);
    }

    return ['fullName' => $fullName, 'email' => mb_strtolower($email, 'UTF-8')];
}

function adminUsersEmailExists(PDO $db, string $email, ?string $excludeId = null): bool
{
    $sql = "SELECT COUNT(*) FROM admins WHERE email = :email";
    $params = [':email' => $email];
    if ($excludeId !== null) {
        $sql .= " AND id != :id";
        $params[':id'] = $excludeId;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return ((int) $stmt->fetchColumn()) > 0;
}

function adminUsersRequireId(array $input = []): string
{
    $id = trim((string) ($_GET['id'] ?? $input['id'] ?? ''));
    if ($id === '') {
        Response::error('Admin kullanıcı kimliği zorunludur.', 422);
    }
    return $id;
}

/** admins satırını AdminUser tipiyle hizalı UI şekline dönüştürür. */
function adminUsersShape(array $row, array $roleMap, AdminRoleRepository $repo): array
{
    $slugs = json_decode($row['role'] ?? '[]', true) ?: [];

    $roles = [];
    foreach ($slugs as $slug) {
        if (isset($roleMap[$slug])) {
            $roles[] = ['id' => $roleMap[$slug]['id'], 'name' => $roleMap[$slug]['name']];
        }
    }

    // Efektif izinler — me.php ile aynı mantık (SUPER_ADMIN tüm kataloğu alır).
    if (in_array('SUPER_ADMIN', $slugs, true)) {
        $effective = AdminLoginStrategy::ALL_PERMISSIONS;
    } else {
        $effective = $repo->effectivePermissionsForSlugs($slugs);
    }

    return [
        'id'                   => $row['id'],
        'fullName'             => $row['name'],
        'email'                => $row['email'],
        'avatarUrl'            => $row['avatar_url'] ?? null,
        'roles'                => $roles,
        'effectivePermissions' => $effective,
        'status'               => $row['status'] ?? 'active',
        'lastLoginAt'          => $row['last_login_at'] ?? $row['created_at'],
        'createdAt'            => $row['created_at'],
    ];
}
