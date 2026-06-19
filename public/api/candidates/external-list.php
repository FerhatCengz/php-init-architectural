<?php
/**
 * [API: DIŞ KAYNAK ADAY LİSTESİ]
 * Endpoint: GET /api/candidates/external-list.php
 * 
 * Amaç: Şirkete ait external adayları listeler.
 * Güvenlik: JWT → company_id ile izole filtreleme.
 * Desteklenen Filtreler: q (arama), university, department, gender, source_label
 */

require_once __DIR__ . '/../common.php';

// ═══════════════════════════════════════════════════
// 1. AUTH & METHOD
// ═══════════════════════════════════════════════════
$user = AuthMiddleware::authorize(
    ['company'],
    ['admin', 'company_admin', 'recruiter', 'user']
);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $user['context']['company_id'];
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);
$db = DbConnection::getInstance()->getConnection();

// ═══════════════════════════════════════════════════
// 2. SAYFALAMA & FİLTRELER
// ═══════════════════════════════════════════════════
$limit = min((int) ($_GET['limit'] ?? 20), 100);
$offset = (int) ($_GET['offset'] ?? 0);
$sort = $_GET['sort'] ?? 'created_at';
$dir = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

// Güvenli sıralama (SQL Injection koruması)
$allowedSorts = ['created_at', 'first_name', 'last_name', 'email', 'university', 'source_label'];
$sortColumn = in_array($sort, $allowedSorts) ? $sort : 'created_at';

// WHERE yan cümlesi
$where = ['ec.company_id = :company_id'];
$params = [':company_id' => $companyId];

// Arama (Ad, Soyad, Email, Telefon)
if (!empty($_GET['q'])) {
    $q = '%' . trim($_GET['q']) . '%';
    $where[] = "(ec.first_name LIKE :q OR ec.last_name LIKE :q OR ec.email LIKE :q OR ec.phone LIKE :q)";
    $params[':q'] = $q;
}

// Üniversite filtresi
if (!empty($_GET['university'])) {
    $where[] = "ec.university LIKE :university";
    $params[':university'] = '%' . trim($_GET['university']) . '%';
}

// Bölüm filtresi
if (!empty($_GET['department'])) {
    $where[] = "ec.department LIKE :department";
    $params[':department'] = '%' . trim($_GET['department']) . '%';
}

// Cinsiyet filtresi
if (!empty($_GET['gender'])) {
    $where[] = "ec.gender = :gender";
    $params[':gender'] = $_GET['gender'];
}

// Kaynak filtresi
if (!empty($_GET['source_label'])) {
    $where[] = "ec.source_label = :source_label";
    $params[':source_label'] = $_GET['source_label'];
}

$whereClause = implode(' AND ', $where);

// ═══════════════════════════════════════════════════
// 3. TOPLAM SAYIM
// ═══════════════════════════════════════════════════
$countSql = "SELECT COUNT(*) FROM external_candidates ec WHERE {$whereClause}";
$stmt = $db->prepare($countSql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->execute();
$total = (int) $stmt->fetchColumn();

// ═══════════════════════════════════════════════════
// 4. ANA SORGU
// ═══════════════════════════════════════════════════
$sql = "
    SELECT 
        ec.id,
        ec.first_name,
        ec.last_name,
        ec.email,
        ec.phone,
        ec.university,
        ec.department,
        ec.grade,
        ec.gender,
        ec.source_label,
        ec.created_at,
        ec.updated_at,
        (SELECT COUNT(*) FROM applications a WHERE a.external_candidate_id = ec.id) as application_count
    FROM external_candidates ec
    WHERE {$whereClause}
    ORDER BY ec.{$sortColumn} {$dir}
    LIMIT :limit OFFSET :offset
";

$stmt = $db->prepare($sql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

Response::success([
    'data' => $candidates,
    'pagination' => [
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'has_more' => ($offset + $limit) < $total
    ]
]);
