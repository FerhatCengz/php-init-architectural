<?php
// public/api/jobs/list.php
// İlan Kartları Listesi (Şirket bilgisi + İstatistikler dahil)

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$params = $_GET;
$limit = isset($params['limit']) ? (int) $params['limit'] : 20;
$offset = isset($params['offset']) ? (int) $params['offset'] : 0;
$status = $params['status'] ?? 'YAYINDA';
$companyId = $params['company_id'] ?? null;
$search = $params['q'] ?? null;
$type = $params['type'] ?? null;
$workModel = $params['work_model'] ?? null;
$sort = $params['sort'] ?? 'publish_date';
$dir = strtoupper($params['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';
$pinContext = strtoupper(trim((string) ($params['pin_context'] ?? 'VITRIN')));
if (!in_array($pinContext, ['PANEL', 'VITRIN'], true)) {
    $pinContext = 'VITRIN';
}

$pinJoin = $pinContext === 'VITRIN'
    ? "LEFT JOIN vitrin_pins p ON p.entity_id = j.id AND p.company_id = j.company_id AND p.entity_type = 'JOB'"
    : "LEFT JOIN job_pins p ON p.job_id = j.id AND p.company_id = j.company_id";
$pinExistsExpr = $pinContext === 'VITRIN' ? 'p.entity_id' : 'p.job_id';

$db = DbConnection::getInstance()->getConnection();

// Dynamic WHERE
$where = ["j.status = :status"];
$bindings = [':status' => $status];

if ($companyId) {
    $where[] = "j.company_id = :company_id";
    $bindings[':company_id'] = $companyId;
}

if ($search) {
    $where[] = "(j.title LIKE :q OR j.description LIKE :q OR j.category LIKE :q)";
    $bindings[':q'] = "%{$search}%";
}

if ($type) {
    $where[] = "j.type = :type";
    $bindings[':type'] = $type;
}

if ($workModel) {
    $where[] = "j.work_model = :work_model";
    $bindings[':work_model'] = $workModel;
}

$whereClause = implode(' AND ', $where);

// Whitelist for ORDER BY to prevent SQL injection
$allowedSorts = ['publish_date', 'created_at', 'view_count', 'application_count', 'title'];
$sort = in_array($sort, $allowedSorts) ? $sort : 'publish_date';

// Total Count
$countSql = "SELECT COUNT(*) FROM jobs j WHERE {$whereClause}";
$stmt = $db->prepare($countSql);
foreach ($bindings as $k => $v)
    $stmt->bindValue($k, $v);
$stmt->execute();
$total = (int) $stmt->fetchColumn();

// Main Query with Company JOIN
$sql = "
    SELECT 
        j.id, j.title, j.slug, j.type, j.work_model, j.category, j.status, j.is_featured,
        IF({$pinExistsExpr} IS NULL, 0, 1) as is_pinned,
        p.pin_order,
        j.view_count,
        j.application_count,
        j.publish_date, j.expiration_date,
        c.id as company_id, c.name as company_name, c.slug as company_slug, c.logo_url as company_logo
    FROM jobs j
    JOIN companies c ON j.company_id = c.id
    {$pinJoin}
    WHERE {$whereClause}
    ORDER BY is_pinned DESC, p.pin_order ASC, j.{$sort} {$dir}
    LIMIT :limit OFFSET :offset
";

$stmt = $db->prepare($sql);
foreach ($bindings as $k => $v)
    $stmt->bindValue($k, $v);
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Her iş için dönüşüm oranı hesapla
foreach ($jobs as &$job) {
    $job['conversion_rate'] = $job['view_count'] > 0
        ? round(($job['application_count'] / $job['view_count']) * 100, 1)
        : 0;

    // Company objesi oluştur
    $job['company'] = [
        'id' => $job['company_id'],
        'name' => $job['company_name'],
        'slug' => $job['company_slug'],
        'logo_url' => $job['company_logo']
    ];
    unset($job['company_id'], $job['company_name'], $job['company_slug'], $job['company_logo']);
}

Response::success([
    'data' => $jobs,
    'pagination' => [
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'has_more' => ($offset + $limit) < $total
    ]
]);
