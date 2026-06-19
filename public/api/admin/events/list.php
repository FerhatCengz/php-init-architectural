<?php
/**
 * ============================================================================
 * ADMIN ETKİNLİK LİSTESİ API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/events/list
 * Amaç     : Admin panelindeki yayındaki ve süreç bekleyen etkinlikleri performans odaklı getirir.
 *
 * Güvenlik:
 *   - Sadece admin scope kabul edilir.
 *   - events.read permission'ı gerekir.
 *
 * Performans:
 *   - SELECT * kullanılmaz.
 *   - Ağır description alanı listeye alınmaz.
 *   - Kayıt toplamı satır başı subquery yerine event_registrations aggregate join'iyle alınır.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('events.read');

$params = $_GET;
$view = trim((string) ($params['view'] ?? 'all'));
if (!in_array($view, ['all', 'pending'], true)) {
    $view = 'all';
}

$limit = isset($params['limit']) ? max(1, min(100, (int) $params['limit'])) : 25;
$page = isset($params['page']) ? max(1, (int) $params['page']) : null;
$offset = isset($params['offset'])
    ? max(0, (int) $params['offset'])
    : ($page !== null ? ($page - 1) * $limit : 0);
$search = adminEventOptionalSearch((string) ($params['q'] ?? ''));
$status = strtoupper(trim((string) ($params['status'] ?? '')));
$sectorValues = normalizeAdminEventFilterValues($params['sector'] ?? []);
$typeValues = normalizeAdminEventFilterValues($params['type'] ?? []);
$locationTypeValues = normalizeAdminEventFilterValues($params['locationType'] ?? $params['location_type'] ?? []);
$cityValues = normalizeAdminEventFilterValues($params['city'] ?? []);
$createdAtStart = adminEventOptionalDateParam($params, 'createdAtStart');
$createdAtEnd = adminEventOptionalDateParam($params, 'createdAtEnd');
$minRegistrations = adminEventOptionalIntParam($params, 'minRegistrations');
$maxRegistrations = adminEventOptionalIntParam($params, 'maxRegistrations');
$minViews = adminEventOptionalIntParam($params, 'minViews');
$maxViews = adminEventOptionalIntParam($params, 'maxViews');
$sort = (string) ($params['sort'] ?? 'created_at');
$dir = strtoupper((string) ($params['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

$allowedSorts = [
    'created_at' => 'e.created_at',
    'start_date' => 'e.start_date',
    'registration_count' => 'registrationCount',
    'view_count' => 'e.view_count',
    'title' => 'e.title',
];
$orderBy = $allowedSorts[$sort] ?? $allowedSorts['created_at'];

$where = [];
$bindings = [];
$allowedPendingStatuses = ['ONAY_BEKLIYOR', 'REDDEDILDI'];
$allowedTypes = ['Buluşma', 'Zirve', 'Networking', 'Webinar', 'Kamp', 'Hackathon', 'Eğitim', 'Finans'];
$allowedLocationTypes = ['Online', 'Fiziksel', 'Hibrit'];

if ($view === 'pending') {
    if ($status !== '' && in_array($status, $allowedPendingStatuses, true)) {
        $where[] = 'e.status = :status';
        $bindings[':status'] = $status;
    } else {
        $where[] = "e.status IN ('ONAY_BEKLIYOR', 'REDDEDILDI')";
    }
} else {
    // Tüm etkinlikler sekmesi sadece yayında olan etkinlikleri gösterir.
    $where[] = "e.status = 'YAYINDA'";
}

$filteredTypeValues = array_values(array_filter($typeValues, static fn($value) => in_array($value, $allowedTypes, true)));
$filteredLocationTypeValues = array_values(array_filter($locationTypeValues, static fn($value) => in_array($value, $allowedLocationTypes, true)));

addAdminEventInFilter($where, $bindings, 'e.type', 'type', $filteredTypeValues);
addAdminEventInFilter($where, $bindings, 'e.location_type', 'locationType', $filteredLocationTypeValues);

if (!empty($cityValues)) {
    $cityConditions = [];

    foreach ($cityValues as $index => $city) {
        $cityKey = ":city_{$index}";
        $locationKey = ":cityLocation_{$index}";
        // Türkçe not: Şehir verisi bazı eski kayıtlarda location alanında kalabildiği için iki kolon birlikte kontrol edilir.
        $cityConditions[] = "(e.city LIKE {$cityKey} OR e.location LIKE {$locationKey})";
        $bindings[$cityKey] = "%{$city}%";
        $bindings[$locationKey] = "%{$city}%";
    }

    $where[] = '(' . implode(' OR ', $cityConditions) . ')';
}

if (!empty($sectorValues)) {
    $sectorConditions = [];
    $sectorIndex = 0;

    foreach ($sectorValues as $sector) {
        foreach (adminEventSectorFilterTerms($sector) as $term) {
            $sectorKey = ":sector_{$sectorIndex}";
            $sectorConditions[] = "c.sector LIKE {$sectorKey}";
            $bindings[$sectorKey] = "%{$term}%";
            $sectorIndex++;
        }
    }

    if (!empty($sectorConditions)) {
        $where[] = '(' . implode(' OR ', $sectorConditions) . ')';
    }
}

if ($createdAtStart !== null) {
    $where[] = 'e.created_at >= :createdAtStart';
    $bindings[':createdAtStart'] = "{$createdAtStart} 00:00:00";
}

if ($createdAtEnd !== null) {
    $where[] = 'e.created_at <= :createdAtEnd';
    $bindings[':createdAtEnd'] = "{$createdAtEnd} 23:59:59";
}

if ($minViews !== null) {
    $where[] = 'e.view_count >= :minViews';
    $bindings[':minViews'] = $minViews;
}

if ($maxViews !== null) {
    $where[] = 'e.view_count <= :maxViews';
    $bindings[':maxViews'] = $maxViews;
}

$db = DbConnection::getInstance()->getConnection();
$hasModerationFeedbacks = adminEventTableExists($db, 'moderation_feedbacks');

if ($search !== '') {
    // Native PDO prepare aynı named placeholder'ı çoklu kullanınca HY093 verebilir.
    // Bu yüzden her arama koşulu benzersiz parametreyle bağlanır.
    $searchConditions = [
        'e.title LIKE :searchTitle',
        'e.slug LIKE :searchEventSlug',
        'e.type LIKE :searchType',
        'e.city LIKE :searchCity',
        'c.name LIKE :searchCompanyName',
        'c.slug LIKE :searchCompanySlug',
        'c.sector LIKE :searchCompanySector',
    ];
    $likeSearch = '%' . $search . '%';
    $bindings[':searchTitle'] = $likeSearch;
    $bindings[':searchEventSlug'] = $likeSearch;
    $bindings[':searchType'] = $likeSearch;
    $bindings[':searchCity'] = $likeSearch;
    $bindings[':searchCompanyName'] = $likeSearch;
    $bindings[':searchCompanySlug'] = $likeSearch;
    $bindings[':searchCompanySector'] = $likeSearch;

    $where[] = '(' . implode(' OR ', $searchConditions) . ')';
}

$registrationJoin = "
    LEFT JOIN (
        SELECT event_id, COUNT(*) AS registrationCount
        FROM event_registrations
        WHERE status <> 'IPTAL'
        GROUP BY event_id
    ) erc ON erc.event_id = e.id
";

if ($minRegistrations !== null) {
    $where[] = 'COALESCE(erc.registrationCount, 0) >= :minRegistrations';
    $bindings[':minRegistrations'] = $minRegistrations;
}

if ($maxRegistrations !== null) {
    $where[] = 'COALESCE(erc.registrationCount, 0) <= :maxRegistrations';
    $bindings[':maxRegistrations'] = $maxRegistrations;
}

$whereClause = empty($where) ? '1=1' : implode(' AND ', $where);
$feedbackJoin = $hasModerationFeedbacks
    ? "
    LEFT JOIN moderation_feedbacks mf
      ON mf.entity_type = 'EVENT'
     AND mf.entity_id = e.id
     AND mf.feedback_type = 'REJECTION'"
    : '';

$baseFromClause = "
    FROM events e
    INNER JOIN companies c ON c.id = e.company_id
    {$registrationJoin}
    WHERE {$whereClause}
";

$listFromClause = "
    FROM events e
    INNER JOIN companies c ON c.id = e.company_id
    {$registrationJoin}
    {$feedbackJoin}
    WHERE {$whereClause}
";

$countStmt = $db->prepare("SELECT COUNT(*) {$baseFromClause}");
bindAdminEventValues($countStmt, $bindings);
$countStmt->execute();
$total = (int) $countStmt->fetchColumn();

$allEventMetricSelect = $view === 'all'
    ? ',
        COALESCE(erc.registrationCount, 0) AS registrationCount,
        ROUND(
            CASE
                WHEN e.view_count > 0 THEN (COALESCE(erc.registrationCount, 0) / e.view_count) * 100
                ELSE 0
            END,
            2
        ) AS conversionRate'
    : '';
$rejectionReasonSelect = $hasModerationFeedbacks
    ? 'mf.reason AS rejectionReason'
    : 'NULL AS rejectionReason';

$sql = "
    SELECT
        e.id,
        e.title,
        e.slug,
        e.type,
        e.status,
        {$rejectionReasonSelect},
        e.start_date AS startDate,
        e.end_date AS endDate,
        e.location_type AS locationType,
        e.location,
        e.city,
        e.quota,
        e.image_url AS imageUrl,
        e.view_count AS viewCount,
        e.is_external_application AS isExternalApplication,
        e.external_application_url AS externalApplicationUrl,
        e.created_at AS createdAt,
        c.name AS companyName,
        c.slug AS companySlug,
        c.logo_url AS companyLogoUrl,
        COALESCE(c.sector, '-') AS companySector
        {$allEventMetricSelect}
    {$listFromClause}
    ORDER BY {$orderBy} {$dir}, e.id {$dir}
    LIMIT :limit OFFSET :offset
";

$stmt = $db->prepare($sql);
bindAdminEventValues($stmt, $bindings);
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

$events = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($events as &$event) {
    $event['companySector'] = adminEventStandardizeSectorLabel((string) ($event['companySector'] ?? ''));
    $event['quota'] = (int) ($event['quota'] ?? 0);
    $event['viewCount'] = (int) ($event['viewCount'] ?? 0);
    $event['isExternalApplication'] = ((int) ($event['isExternalApplication'] ?? 0)) === 1;

    if ($view === 'all') {
        $event['registrationCount'] = (int) ($event['registrationCount'] ?? 0);
        $event['conversionRate'] = (float) ($event['conversionRate'] ?? 0);
    } else {
        unset($event['registrationCount']);
        unset($event['conversionRate']);
    }
}
unset($event);

Response::success([
    'items' => $events,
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
