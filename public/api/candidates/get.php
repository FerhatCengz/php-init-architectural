<?php
// public/api/candidates/get.php
// GÜVENLİK: Sadece bu şirketin ilanlarına başvurmuş adayın detayını gösterir

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('id parametresi gereklidir.', 400);
}

$db = DbConnection::getInstance()->getConnection();
$companyId = $user['context']['company_id'];

// GÜVENLİK: Bu aday, bu şirketin ilanlarına başvurmuş mu?
$stmt = $db->prepare("
    SELECT COUNT(*) 
    FROM applications a 
    JOIN jobs j ON a.job_id = j.id 
    WHERE a.candidate_id = :cid AND j.company_id = :company_id
");
$stmt->execute([':cid' => $id, ':company_id' => $companyId]);
$hasApplied = (int) $stmt->fetchColumn();

if ($hasApplied === 0) {
    Response::error('Bu adayı görüntüleme yetkiniz yok.', 403);
}

// Aday bilgisi
$stmt = $db->prepare("
    SELECT id, first_name, last_name, email, phone, avatar_url, 
           university, department, grade, graduation_year, gender, 
           socials, resume_url
    FROM candidates WHERE id = :id
");
$stmt->execute([':id' => $id]);
$candidate = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$candidate) {
    Response::error('Aday bulunamadı.', 404);
}

// JSON decode
if ($candidate['socials']) {
    $candidate['socials'] = json_decode($candidate['socials'], true);
}

// Bu adayın BU ŞİRKETİN ilanlarına yaptığı başvurular (DÜZELTİLDİ: company_id kullanılıyor)
$stmt = $db->prepare("
    SELECT 
        a.id as application_id,
        a.rating,
        a.is_favorite,
        a.created_at as applied_at,
        j.id as job_id,
        j.title as job_title,
        j.slug as job_slug,
        p.name as pipeline_name,
        p.color as pipeline_color
    FROM applications a
    JOIN jobs j ON a.job_id = j.id
    JOIN pipelines p ON a.pipeline_id = p.id
    WHERE a.candidate_id = :cid AND j.company_id = :company_id
    ORDER BY a.created_at DESC
");
$stmt->bindValue(':cid', $id);
$stmt->bindValue(':company_id', $companyId);
$stmt->execute();
$applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

$candidate['applications'] = $applications;
$candidate['application_count'] = count($applications);

Response::success($candidate);
