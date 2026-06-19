<?php
/**
 * ============================================================================
 * ADMIN ŞİRKET LİSTESİ API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/companies/list
 * Amaç     : Admin panelindeki şirket listesini veritabanından getirir.
 *
 * Güvenlik:
 *   - Sadece admin scope kabul edilir.
 *   - companies.read permission'ı gerekir.
 */

require_once __DIR__ . '/../../common.php';

function normalizeSearchValue(string $value): string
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

function sectorStandards(): array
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

function standardizeSectorLabel(string $sector): string
{
    if (trim($sector) === '' || trim($sector) === '-') {
        return '-';
    }

    $normalizedSector = normalizeSearchValue($sector);

    foreach (sectorStandards() as $label => $aliases) {
        foreach ($aliases as $alias) {
            $normalizedAlias = normalizeSearchValue($alias);

            if ($normalizedSector === $normalizedAlias || str_contains($normalizedSector, $normalizedAlias)) {
                return $label;
            }
        }
    }

    return $sector;
}

function getSearchTerms(string $search): array
{
    $normalizedSearch = normalizeSearchValue($search);
    $terms = [$search, $normalizedSearch, str_replace(' ', '-', $normalizedSearch)];

    foreach (preg_split('/\s+/', $normalizedSearch) ?: [] as $token) {
        if (strlen($token) >= 2) {
            $terms[] = $token;
        }
    }

    foreach (sectorStandards() as $label => $aliases) {
        foreach ($aliases as $alias) {
            $normalizedAlias = normalizeSearchValue($alias);
            $isSectorMatch = strlen($normalizedSearch) >= 2
                && (
                    str_contains($normalizedAlias, $normalizedSearch)
                    || str_contains($normalizedSearch, $normalizedAlias)
                );

            if ($isSectorMatch) {
                $terms[] = $label;
                array_push($terms, ...$aliases);
                break;
            }
        }
    }

    return array_values(array_unique(array_filter(array_map(
        static fn($term) => trim((string) $term),
        $terms
    ), static fn($term) => $term !== '' && strlen($term) >= 2)));
}

function getSectorFilterTerms(string $sector): array
{
    if ($sector === '') {
        return [];
    }

    $terms = [$sector];
    $normalizedSector = normalizeSearchValue($sector);

    foreach (sectorStandards() as $label => $aliases) {
        if (normalizeSearchValue($label) === $normalizedSector) {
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

function optionalIntParam(array $params, string $key): ?int
{
    if (!isset($params[$key]) || trim((string) $params[$key]) === '') {
        return null;
    }

    return max(0, (int) $params[$key]);
}

function optionalDateParam(array $params, string $key): ?string
{
    if (!isset($params[$key]) || trim((string) $params[$key]) === '') {
        return null;
    }

    $value = trim((string) $params[$key]);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('companies.read');

$params = $_GET;
$limit = isset($params['limit']) ? max(1, min(100, (int) $params['limit'])) : 50;
$offset = isset($params['offset']) ? max(0, (int) $params['offset']) : 0;
$search = trim((string) ($params['q'] ?? ''));
$status = trim((string) ($params['status'] ?? ''));
$sector = trim((string) ($params['sector'] ?? ''));
$createdAtStart = optionalDateParam($params, 'createdAtStart');
$createdAtEnd = optionalDateParam($params, 'createdAtEnd');
$minTotalApplications = optionalIntParam($params, 'minTotalApplications');
$maxTotalApplications = optionalIntParam($params, 'maxTotalApplications');
$minJobApplications = optionalIntParam($params, 'minJobApplications');
$maxJobApplications = optionalIntParam($params, 'maxJobApplications');
$minEventRegistrations = optionalIntParam($params, 'minEventRegistrations');
$maxEventRegistrations = optionalIntParam($params, 'maxEventRegistrations');
$minActiveJobs = optionalIntParam($params, 'minActiveJobs');
$maxActiveJobs = optionalIntParam($params, 'maxActiveJobs');
$minActiveEvents = optionalIntParam($params, 'minActiveEvents');
$maxActiveEvents = optionalIntParam($params, 'maxActiveEvents');
$sort = (string) ($params['sort'] ?? 'created_at');
$dir = strtoupper((string) ($params['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

$allowedSorts = [
    'name' => 'c.name',
    'created_at' => 'c.created_at',
    'activeJobCount' => 'activeJobCount',
    'activeEventCount' => 'activeEventCount',
    'jobApplicationCount' => 'jobApplicationCount',
    'eventRegistrationCount' => 'eventRegistrationCount',
    'totalApplications' => 'totalApplications',
];
$orderBy = $allowedSorts[$sort] ?? $allowedSorts['created_at'];

$where = [];
$bindings = [];

if ($search !== '') {
    $searchConditions = [];

    foreach (getSearchTerms($search) as $index => $term) {
        $nameKey = ":q_name_{$index}";
        $slugKey = ":q_slug_{$index}";
        $sectorKey = ":q_sector_{$index}";

        $searchConditions[] = "(c.name LIKE {$nameKey} OR c.slug LIKE {$slugKey} OR c.sector LIKE {$sectorKey})";
        $bindings[$nameKey] = "%{$term}%";
        $bindings[$slugKey] = "%{$term}%";
        $bindings[$sectorKey] = "%{$term}%";
    }

    if (!empty($searchConditions)) {
        $where[] = '(' . implode(' OR ', $searchConditions) . ')';
    }
}

if ($status === 'active') {
    $where[] = "c.is_verified = 1";
} elseif ($status === 'inactive') {
    $where[] = "c.is_verified = 0";
}

if ($sector !== '') {
    $sectorConditions = [];

    foreach (getSectorFilterTerms($sector) as $index => $term) {
        $sectorKey = ":sector_{$index}";
        $sectorConditions[] = "c.sector LIKE {$sectorKey}";
        $bindings[$sectorKey] = "%{$term}%";
    }

    if (!empty($sectorConditions)) {
        $where[] = '(' . implode(' OR ', $sectorConditions) . ')';
    }
}

if ($createdAtStart !== null) {
    $where[] = "c.created_at >= :createdAtStart";
    $bindings[':createdAtStart'] = "{$createdAtStart} 00:00:00";
}

if ($createdAtEnd !== null) {
    $where[] = "c.created_at <= :createdAtEnd";
    $bindings[':createdAtEnd'] = "{$createdAtEnd} 23:59:59";
}

if ($minTotalApplications !== null) {
    $where[] = "(COALESCE(jac.jobApplicationCount, 0) + COALESCE(erc.eventRegistrationCount, 0)) >= :minTotalApplications";
    $bindings[':minTotalApplications'] = $minTotalApplications;
}

if ($maxTotalApplications !== null) {
    $where[] = "(COALESCE(jac.jobApplicationCount, 0) + COALESCE(erc.eventRegistrationCount, 0)) <= :maxTotalApplications";
    $bindings[':maxTotalApplications'] = $maxTotalApplications;
}

if ($minJobApplications !== null) {
    $where[] = "COALESCE(jac.jobApplicationCount, 0) >= :minJobApplications";
    $bindings[':minJobApplications'] = $minJobApplications;
}

if ($maxJobApplications !== null) {
    $where[] = "COALESCE(jac.jobApplicationCount, 0) <= :maxJobApplications";
    $bindings[':maxJobApplications'] = $maxJobApplications;
}

if ($minEventRegistrations !== null) {
    $where[] = "COALESCE(erc.eventRegistrationCount, 0) >= :minEventRegistrations";
    $bindings[':minEventRegistrations'] = $minEventRegistrations;
}

if ($maxEventRegistrations !== null) {
    $where[] = "COALESCE(erc.eventRegistrationCount, 0) <= :maxEventRegistrations";
    $bindings[':maxEventRegistrations'] = $maxEventRegistrations;
}

if ($minActiveJobs !== null) {
    $where[] = "COALESCE(ajc.activeJobCount, 0) >= :minActiveJobs";
    $bindings[':minActiveJobs'] = $minActiveJobs;
}

if ($maxActiveJobs !== null) {
    $where[] = "COALESCE(ajc.activeJobCount, 0) <= :maxActiveJobs";
    $bindings[':maxActiveJobs'] = $maxActiveJobs;
}

if ($minActiveEvents !== null) {
    $where[] = "COALESCE(aec.activeEventCount, 0) >= :minActiveEvents";
    $bindings[':minActiveEvents'] = $minActiveEvents;
}

if ($maxActiveEvents !== null) {
    $where[] = "COALESCE(aec.activeEventCount, 0) <= :maxActiveEvents";
    $bindings[':maxActiveEvents'] = $maxActiveEvents;
}

$whereClause = empty($where) ? '1=1' : implode(' AND ', $where);
$db = DbConnection::getInstance()->getConnection();

$fromClause = "
    FROM companies c
    LEFT JOIN (
        SELECT company_id, COUNT(*) AS activeJobCount
        FROM jobs
        WHERE status = 'YAYINDA'
        GROUP BY company_id
    ) ajc ON ajc.company_id = c.id
    LEFT JOIN (
        SELECT company_id, COUNT(*) AS activeEventCount
        FROM events
        WHERE status = 'YAYINDA'
        GROUP BY company_id
    ) aec ON aec.company_id = c.id
    LEFT JOIN (
        SELECT j.company_id, COUNT(*) AS jobApplicationCount
        FROM applications a
        INNER JOIN jobs j ON j.id = a.job_id
        GROUP BY j.company_id
    ) jac ON jac.company_id = c.id
    LEFT JOIN (
        SELECT e.company_id, COUNT(*) AS eventRegistrationCount
        FROM event_registrations er
        INNER JOIN events e ON e.id = er.event_id
        WHERE er.status != 'IPTAL'
        GROUP BY e.company_id
    ) erc ON erc.company_id = c.id
";

$countStmt = $db->prepare("SELECT COUNT(*) {$fromClause} WHERE {$whereClause}");
foreach ($bindings as $key => $value) {
    $countStmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$countStmt->execute();
$total = (int) $countStmt->fetchColumn();

$sql = "
    SELECT
        c.id,
        c.name,
        c.slug,
        c.logo_url AS logoUrl,
        c.cover_image_url AS coverImageUrl,
        COALESCE(c.sector, '-') AS sector,
        CASE WHEN c.is_verified = 1 THEN 'active' ELSE 'inactive' END AS status,
        c.created_at AS createdAt,
        COALESCE(ajc.activeJobCount, 0) AS activeJobCount,
        COALESCE(aec.activeEventCount, 0) AS activeEventCount,
        COALESCE(jac.jobApplicationCount, 0) AS jobApplicationCount,
        COALESCE(erc.eventRegistrationCount, 0) AS eventRegistrationCount,
        (COALESCE(jac.jobApplicationCount, 0) + COALESCE(erc.eventRegistrationCount, 0)) AS totalApplications
    {$fromClause}
    WHERE {$whereClause}
    ORDER BY {$orderBy} {$dir}
    LIMIT :limit OFFSET :offset
";

$stmt = $db->prepare($sql);
foreach ($bindings as $key => $value) {
    $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

$companies = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($companies as &$company) {
    $company['sector'] = standardizeSectorLabel((string) ($company['sector'] ?? ''));
}
unset($company);

Response::success([
    'items' => $companies,
    'pagination' => [
        'currentPage' => (int) floor($offset / $limit) + 1,
        'totalPages' => (int) ceil($total / $limit),
        'totalItems' => $total,
        'perPage' => $limit,
    ],
]);
