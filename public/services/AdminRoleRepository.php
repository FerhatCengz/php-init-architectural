<?php
/**
 * AdminRoleRepository
 *
 * Amaç: Platform admin rollerinin (admin_roles / admin_role_permissions) veri erişimini
 *        tek bir yerde toplar. İki sorumluluk alanı:
 *
 *   1. YETKİ ÇÖZÜMÜ  → effectivePermissionsForSlugs(): admin'in rol slug'larından
 *                       efektif izin listesini türetir (AuthStrategies tarafından kullanılır).
 *   2. ROL CRUD       → Roller ekranının backend'i (api/admin/roles/*).
 *
 * MİMARİ KARAR:
 *   - İzin KATALOĞU kodda yaşar (admin-permissions.ts + AdminLoginStrategy::ALL_PERMISSIONS).
 *     Bu repo yalnızca rol→izin EŞLEMESİNİ (kullanıcı verisi) yönetir.
 *   - admin ↔ rol bağı admins.role JSON dizisinde slug olarak tutulur; ayrı junction yoktur.
 *   - DB bağlantısı singleton'dan alınır → çağıranların PDO geçirmesi gerekmez (imza sadeliği).
 *
 * @solid
 *   SRP : Yalnızca admin rol verisi. İzin tanımı, JWT veya UI içermez.
 *   DIP : DbConnection soyutlamasına bağımlı.
 */

class AdminRoleRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? DbConnection::getInstance()->getConnection();
    }

    // =========================================================================
    // YETKİ ÇÖZÜMÜ
    // =========================================================================

    /**
     * Verilen rol slug'ları için birleştirilmiş (unique) izin listesini döndürür.
     * Yalnızca status='active' roller dikkate alınır — pasif rol yetki sağlamaz.
     * SUPER_ADMIN burada ELE ALINMAZ; onun bypass'ı çağıran katmandadır.
     *
     * @param string[] $slugs Admin'in rol slug'ları (örn: ['ilan-moderatoru'])
     * @return string[] domain.action izinleri
     */
    public function effectivePermissionsForSlugs(array $slugs): array
    {
        $slugs = array_values(array_filter($slugs, 'is_string'));
        if (empty($slugs)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($slugs), '?'));
        $stmt = $this->db->prepare("
            SELECT DISTINCT p.permission_key
            FROM admin_role_permissions p
            JOIN admin_roles r ON r.id = p.role_id
            WHERE r.status = 'active'
              AND r.slug IN ($placeholders)
        ");
        $stmt->execute($slugs);

        return $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }

    // =========================================================================
    // ROL CRUD
    // =========================================================================

    /**
     * Tüm rolleri izin sayısı ve atanmış admin sayısıyla birlikte listeler.
     * assignedUserCount: slug'ı admins.role JSON dizisinde içeren admin sayısı.
     *
     * @return array<int, array> Roller (UI şekline yakın)
     */
    public function list(): array
    {
        $rows = $this->db->query("
            SELECT
                r.id,
                r.slug,
                r.name,
                r.description,
                r.is_system,
                r.status,
                r.created_at,
                r.updated_at,
                (
                    SELECT COUNT(*) FROM admins a
                    WHERE JSON_CONTAINS(a.role, JSON_QUOTE(r.slug))
                ) AS assigned_user_count
            FROM admin_roles r
            ORDER BY r.is_system DESC, r.name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $permsByRole = $this->permissionsGroupedByRoleId();

        return array_map(function (array $row) use ($permsByRole): array {
            return $this->shape($row, $permsByRole[$row['id']] ?? []);
        }, $rows);
    }

    /**
     * Tek rolü izinleriyle birlikte getirir.
     * @return array|null UI şekli veya null
     */
    public function findById(string $id): ?array
    {
        $stmt = $this->db->prepare("
            SELECT
                r.id, r.slug, r.name, r.description, r.is_system, r.status,
                r.created_at, r.updated_at,
                (
                    SELECT COUNT(*) FROM admins a
                    WHERE JSON_CONTAINS(a.role, JSON_QUOTE(r.slug))
                ) AS assigned_user_count
            FROM admin_roles r
            WHERE r.id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        return $this->shape($row, $this->permissionsForRole($id));
    }

    /**
     * Yeni rol oluşturur. permission_key'lerin geçerliliği ÇAĞIRAN tarafından
     * (ALL_PERMISSIONS whitelist) doğrulanmış olmalıdır.
     *
     * @param string[] $permissions
     * @return array Oluşturulan rolün UI şekli
     */
    public function create(string $name, string $description, string $status, array $permissions): array
    {
        $id   = GuidHelper::generate();
        $slug = SlugHelper::generateUnique($this->db, 'admin_roles', $name);

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("
                INSERT INTO admin_roles (id, slug, name, description, is_system, status)
                VALUES (:id, :slug, :name, :description, 0, :status)
            ");
            $stmt->execute([
                ':id'          => $id,
                ':slug'        => $slug,
                ':name'        => $name,
                ':description' => $description !== '' ? $description : null,
                ':status'      => $status,
            ]);

            $this->replacePermissions($id, $permissions);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $this->findById($id);
    }

    /**
     * Mevcut rolü günceller (ad, açıklama, durum ve izinler). Slug DEĞİŞMEZ —
     * admins.role referanslarının kırılmaması için kalıcıdır.
     *
     * @param string[] $permissions
     * @return array Güncellenmiş rolün UI şekli
     */
    public function update(string $id, string $name, string $description, string $status, array $permissions): array
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("
                UPDATE admin_roles
                SET name = :name, description = :description, status = :status
                WHERE id = :id
            ");
            $stmt->execute([
                ':id'          => $id,
                ':name'        => $name,
                ':description' => $description !== '' ? $description : null,
                ':status'      => $status,
            ]);

            $this->replacePermissions($id, $permissions);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $this->findById($id);
    }

    /**
     * Rolü siler. İzin satırları ON DELETE CASCADE ile temizlenir.
     */
    public function delete(string $id): void
    {
        $stmt = $this->db->prepare("DELETE FROM admin_roles WHERE id = :id");
        $stmt->execute([':id' => $id]);
    }

    // =========================================================================
    // YARDIMCI
    // =========================================================================

    /** Rolün izin anahtarlarını döndürür. @return string[] */
    public function permissionsForRole(string $roleId): array
    {
        $stmt = $this->db->prepare("
            SELECT permission_key FROM admin_role_permissions WHERE role_id = :id
        ");
        $stmt->execute([':id' => $roleId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }

    /** Tüm rollerin izinlerini role_id'ye göre gruplar (N+1 önler). */
    private function permissionsGroupedByRoleId(): array
    {
        $rows = $this->db->query("
            SELECT role_id, permission_key FROM admin_role_permissions
        ")->fetchAll(PDO::FETCH_ASSOC);

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['role_id']][] = $row['permission_key'];
        }
        return $grouped;
    }

    /** Rolün izinlerini tamamen yeniden yazar (sil + ekle). */
    private function replacePermissions(string $roleId, array $permissions): void
    {
        $del = $this->db->prepare("DELETE FROM admin_role_permissions WHERE role_id = :id");
        $del->execute([':id' => $roleId]);

        if (empty($permissions)) {
            return;
        }

        $ins = $this->db->prepare("
            INSERT INTO admin_role_permissions (role_id, permission_key) VALUES (:role_id, :permission_key)
        ");
        foreach (array_unique($permissions) as $perm) {
            $ins->execute([':role_id' => $roleId, ':permission_key' => $perm]);
        }
    }

    /** DB satırını UI/JSON şekline dönüştürür (AdminRole tipiyle hizalı). */
    private function shape(array $row, array $permissions): array
    {
        return [
            'id'                => $row['id'],
            'slug'              => $row['slug'],
            'name'              => $row['name'],
            'description'       => $row['description'] ?? '',
            'permissions'       => $permissions,
            'assignedUserCount' => (int) ($row['assigned_user_count'] ?? 0),
            'status'            => $row['status'],
            'isSystem'          => (bool) $row['is_system'],
            'createdAt'         => $row['created_at'],
            'updatedAt'         => $row['updated_at'],
        ];
    }
}
