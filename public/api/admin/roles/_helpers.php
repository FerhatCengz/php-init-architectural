<?php
/**
 * ============================================================================
 * ADMIN ROL ORTAK YARDIMCILARI
 * ============================================================================
 *
 * Roller ekranının (api/admin/roles/*) yetki kontrolü, payload doğrulaması ve
 * sistem-rolü koruması burada toplanır.
 */

require_once __DIR__ . '/../../../services/AuthStrategies.php';
require_once __DIR__ . '/../../../services/AdminRoleRepository.php';

/**
 * Rol payload'ını doğrular ve normalize eder.
 * - name: zorunlu, ≤100 karakter
 * - description: opsiyonel, ≤255 karakter
 * - status: 'active' | 'inactive' (varsayılan active)
 * - permissions: ALL_PERMISSIONS whitelist'ine karşı doğrulanır; bilinmeyen anahtar → 422
 *
 * @return array{name:string, description:string, status:string, permissions:string[]}
 */
function adminRolesValidatePayload(array $input): array
{
    $name = trim((string) ($input['name'] ?? ''));
    if ($name === '') {
        Response::error('Rol adı zorunludur.', 422);
    }
    if (mb_strlen($name, 'UTF-8') > 100) {
        Response::error('Rol adı en fazla 100 karakter olabilir.', 422);
    }

    $description = trim((string) ($input['description'] ?? ''));
    if (mb_strlen($description, 'UTF-8') > 255) {
        Response::error('Açıklama en fazla 255 karakter olabilir.', 422);
    }

    // isActive (FE) veya status — ikisini de kabul et
    if (array_key_exists('status', $input)) {
        $status = $input['status'] === 'inactive' ? 'inactive' : 'active';
    } else {
        $status = ($input['isActive'] ?? true) ? 'active' : 'inactive';
    }

    $permissions = $input['permissions'] ?? [];
    if (!is_array($permissions)) {
        Response::error('permissions bir dizi olmalıdır.', 422);
    }
    $permissions = array_values(array_unique(array_filter(array_map(
        static fn($p) => is_string($p) ? trim($p) : '',
        $permissions
    ), static fn($p) => $p !== '')));

    $invalid = array_diff($permissions, AdminLoginStrategy::ALL_PERMISSIONS);
    if (!empty($invalid)) {
        Response::error('Geçersiz izin anahtarı: ' . implode(', ', $invalid), 422);
    }

    return [
        'name'        => $name,
        'description' => $description,
        'status'      => $status,
        'permissions' => $permissions,
    ];
}

/**
 * Query string veya body'den rol id'sini zorunlu olarak okur.
 */
function adminRolesRequireId(array $input = []): string
{
    $id = trim((string) ($_GET['id'] ?? $input['id'] ?? ''));
    if ($id === '') {
        Response::error('Rol kimliği zorunludur.', 422);
    }
    return $id;
}
