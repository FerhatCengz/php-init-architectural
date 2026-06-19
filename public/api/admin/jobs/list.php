<?php
/**
 * ============================================================================
 * ADMIN İŞ İLANI LİSTESİ API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/jobs/list
 * Amaç     : Admin panelindeki yayındaki ve süreç bekleyen ilan listelerini performans odaklı getirir.
 *
 * Güvenlik:
 *   - Sadece admin scope kabul edilir.
 *   - jobs.read permission'ı gerekir.
 *
 * Performans:
 *   - SELECT * kullanılmaz.
 *   - Ağır description alanı listeye alınmaz.
 *   - Başvuru toplamı denormalize jobs.application_count üzerinden okunur.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('jobs.read');

function optionalAdminJobSearch(string $search): string
{
    return trim((string) preg_replace('/\s+/', ' ', $search));
}

function bindAdminJobValues(PDOStatement $stmt, array $bindings): void
{
    foreach ($bindings as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
}

function optionalAdminJobIntParam(array $params, string $key): ?int
{
    if (!isset($params[$key]) || trim((string) $params[$key]) === '') {
        return null;
    }

    return max(0, (int) $params[$key]);
}

function optionalAdminJobDateParam(array $params, string $key): ?string
{
    if (!isset($params[$key]) || trim((string) $params[$key]) === '') {
        return null;
    }

    $value = trim((string) $params[$key]);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
}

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
$search = optionalAdminJobSearch((string) ($params['q'] ?? ''));
$status = strtoupper(trim((string) ($params['status'] ?? '')));
$sector = trim((string) ($params['sector'] ?? ''));
$type = trim((string) ($params['type'] ?? ''));
$workModel = trim((string) ($params['workModel'] ?? $params['work_model'] ?? ''));
$category = trim((string) ($params['category'] ?? ''));
$createdAtStart = optionalAdminJobDateParam($params, 'createdAtStart');
$createdAtEnd = optionalAdminJobDateParam($params, 'createdAtEnd');
$minApplications = optionalAdminJobIntParam($params, 'minApplications');
$maxApplications = optionalAdminJobIntParam($params, 'maxApplications');
$minViews = optionalAdminJobIntParam($params, 'minViews');
$maxViews = optionalAdminJobIntParam($params, 'maxViews');
$sort = (string) ($params['sort'] ?? 'created_at');
$dir = strtoupper((string) ($params['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

$allowedSorts = [
    'created_at' => 'j.created_at',
    'publish_date' => 'j.publish_date',
    'application_count' => 'j.application_count',
    'view_count' => 'j.view_count',
    'title' => 'j.title',
];
$orderBy = $allowedSorts[$sort] ?? $allowedSorts['created_at'];

$where = [];
$bindings = [];
$allowedPendingStatuses = ['ONAY_BEKLIYOR', 'REDDEDILDI'];
$allowedTypes = ['Tam Zamanlı', 'Yarı Zamanlı', 'Staj', 'Freelance'];
$allowedWorkModels = ['Ofis', 'Hibrit', 'Uzaktan'];

if ($view === 'pending') {
    if ($status !== '' && in_array($status, $allowedPendingStatuses, true)) {
        $where[] = 'j.status = :status';
        $bindings[':status'] = $status;
    } else {
        $where[] = "j.status IN ('ONAY_BEKLIYOR', 'REDDEDILDI')";
    }
} else {
    // Tüm ilanlar sekmesi sadece yayında olan ilanları gösterir.
    $where[] = "j.status = 'YAYINDA'";
}

if ($type !== '' && in_array($type, $allowedTypes, true)) {
    $where[] = 'j.type = :type';
    $bindings[':type'] = $type;
}

if ($workModel !== '' && in_array($workModel, $allowedWorkModels, true)) {
    $where[] = 'j.work_model = :workModel';
    $bindings[':workModel'] = $workModel;
}

if ($category !== '') {
    $where[] = 'j.category LIKE :category';
    $bindings[':category'] = "%{$category}%";
}

if ($sector !== '') {
    $sectorConditions = [];

    foreach (adminSectorFilterTerms($sector) as $index => $term) {
        $sectorKey = ":sector_{$index}";
        $sectorConditions[] = "c.sector LIKE {$sectorKey}";
        $bindings[$sectorKey] = "%{$term}%";
    }

    if (!empty($sectorConditions)) {
        $where[] = '(' . implode(' OR ', $sectorConditions) . ')';
    }
}

if ($createdAtStart !== null) {
    $where[] = 'j.created_at >= :createdAtStart';
    $bindings[':createdAtStart'] = "{$createdAtStart} 00:00:00";
}

if ($createdAtEnd !== null) {
    $where[] = 'j.created_at <= :createdAtEnd';
    $bindings[':createdAtEnd'] = "{$createdAtEnd} 23:59:59";
}

if ($minApplications !== null) {
    $where[] = 'j.application_count >= :minApplications';
    $bindings[':minApplications'] = $minApplications;
}

if ($maxApplications !== null) {
    $where[] = 'j.application_count <= :maxApplications';
    $bindings[':maxApplications'] = $maxApplications;
}

if ($minViews !== null) {
    $where[] = 'j.view_count >= :minViews';
    $bindings[':minViews'] = $minViews;
}

if ($maxViews !== null) {
    $where[] = 'j.view_count <= :maxViews';
    $bindings[':maxViews'] = $maxViews;
}

$whereClause = empty($where) ? '1=1' : implode(' AND ', $where);
$db = DbConnection::getInstance()->getConnection();
$hasModerationFeedbacks = adminTableExists($db, 'moderation_feedbacks');
$hasJobFulltext = adminTableHasFulltextIndex($db, 'jobs', 'ft_jobs_admin_search');
$hasCompanyFulltext = adminTableHasFulltextIndex($db, 'companies', 'ft_companies_admin_search');

if ($search !== '') {
    // Native PDO prepare aynı named placeholder'ı çoklu kullanınca HY093 verebilir.
    // Bu yüzden her arama koşulu benzersiz parametreyle bağlanır.
    $searchConditions = [
        'j.title LIKE :searchTitle',
        'j.slug LIKE :searchJobSlug',
        'j.category LIKE :searchCategory',
        'c.name LIKE :searchCompanyName',
        'c.slug LIKE :searchCompanySlug',
        'c.sector LIKE :searchCompanySector',
    ];
    $likeSearch = '%' . $search . '%';
    $bindings[':searchTitle'] = $likeSearch;
    $bindings[':searchJobSlug'] = $likeSearch;
    $bindings[':searchCategory'] = $likeSearch;
    $bindings[':searchCompanyName'] = $likeSearch;
    $bindings[':searchCompanySlug'] = $likeSearch;
    $bindings[':searchCompanySector'] = $likeSearch;

    if ($hasJobFulltext) {
        array_unshift($searchConditions, 'MATCH(j.title, j.slug, j.category) AGAINST(:searchJobFulltext IN BOOLEAN MODE)');
        $bindings[':searchJobFulltext'] = $search . '*';
    }

    if ($hasCompanyFulltext) {
        array_unshift($searchConditions, 'MATCH(c.name, c.slug, c.sector) AGAINST(:searchCompanyFulltext IN BOOLEAN MODE)');
        $bindings[':searchCompanyFulltext'] = $search . '*';
    }

    $where[] = '(' . implode(' OR ', $searchConditions) . ')';
    $whereClause = implode(' AND ', $where);
}

$feedbackJoin = $hasModerationFeedbacks
    ? "
    LEFT JOIN moderation_feedbacks mf
      ON mf.entity_type = 'JOB'
     AND mf.entity_id = j.id
     AND mf.feedback_type = 'REJECTION'"
    : '';

$baseFromClause = "
    FROM jobs j
    INNER JOIN companies c ON c.id = j.company_id
    WHERE {$whereClause}
";

$listFromClause = "
    FROM jobs j
    INNER JOIN companies c ON c.id = j.company_id
    {$feedbackJoin}
    WHERE {$whereClause}
";

$countStmt = $db->prepare("SELECT COUNT(*) {$baseFromClause}");
bindAdminJobValues($countStmt, $bindings);
$countStmt->execute();
$total = (int) $countStmt->fetchColumn();

$allJobMetricSelect = $view === 'all'
    ? ',
        j.application_count AS applicationCount,
        ROUND(
            CASE
                WHEN j.view_count > 0 THEN (j.application_count / j.view_count) * 100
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
        j.id,
        j.title,
        j.slug,
        j.cover_image_url AS coverImageUrl,
        j.type,
        j.work_model AS workModel,
        j.category,
        j.locations,
        j.status,
        {$rejectionReasonSelect},
        j.created_at AS createdAt,
        j.publish_date AS publishDate,
        j.expiration_date AS expirationDate,
        j.view_count AS viewCount,
        j.is_external_application AS isExternalApplication,
        j.external_application_url AS externalApplicationUrl,
        c.name AS companyName,
        c.slug AS companySlug,
        c.logo_url AS companyLogoUrl,
        COALESCE(c.sector, '-') AS companySector
        {$allJobMetricSelect}
    {$listFromClause}
    ORDER BY {$orderBy} {$dir}, j.id {$dir}
    LIMIT :limit OFFSET :offset
";

$stmt = $db->prepare($sql);
bindAdminJobValues($stmt, $bindings);
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

$jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($jobs as &$job) {
    $locations = json_decode((string) ($job['locations'] ?? '[]'), true);
    $job['locations'] = is_array($locations) ? $locations : [];
    $job['companySector'] = adminStandardizeSectorLabel((string) ($job['companySector'] ?? ''));
    $job['isExternalApplication'] = ((int) ($job['isExternalApplication'] ?? 0)) === 1;

    if ($view !== 'all') {
        unset($job['applicationCount']);
        unset($job['conversionRate']);
    }
}
unset($job);

Response::success([
    'items' => $jobs,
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
