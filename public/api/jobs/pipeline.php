<?php
// public/api/jobs/pipeline.php
// Kanban Board için Pipeline + Adaylar

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_JOB);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$jobId = $_GET['job_id'] ?? null;
if (!$jobId) {
    Response::error('job_id parametresi gereklidir.', 400);
}

$db = DbConnection::getInstance()->getConnection();

requireOwnership('job', $jobId, $user['context']['company_id']);

// 1. Pipeline Sütunlarını Getir
$stmt = $db->prepare("SELECT id, name, color, order_index, type FROM pipelines WHERE job_id = :job_id ORDER BY order_index");
$stmt->bindValue(':job_id', $jobId);
$stmt->execute();
$pipelines = $stmt->fetchAll(PDO::FETCH_ASSOC);

// 2. Her Pipeline için Adayları Getir (Filtreleme ile)
$sql = "
    SELECT 
        a.id as application_id,
        a.pipeline_id,
        a.rating,
        a.is_viewed,
        a.created_at,
        a.auto_score,
        c.id as candidate_id,
        c.first_name,
        c.last_name,
        c.email,
        c.avatar_url,
        c.university,
        c.department,
        c.grade
    FROM applications a
    JOIN candidates c ON a.candidate_id = c.id
    WHERE a.job_id = :job_id
";

$params = [':job_id' => $jobId];

// --- Filters ---
$filterData = FilterHelper::buildFilters($_GET);
if (!empty($filterData['where'])) {
    $sql .= " AND " . $filterData['where'];
}
$params = array_merge($params, $filterData['bindings']);

$sql .= " ORDER BY a.created_at DESC";

$stmt = $db->prepare($sql);
foreach ($params as $key => $val) {
    $stmt->bindValue($key, $val);
}
$stmt->execute();
$applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

// 3. Adayları Pipeline'lara göre grupla
$groupedByPipeline = [];
foreach ($applications as $app) {
    $pid = $app['pipeline_id'];
    if (!isset($groupedByPipeline[$pid])) {
        $groupedByPipeline[$pid] = [];
    }
    // Pipeline ID'yi application'dan çıkar (gereksiz tekrar)
    unset($app['pipeline_id']);
    $groupedByPipeline[$pid][] = $app;
}

// 4. Son yapıyı oluştur
foreach ($pipelines as &$pipeline) {
    $pipeline['candidates'] = $groupedByPipeline[$pipeline['id']] ?? [];
    $pipeline['count'] = count($pipeline['candidates']);
}

Response::success([
    'job_id' => $jobId,
    'pipelines' => $pipelines,
    'total_candidates' => count($applications)
]);
