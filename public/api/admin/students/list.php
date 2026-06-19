<?php
/**
 * ============================================================================
 * ADMIN ÖĞRENCİ / ADAY LİSTESİ API
 * ============================================================================
 *
 * Endpoint : GET /api/admin/students/list
 * Amaç     : Platform öğrencileri ve dış kaynak adaylarını sayfalı listeler.
 *
 * Güvenlik:
 *   - Sadece admin scope kabul edilir.
 *   - students.read permission'ı gerekir.
 *
 * Performans:
 *   - SELECT * kullanılmaz.
 *   - Şifre, OTP, token, socials gibi liste için gereksiz/ağır alanlar çekilmez.
 *   - COUNT(*) listeyle aynı filtreyi kullanır ama kolon seçmez.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('students.read');

$params = $_GET;
$source = trim((string) ($params['source'] ?? 'platform'));
if (!in_array($source, ['platform', 'external'], true)) {
    $source = 'platform';
}

$limit = isset($params['limit']) ? max(1, min(100, (int) $params['limit'])) : 25;
$page = isset($params['page']) ? max(1, (int) $params['page']) : null;
$offset = isset($params['offset'])
    ? max(0, (int) $params['offset'])
    : ($page !== null ? ($page - 1) * $limit : 0);
$search = normalizeAdminStudentSearch((string) ($params['q'] ?? ''));
$genderValues = normalizeAdminStudentFilterValues($params['gender'] ?? []);
$universityValues = normalizeAdminStudentFilterValues($params['university'] ?? []);
$departmentValues = normalizeAdminStudentFilterValues($params['department'] ?? []);
$gradeValues = normalizeAdminStudentFilterValues($params['grade'] ?? []);
$createdAtStart = trim((string) ($params['createdAtStart'] ?? ''));
$createdAtEnd = trim((string) ($params['createdAtEnd'] ?? ''));
$graduationYearStart = trim((string) ($params['graduationYearStart'] ?? ''));
$graduationYearEnd = trim((string) ($params['graduationYearEnd'] ?? ''));
$resumeStatus = trim((string) ($params['resumeStatus'] ?? ''));
$sourceLabel = normalizeAdminStudentSearch((string) ($params['sourceLabel'] ?? ''));
$company = normalizeAdminStudentSearch((string) ($params['company'] ?? ''));
$sort = (string) ($params['sort'] ?? 'created_at');
$dir = strtoupper((string) ($params['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

$allowedSorts = [
    'created_at' => 'createdAt',
    'first_name' => 'firstName',
    'last_name' => 'lastName',
    'university' => 'university',
    'department' => 'department',
    'grade' => 'grade',
    'graduation_year' => 'graduationYear',
    'source_label' => 'sourceLabel',
];

$platformSortMap = [
    'createdAt' => 'c.created_at',
    'firstName' => 'c.first_name',
    'lastName' => 'c.last_name',
    'university' => 'c.university',
    'department' => 'c.department',
    'grade' => 'c.grade',
    'graduationYear' => 'c.graduation_year',
    'sourceLabel' => 'c.created_at',
];

$externalSortMap = [
    'createdAt' => 'ec.created_at',
    'firstName' => 'ec.first_name',
    'lastName' => 'ec.last_name',
    'university' => 'ec.university',
    'department' => 'ec.department',
    'grade' => 'ec.grade',
    'graduationYear' => 'ec.created_at',
    'sourceLabel' => 'ec.source_label',
];

$sortKey = $allowedSorts[$sort] ?? $allowedSorts['created_at'];
$orderBy = $source === 'external'
    ? ($externalSortMap[$sortKey] ?? $externalSortMap['createdAt'])
    : ($platformSortMap[$sortKey] ?? $platformSortMap['createdAt']);

$bindings = [];
$where = [];
$studentAlias = $source === 'external' ? 'ec' : 'c';

addAdminStudentInFilter($where, $bindings, "{$studentAlias}.gender", 'gender', $genderValues);
addAdminStudentInFilter($where, $bindings, "{$studentAlias}.university", 'university', $universityValues);
addAdminStudentInFilter($where, $bindings, "{$studentAlias}.department", 'department', $departmentValues);
addAdminStudentInFilter($where, $bindings, "{$studentAlias}.grade", 'grade', $gradeValues);

if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $createdAtStart) === 1) {
    $where[] = "{$studentAlias}.created_at >= :createdAtStart";
    $bindings[':createdAtStart'] = $createdAtStart . ' 00:00:00';
}

if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $createdAtEnd) === 1) {
    $where[] = "{$studentAlias}.created_at <= :createdAtEnd";
    $bindings[':createdAtEnd'] = $createdAtEnd . ' 23:59:59';
}

if ($source === 'platform') {
    if ($graduationYearStart !== '' && ctype_digit($graduationYearStart)) {
        $where[] = 'c.graduation_year >= :graduationYearStart';
        $bindings[':graduationYearStart'] = (int) $graduationYearStart;
    }

    if ($graduationYearEnd !== '' && ctype_digit($graduationYearEnd)) {
        $where[] = 'c.graduation_year <= :graduationYearEnd';
        $bindings[':graduationYearEnd'] = (int) $graduationYearEnd;
    }

    if ($resumeStatus === 'exists') {
        $where[] = "(c.resume_url IS NOT NULL AND c.resume_url <> '')";
    } elseif ($resumeStatus === 'missing') {
        $where[] = "(c.resume_url IS NULL OR c.resume_url = '')";
    }
}

if ($source === 'external') {
    if ($sourceLabel !== '') {
        $where[] = 'ec.source_label LIKE :filterSourceLabel';
        $bindings[':filterSourceLabel'] = '%' . $sourceLabel . '%';
    }

    if ($company !== '') {
        $where[] = '(co.name LIKE :filterCompanyName OR co.slug LIKE :filterCompanySlug)';
        $bindings[':filterCompanyName'] = '%' . $company . '%';
        $bindings[':filterCompanySlug'] = '%' . $company . '%';
    }
}

if ($search !== '') {
    $likeSearch = '%' . $search . '%';

    if ($source === 'external') {
        $where[] = "(
            ec.first_name LIKE :searchFirstName
            OR ec.last_name LIKE :searchLastName
            OR ec.email LIKE :searchEmail
            OR ec.university LIKE :searchUniversity
            OR ec.department LIKE :searchDepartment
            OR ec.source_label LIKE :searchSourceLabel
        )";
        $bindings[':searchSourceLabel'] = $likeSearch;
    } else {
        $where[] = "(
            c.first_name LIKE :searchFirstName
            OR c.last_name LIKE :searchLastName
            OR c.email LIKE :searchEmail
            OR c.university LIKE :searchUniversity
            OR c.department LIKE :searchDepartment
        )";
    }

    $bindings[':searchFirstName'] = $likeSearch;
    $bindings[':searchLastName'] = $likeSearch;
    $bindings[':searchEmail'] = $likeSearch;
    $bindings[':searchUniversity'] = $likeSearch;
    $bindings[':searchDepartment'] = $likeSearch;
}

$whereClause = empty($where) ? '1=1' : implode(' AND ', $where);
$db = DbConnection::getInstance()->getConnection();

if ($source === 'external') {
    $fromClause = "
        FROM external_candidates ec
        INNER JOIN companies co ON co.id = ec.company_id
        WHERE {$whereClause}
    ";

    $countStmt = $db->prepare("SELECT COUNT(*) {$fromClause}");
    bindAdminStudentValues($countStmt, $bindings);
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT
            ec.id,
            'external' AS source,
            ec.first_name AS firstName,
            ec.last_name AS lastName,
            ec.email,
            ec.phone,
            ec.gender,
            ec.university,
            ec.department,
            ec.grade,
            ec.source_label AS sourceLabel,
            co.name AS companyName,
            co.slug AS companySlug,
            co.logo_url AS companyLogoUrl,
            ec.created_at AS createdAt
        {$fromClause}
        ORDER BY {$orderBy} {$dir}, ec.id {$dir}
        LIMIT :limit OFFSET :offset
    ");
} else {
    $fromClause = "
        FROM candidates c
        WHERE {$whereClause}
    ";

    $countStmt = $db->prepare("SELECT COUNT(*) {$fromClause}");
    bindAdminStudentValues($countStmt, $bindings);
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT
            c.id,
            'platform' AS source,
            c.first_name AS firstName,
            c.last_name AS lastName,
            c.email,
            c.phone,
            c.gender,
            c.university,
            c.department,
            c.grade,
            c.graduation_year AS graduationYear,
            c.avatar_url AS avatarUrl,
            c.resume_url AS resumeUrl,
            c.created_at AS createdAt
        {$fromClause}
        ORDER BY {$orderBy} {$dir}, c.id {$dir}
        LIMIT :limit OFFSET :offset
    ");
}

bindAdminStudentValues($stmt, $bindings);
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();

$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

if ($source === 'platform') {
    foreach ($students as &$student) {
        $student['resumeExtension'] = extractAdminResumeExtension($student['resumeUrl'] ?? null);
    }
    unset($student);
}

Response::success([
    'items' => $students,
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
