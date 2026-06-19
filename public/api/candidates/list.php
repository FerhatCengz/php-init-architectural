<?php
// public/api/candidates/list.php
// GÜVENLİK: Sadece bu şirketin ilanlarına başvurmuş adayları gösterir

require_once __DIR__ . '/../common.php';
$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$db = DbConnection::getInstance()->getConnection();
$companyId = $user['context']['company_id'];

// Sayfalama
$limit = min((int) ($_GET['limit'] ?? 20), 100);
$offset = (int) ($_GET['offset'] ?? 0);

// Filtreler
$where = "j.company_id = :company_id";
$params = [':company_id' => $companyId];

if (!empty($_GET['university'])) {
    $where .= " AND c.university LIKE :university";
    $params[':university'] = '%' . $_GET['university'] . '%';
}
if (!empty($_GET['department'])) {
    $where .= " AND c.department LIKE :department";
    $params[':department'] = '%' . $_GET['department'] . '%';
}
if (!empty($_GET['gender'])) {
    $where .= " AND c.gender = :gender";
    $params[':gender'] = $_GET['gender'];
}
if (!empty($_GET['q'])) {
    $where .= " AND (c.first_name LIKE :q OR c.last_name LIKE :q OR c.email LIKE :q)";
    $params[':q'] = '%' . $_GET['q'] . '%';
}

// Sadece bu şirketin ilanlarına başvurmuş adaylar
$sql = "
    SELECT DISTINCT
        c.id,
        c.first_name,
        c.last_name,
        c.email,
        c.phone,
        c.avatar_url,
        c.university,
        c.department,
        c.grade,
        c.graduation_year,
        c.gender,
        c.resume_url,
        (SELECT COUNT(*) FROM applications a2 
         JOIN jobs j2 ON a2.job_id = j2.id 
         WHERE a2.candidate_id = c.id AND j2.company_id = :company_id2) as application_count
    FROM candidates c
    JOIN applications a ON c.id = a.candidate_id
    JOIN jobs j ON a.job_id = j.id
    WHERE {$where}
    ORDER BY c.first_name, c.last_name
    LIMIT :limit OFFSET :offset
";

$stmt = $db->prepare($sql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':company_id2', $companyId);
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Total count
$countSql = "
    SELECT COUNT(DISTINCT c.id)
    FROM candidates c
    JOIN applications a ON c.id = a.candidate_id
    JOIN jobs j ON a.job_id = j.id
    WHERE {$where}
";
$stmt = $db->prepare($countSql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->execute();
$total = (int) $stmt->fetchColumn();

Response::success([
    'data' => $candidates,
    'pagination' => [
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset
    ]
]);
