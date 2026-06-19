<?php
$__campaignListStartedAt = microtime(true);
/**
 * [API: KAMPANYA LİSTELEME]
 * GET /api/admin/campaigns/list
 *
 * Kampanyaları sayfalama, arama ve sıralama ile listeler.
 * Frontend CampaignList bileşeni bu endpoint'i tüketir.
 *
 * Mimar Notu:
 *   N+1 sorgu riski yok: liste verisi tek SQL çağrısı ile çekilir.
 *
 * Response (200):
 * {
 *   "status": "success",
 *   "data": {
 *     "items": [
 *       {
 *         "id": 123,
 *         "name": "Burs Duyurusu",
 *         "channel": "email",
 *         "status": "done",
 *         "subject": "2026 Burs Başvuruları",
 *         "total_recipients": 5000,
 *         "total_sent": 4985,
 *         "total_failed": 15,
 *         "scheduled_at": null,
 *         "started_at": "2026-05-13T14:00:00",
 *         "finished_at": "2026-05-13T14:25:00",
 *         "created_at": "2026-05-13T13:50:00",
 *         "updated_at": "2026-05-13T14:25:00"
 *       }
 *     ],
 *     "pagination": {
 *       "currentPage": 1,
 *       "totalPages": 4,
 *       "totalItems": 100,
 *       "perPage": 25,
 *       "limit": 25,
 *       "offset": 0,
 *       "hasMore": true
 *     }
 *   }
 * }
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

$__campaignListAfterBootstrapAt = microtime(true);

// ─── Yetki Kontrolü ──────────────────────────────────────────────────────────
// Defensive: Yalnızca yetkili admin kullanıcılar kampanya listesini görebilir.

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('campaigns.read');
$__campaignListAfterAuthAt = microtime(true);

// ─── Parametre Yardımcıları ──────────────────────────────────────────────────

function campaignListValues(mixed $value): array
{
    if (is_array($value)) {
        return array_values(array_filter(array_map(static fn($item) => trim((string) $item), $value), static fn($item) => $item !== ''));
    }

    $normalized = trim((string) $value);
    if ($normalized === '') {
        return [];
    }

    return array_values(array_filter(array_map('trim', explode(',', $normalized)), static fn($item) => $item !== ''));
}

function campaignListAllowedValues(mixed $value, array $allowed): array
{
    $allowedLookup = array_flip($allowed);
    return array_values(array_filter(campaignListValues($value), static fn($item) => isset($allowedLookup[$item])));
}

function campaignListOptionalDate(array $params, string $key): ?string
{
    $value = trim((string) ($params[$key] ?? ''));
    if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }

    return $value;
}

function campaignListOptionalInt(array $params, string $key): ?int
{
    if (!isset($params[$key]) || trim((string) $params[$key]) === '') {
        return null;
    }

    $value = (int) $params[$key];
    return max(0, $value);
}

function campaignListAddInFilter(array &$where, array &$bindings, string $column, string $paramPrefix, array $values): void
{
    if (empty($values)) {
        return;
    }

    $placeholders = [];
    foreach ($values as $index => $value) {
        $placeholder = ':' . $paramPrefix . '_' . $index;
        $placeholders[] = $placeholder;
        $bindings[$placeholder] = $value;
    }

    $where[] = $column . ' IN (' . implode(', ', $placeholders) . ')';
}

function campaignListAddAudienceSourceFilter(array &$where, mixed $value): void
{
    $values = campaignListAllowedValues($value, ['candidate_pool', 'masterdata', 'file', 'advanced_query']);
    if (empty($values)) {
        return;
    }

    $clauses = [];
    foreach ($values as $source) {
        if ($source === 'candidate_pool') {
            // Platform / Şirket adayları çözülmüş alıcı listesi olarak saklanır.
            $clauses[] = "(c.segment_type IN ('manual', 'all_filtered') AND c.segment_ref NOT LIKE '%\"source\":\"masterdata\"%' AND c.segment_ref NOT LIKE '%\"source\": \"masterdata\"%')";
        } elseif ($source === 'masterdata') {
            $clauses[] = "(c.segment_type = 'masterdata_filtered' OR c.segment_ref LIKE '%\"source\":\"masterdata\"%' OR c.segment_ref LIKE '%\"source\": \"masterdata\"%')";
        } elseif ($source === 'file') {
            $clauses[] = "c.segment_type = 'file'";
        } elseif ($source === 'advanced_query') {
            $clauses[] = "c.segment_type IN ('query_dsl', 'query')";
        }
    }

    if (!empty($clauses)) {
        $where[] = '(' . implode(' OR ', $clauses) . ')';
    }
}

// ─── Query Parametreleri ─────────────────────────────────────────────────────

$params = $_GET;
$limit = isset($params['limit']) ? max(1, min(100, (int) $params['limit'])) : 25;
$page = isset($params['page']) ? max(1, (int) $params['page']) : null;
$offset = isset($params['offset'])
    ? max(0, (int) $params['offset'])
    : ($page !== null ? ($page - 1) * $limit : 0);

$search = trim((string) ($params['q'] ?? ''));
$sort = (string) ($params['sort'] ?? 'created_at');
$dir = strtoupper((string) ($params['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

$allowedSorts = [
    'name'         => 'c.name',
    'total_sent'   => 'c.total_sent',
    'total_failed' => 'c.total_failed',
    'created_at'   => 'c.created_at',
];
$orderBy = $allowedSorts[$sort] ?? $allowedSorts['created_at'];

$where = [];
$bindings = [];

if ($search !== '') {
    $where[] = '(c.name LIKE :search_name OR c.subject LIKE :search_subject)';
    $bindings[':search_name'] = '%' . $search . '%';
    $bindings[':search_subject'] = '%' . $search . '%';
}

campaignListAddInFilter(
    $where,
    $bindings,
    'c.channel',
    'channel',
    campaignListAllowedValues($params['channel'] ?? [], ['email', 'sms'])
);
campaignListAddInFilter(
    $where,
    $bindings,
    'c.status',
    'status',
    campaignListAllowedValues($params['status'] ?? [], ['draft', 'queued', 'scheduled', 'sending', 'done', 'failed', 'cancelled'])
);
campaignListAddAudienceSourceFilter($where, $params['segmentType'] ?? $params['segment_type'] ?? []);
campaignListAddInFilter(
    $where,
    $bindings,
    'c.provider',
    'provider',
    campaignListAllowedValues($params['provider'] ?? [], ['aws', 'elastic', 'interaktif'])
);

$createdAtStart = campaignListOptionalDate($params, 'createdAtStart');
$createdAtEnd = campaignListOptionalDate($params, 'createdAtEnd');
$scheduledAtStart = campaignListOptionalDate($params, 'scheduledAtStart');
$scheduledAtEnd = campaignListOptionalDate($params, 'scheduledAtEnd');

if ($createdAtStart !== null) {
    $where[] = 'c.created_at >= :created_at_start';
    $bindings[':created_at_start'] = $createdAtStart . ' 00:00:00';
}
if ($createdAtEnd !== null) {
    $where[] = 'c.created_at <= :created_at_end';
    $bindings[':created_at_end'] = $createdAtEnd . ' 23:59:59';
}
if ($scheduledAtStart !== null) {
    $where[] = 'c.scheduled_at >= :scheduled_at_start';
    $bindings[':scheduled_at_start'] = $scheduledAtStart . ' 00:00:00';
}
if ($scheduledAtEnd !== null) {
    $where[] = 'c.scheduled_at <= :scheduled_at_end';
    $bindings[':scheduled_at_end'] = $scheduledAtEnd . ' 23:59:59';
}

$numericFilters = [
    ['key' => 'minTotalRecipients', 'column' => 'c.total_recipients', 'operator' => '>=', 'param' => ':min_total_recipients'],
    ['key' => 'maxTotalRecipients', 'column' => 'c.total_recipients', 'operator' => '<=', 'param' => ':max_total_recipients'],
    ['key' => 'minTotalSent', 'column' => 'c.total_sent', 'operator' => '>=', 'param' => ':min_total_sent'],
    ['key' => 'maxTotalSent', 'column' => 'c.total_sent', 'operator' => '<=', 'param' => ':max_total_sent'],
    ['key' => 'minTotalFailed', 'column' => 'c.total_failed', 'operator' => '>=', 'param' => ':min_total_failed'],
    ['key' => 'maxTotalFailed', 'column' => 'c.total_failed', 'operator' => '<=', 'param' => ':max_total_failed'],
];

foreach ($numericFilters as $filter) {
    $value = campaignListOptionalInt($params, $filter['key']);
    if ($value === null) {
        continue;
    }

    $where[] = "{$filter['column']} {$filter['operator']} {$filter['param']}";
    $bindings[$filter['param']] = $value;
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// ─── Veritabanı Sorgusu ──────────────────────────────────────────────────────
// Mimar Notu: Count + liste sorgusu — N+1 riski yok.
//             Sıralama DB tarafında yapılır (PHP tarafında sıralama gereksiz).

$db = DbConnection::getInstance()->getConnection();
$__campaignListAfterDbAt = microtime(true);

try {
    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM   campaigns c
        {$whereSql}
    ");
    foreach ($bindings as $key => $value) {
        $countStmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT c.id, c.name, c.channel, c.status, c.subject,
               c.total_recipients, c.total_sent, c.total_failed,
               c.scheduled_at, c.started_at, c.finished_at,
               c.created_by, a.name AS created_by_name, a.avatar_url AS created_by_avatar,
               c.created_at, c.updated_at
        FROM   campaigns c
        LEFT JOIN admins a ON a.id = c.created_by
        {$whereSql}
        ORDER  BY {$orderBy} {$dir}, c.id {$dir}
        LIMIT  :limit OFFSET :offset
    ");
    foreach ($bindings as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $__campaignListAfterQueryAt = microtime(true);

    $campaigns = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $__campaignListAfterFetchAt = microtime(true);

    // Tip dönüşümü — frontend strict type beklediği için sayısal alanları cast et
    $result = array_map(static function (array $row): array {
        return [
            'id'               => (int) $row['id'],
            'name'             => $row['name'],
            'channel'          => $row['channel'],
            'status'           => $row['status'],
            'subject'          => $row['subject'],
            'total_recipients' => (int) ($row['total_recipients'] ?? 0),
            'total_sent'       => (int) ($row['total_sent'] ?? 0),
            'total_failed'     => (int) ($row['total_failed'] ?? 0),
            'scheduled_at'     => $row['scheduled_at'],
            'started_at'       => $row['started_at'],
            'finished_at'      => $row['finished_at'],
            'created_by'       => $row['created_by'] ?? null,
            'created_by_name'  => $row['created_by_name'] ?? null,
            'created_by_avatar' => $row['created_by_avatar'] ?? null,
            'created_at'       => $row['created_at'],
            'updated_at'       => $row['updated_at'],
        ];
    }, $campaigns);

    $__campaignListAfterMapAt = microtime(true);

    $totalMs = (microtime(true) - $__campaignListStartedAt) * 1000;
    if ($totalMs >= (int) EnvLoader::get('SLOW_REQUEST_LOG_MS', 1000)) {
        Logger::warn('[SLOW_CAMPAIGN_LIST_TIMING]', [
            'total_ms'      => round($totalMs, 2),
            'bootstrap_ms'  => round(($__campaignListAfterBootstrapAt - $__campaignListStartedAt) * 1000, 2),
            'auth_ms'       => round(($__campaignListAfterAuthAt - $__campaignListAfterBootstrapAt) * 1000, 2),
            'db_ms'         => round(($__campaignListAfterDbAt - $__campaignListAfterAuthAt) * 1000, 2),
            'query_ms'      => round(($__campaignListAfterQueryAt - $__campaignListAfterDbAt) * 1000, 2),
            'fetch_ms'      => round(($__campaignListAfterFetchAt - $__campaignListAfterQueryAt) * 1000, 2),
            'map_ms'        => round(($__campaignListAfterMapAt - $__campaignListAfterFetchAt) * 1000, 2),
            'row_count'     => count($campaigns),
            'memory_mb'     => round(memory_get_peak_usage(true) / 1048576, 2),
        ]);
    }

    Response::success([
        'items' => $result,
        'pagination' => [
            'currentPage' => (int) floor($offset / $limit) + 1,
            'totalPages' => (int) ceil($total / $limit),
            'totalItems' => $total,
            'perPage' => $limit,
            'limit' => $limit,
            'offset' => $offset,
            'hasMore' => ($offset + $limit) < $total,
        ],
    ]);

} catch (PDOException $e) {
    error_log("[KRİTİK_HATA] Kampanya listeleme başarısız: " . $e->getMessage());
    Response::error('Kampanyalar yüklenirken bir hata oluştu.', 500);
}
