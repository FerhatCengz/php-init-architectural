<?php
/**
 * ============================================================================
 * ADMIN İŞ İLANI ORTAK YARDIMCILARI
 * ============================================================================
 *
 * Amaç: Liste, onay ve red endpoint'lerinin permission ve veri okuma
 * davranışını tek yerde toplar.
 */

function getAdminJobById(PDO $db, string $jobId): ?array
{
    $stmt = $db->prepare("
        SELECT id, company_id, title, status, publish_date
        FROM jobs
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->bindValue(':id', $jobId);
    $stmt->execute();

    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    return $job ?: null;
}

function adminNormalizeSearchValue(string $value): string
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

function adminSectorStandards(): array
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

function adminStandardizeSectorLabel(string $sector): string
{
    if (trim($sector) === '' || trim($sector) === '-') {
        return '-';
    }

    $normalizedSector = adminNormalizeSearchValue($sector);

    foreach (adminSectorStandards() as $label => $aliases) {
        foreach ($aliases as $alias) {
            $normalizedAlias = adminNormalizeSearchValue($alias);

            if ($normalizedSector === $normalizedAlias || str_contains($normalizedSector, $normalizedAlias)) {
                return $label;
            }
        }
    }

    return $sector;
}

function adminSectorFilterTerms(string $sector): array
{
    if (trim($sector) === '') {
        return [];
    }

    $terms = [$sector];
    $normalizedSector = adminNormalizeSearchValue($sector);

    foreach (adminSectorStandards() as $label => $aliases) {
        if (adminNormalizeSearchValue($label) === $normalizedSector) {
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

function adminTableExists(PDO $db, string $table): bool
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

function requireModerationFeedbackTable(PDO $db): void
{
    if (!adminTableExists($db, 'moderation_feedbacks')) {
        Response::error('Moderasyon feedback tablosu için migration uygulanmalıdır.', 409);
    }
}

function upsertModerationFeedback(
    PDO $db,
    string $entityType,
    string $entityId,
    string $companyId,
    string $reason,
    ?string $adminId = null
): void {
    // Red feedback'i entity başına tekil tutulur; tekrar red olursa aynı kayıt güncellenir.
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
            :entityType,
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
    $stmt->bindValue(':entityType', $entityType);
    $stmt->bindValue(':entityId', $entityId);
    $stmt->bindValue(':companyId', $companyId);
    $stmt->bindValue(':reason', mb_substr($reason, 0, 500, 'UTF-8'));
    $stmt->bindValue(':createdBy', $adminId, $adminId === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
    $stmt->execute();
}

function deleteModerationFeedback(
    PDO $db,
    string $entityType,
    string $entityId,
    string $feedbackType = 'REJECTION'
): void {
    if (!adminTableExists($db, 'moderation_feedbacks')) {
        return;
    }

    // Entity red durumundan çıktığında eski feedback görünürlükten ve tablodan kaldırılır.
    $stmt = $db->prepare("
        DELETE FROM moderation_feedbacks
        WHERE entity_type = :entityType
          AND entity_id = :entityId
          AND feedback_type = :feedbackType
        LIMIT 1
    ");
    $stmt->bindValue(':entityType', $entityType);
    $stmt->bindValue(':entityId', $entityId);
    $stmt->bindValue(':feedbackType', $feedbackType);
    $stmt->execute();
}

function adminEnumColumnContainsValue(PDO $db, string $table, string $column, string $value): bool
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

function requireAdminJobId(array $input): string
{
    $jobId = trim((string) ($input['id'] ?? $input['jobId'] ?? $input['job_id'] ?? ''));

    if ($jobId === '') {
        Response::error('İlan kimliği zorunludur.', 422);
    }

    return $jobId;
}

function adminTableHasColumn(PDO $db, string $table, string $column): bool
{
    static $cache = [];
    $cacheKey = "{$table}.{$column}";

    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :tableName
          AND COLUMN_NAME = :columnName
    ");
    $stmt->bindValue(':tableName', $table);
    $stmt->bindValue(':columnName', $column);
    $stmt->execute();

    $cache[$cacheKey] = ((int) $stmt->fetchColumn()) > 0;
    return $cache[$cacheKey];
}

function adminTableHasFulltextIndex(PDO $db, string $table, string $indexName): bool
{
    static $cache = [];
    $cacheKey = "{$table}.{$indexName}";

    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :tableName
          AND INDEX_NAME = :indexName
          AND INDEX_TYPE = 'FULLTEXT'
    ");
    $stmt->bindValue(':tableName', $table);
    $stmt->bindValue(':indexName', $indexName);
    $stmt->execute();

    $cache[$cacheKey] = ((int) $stmt->fetchColumn()) > 0;
    return $cache[$cacheKey];
}
