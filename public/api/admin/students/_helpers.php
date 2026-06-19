<?php
/**
 * ============================================================================
 * ADMIN ÖĞRENCİ / ADAY ORTAK YARDIMCILARI
 * ============================================================================
 *
 * Amaç: Öğrenci liste endpoint'inin permission, arama ve formatlama
 * davranışlarını tek yerde toplar.
 */

function normalizeAdminStudentSearch(string $search): string
{
    return trim((string) preg_replace('/\s+/', ' ', $search));
}

function normalizeAdminStudentFilterValues($value): array
{
    $items = is_array($value) ? $value : explode(',', (string) $value);
    $normalized = [];

    foreach ($items as $item) {
        $item = normalizeAdminStudentSearch((string) $item);

        if ($item !== '') {
            $normalized[] = $item;
        }
    }

    return array_values(array_unique($normalized));
}

function addAdminStudentInFilter(array &$where, array &$bindings, string $column, string $prefix, array $values): void
{
    if (empty($values)) {
        return;
    }

    $placeholders = [];

    foreach ($values as $index => $value) {
        $placeholder = ':' . $prefix . $index;
        $placeholders[] = $placeholder;
        $bindings[$placeholder] = $value;
    }

    // Türkçe not: Çoklu seçimler OR zinciri yerine IN ile bağlanır; query planner için daha sade kalır.
    $where[] = "{$column} IN (" . implode(', ', $placeholders) . ')';
}

function bindAdminStudentValues(PDOStatement $stmt, array $bindings): void
{
    foreach ($bindings as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
}

function extractAdminResumeExtension(?string $resumeUrl): ?string
{
    $value = trim((string) $resumeUrl);

    if ($value === '') {
        return null;
    }

    $path = parse_url($value, PHP_URL_PATH);
    $extension = pathinfo((string) $path, PATHINFO_EXTENSION);

    return $extension !== '' ? strtoupper($extension) : null;
}
