<?php
/**
 * ============================================================================
 * ADMIN ETKİNLİK ORTAK YARDIMCILARI
 * ============================================================================
 *
 * Amaç: Etkinlik liste, onay ve red endpoint'lerinin permission ve veri okuma
 * davranışını tek yerde toplar.
 */

function getAdminEventById(PDO $db, string $eventId): ?array
{
    $stmt = $db->prepare("
        SELECT id, company_id, title, status
        FROM events
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $eventId);
    $stmt->execute();

    $event = $stmt->fetch(PDO::FETCH_ASSOC);
    return $event ?: null;
}

function requireAdminEventId(array $input): string
{
    $eventId = trim((string) ($input['id'] ?? $input['eventId'] ?? $input['event_id'] ?? ''));

    if ($eventId === '') {
        Response::error('Etkinlik kimliği zorunludur.', 422);
    }

    return $eventId;
}

function bindAdminEventValues(PDOStatement $stmt, array $bindings): void
{
    foreach ($bindings as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
}

function adminEventOptionalSearch(string $search): string
{
    return trim((string) preg_replace('/\s+/', ' ', $search));
}

function normalizeAdminEventFilterValues($value): array
{
    $items = is_array($value) ? $value : explode(',', (string) $value);
    $normalized = [];

    foreach ($items as $item) {
        $item = adminEventOptionalSearch((string) $item);

        if ($item !== '') {
            $normalized[] = $item;
        }
    }

    return array_values(array_unique($normalized));
}

function addAdminEventInFilter(array &$where, array &$bindings, string $column, string $prefix, array $values): void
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

    // Türkçe not: Çoklu seçimler eşitlik karşılaştırmasında IN ile bağlanır; SQL sade kalır.
    $where[] = "{$column} IN (" . implode(', ', $placeholders) . ')';
}

function adminEventOptionalIntParam(array $params, string $key): ?int
{
    if (!isset($params[$key]) || trim((string) $params[$key]) === '') {
        return null;
    }

    return max(0, (int) $params[$key]);
}

function adminEventOptionalDateParam(array $params, string $key): ?string
{
    if (!isset($params[$key]) || trim((string) $params[$key]) === '') {
        return null;
    }

    $value = trim((string) $params[$key]);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
}

function adminEventNormalizeSearchValue(string $value): string
{
    $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    $value = strtr($value, [
        'ç' => 'c',
        'ğ' => 'g',
        'ı' => 'i',
        'ö' => 'o',
        'ş' => 's',
        'ü' => 'u',
        'â' => 'a',
        'î' => 'i',
        'û' => 'u',
    ]);

    return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $value));
}

function adminEventSectorStandards(): array
{
    return [
        'Teknoloji' => ['teknoloji', 'tech', 'yazilim', 'software', 'bilisim', 'bilgi teknolojileri', 'it'],
        'E-Ticaret' => ['e ticaret', 'eticaret', 'e commerce', 'ecommerce', 'pazaryeri', 'marketplace'],
        'Finans' => ['finans', 'fintech', 'fintek', 'bankacilik', 'finansal teknoloji'],
        'Otomotiv' => ['otomotiv', 'automotive', 'arac', 'tasit'],
        'Savunma Sanayi' => ['savunma', 'savunma sanayi', 'defense', 'defence'],
        'Havacılık' => ['havacilik', 'aviation', 'thy', 'ucak'],
        'FMCG' => ['fmcg', 'hizli tuketim', 'tuketim urunleri'],
        'Oyun' => ['oyun', 'game', 'gaming'],
        'Sağlık' => ['saglik', 'health', 'healthcare'],
        'Eğitim' => ['egitim', 'education'],
        'Medya' => ['medya', 'media'],
        'Enerji' => ['enerji', 'energy'],
        'Lojistik' => ['lojistik', 'logistics', 'kargo'],
        'Perakende' => ['perakende', 'retail'],
    ];
}

function adminEventStandardizeSectorLabel(string $sector): string
{
    if (trim($sector) === '' || trim($sector) === '-') {
        return '-';
    }

    $normalizedSector = adminEventNormalizeSearchValue($sector);

    foreach (adminEventSectorStandards() as $label => $aliases) {
        foreach ($aliases as $alias) {
            $normalizedAlias = adminEventNormalizeSearchValue($alias);

            if ($normalizedSector === $normalizedAlias || str_contains($normalizedSector, $normalizedAlias)) {
                return $label;
            }
        }
    }

    return $sector;
}

function adminEventSectorFilterTerms(string $sector): array
{
    if (trim($sector) === '') {
        return [];
    }

    $terms = [$sector];
    $normalizedSector = adminEventNormalizeSearchValue($sector);

    foreach (adminEventSectorStandards() as $label => $aliases) {
        if (adminEventNormalizeSearchValue($label) === $normalizedSector) {
            $terms[] = $label;
            array_push($terms, ...$aliases);
            break;
        }
    }

    return array_values(array_unique(array_filter(array_map(
        static fn($term) => trim((string) $term),
        $terms
    ), static fn($term) => $term !== '')));
}

function adminEventTableExists(PDO $db, string $table): bool
{
    static $cache = [];

    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }

    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :tableName
    ");
    $stmt->bindValue(':tableName', $table);
    $stmt->execute();

    $cache[$table] = ((int) $stmt->fetchColumn()) > 0;
    return $cache[$table];
}

function adminEventEnumColumnContainsValue(PDO $db, string $table, string $column, string $value): bool
{
    static $cache = [];
    $cacheKey = "{$table}.{$column}.{$value}";

    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    $stmt = $db->prepare("
        SELECT COLUMN_TYPE
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :tableName
          AND COLUMN_NAME = :columnName
        LIMIT 1
    ");
    $stmt->bindValue(':tableName', $table);
    $stmt->bindValue(':columnName', $column);
    $stmt->execute();

    $columnType = (string) $stmt->fetchColumn();
    $cache[$cacheKey] = str_contains($columnType, "'" . $value . "'");
    return $cache[$cacheKey];
}

function requireEventModerationFeedbackTable(PDO $db): void
{
    if (!adminEventTableExists($db, 'moderation_feedbacks')) {
        Response::error('Moderasyon feedback tablosu için migration uygulanmalıdır.', 409);
    }
}

function upsertEventModerationFeedback(
    PDO $db,
    string $entityId,
    string $companyId,
    string $reason,
    ?string $adminId = null
): void {
    $stmt = $db->prepare("
        INSERT INTO moderation_feedbacks (
            id,
            entity_type,
            entity_id,
            company_id,
            feedback_type,
            reason,
            created_by
        ) VALUES (
            UUID(),
            'EVENT',
            :entityId,
            :companyId,
            'REJECTION',
            :reason,
            :createdBy
        )
        ON DUPLICATE KEY UPDATE
            company_id = VALUES(company_id),
            reason = VALUES(reason),
            created_by = VALUES(created_by),
            updated_at = CURRENT_TIMESTAMP
    ");
    $stmt->bindValue(':entityId', $entityId);
    $stmt->bindValue(':companyId', $companyId);
    $stmt->bindValue(':reason', mb_substr($reason, 0, 500, 'UTF-8'));
    $stmt->bindValue(':createdBy', $adminId, $adminId === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->execute();
}

function deleteEventModerationFeedback(PDO $db, string $entityId): void
{
    if (!adminEventTableExists($db, 'moderation_feedbacks')) {
        return;
    }

    $stmt = $db->prepare("
        DELETE FROM moderation_feedbacks
        WHERE entity_type = 'EVENT'
          AND entity_id = :entityId
          AND feedback_type = 'REJECTION'
        LIMIT 1
    ");
    $stmt->bindValue(':entityId', $entityId);
    $stmt->execute();
}
