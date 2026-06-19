<?php
// public/api/jobs/stats.php
// İlan İstatistikleri Sayfası - OPTIMIZE EDİLMİŞ VERSİYON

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

// --- FILTER LOGIC BUILDER ---
$filterData = FilterHelper::buildFilters($_GET);
$filterWhere = !empty($filterData['where']) ? " AND " . $filterData['where'] : "";
$filterParams = $filterData['bindings'];

// Helper function to bind all parameters
$bindAllParams = function ($stmt, $additionalParams = []) use ($jobId, $filterParams) {
    $stmt->bindValue(':job_id', $jobId);
    foreach ($filterParams as $key => $val) {
        $stmt->bindValue($key, $val);
    }
    foreach ($additionalParams as $key => $val) {
        $stmt->bindValue($key, $val);
    }
};

// --- 1. OVERVIEW + INTERVIEW COUNT (TEK SORGU) ---
// View count, application count ve interview count'u tek sorguda al
$overviewSql = "
    SELECT 
        j.view_count,
        COUNT(DISTINCT a.id) as application_count,
        COUNT(DISTINCT CASE 
            WHEN p.type IN ('CUSTOM', 'FINAL_POSITIVE') THEN a.id 
            ELSE NULL 
        END) as interview_count
    FROM jobs j
    LEFT JOIN applications a ON j.id = a.job_id
    LEFT JOIN candidates c ON a.candidate_id = c.id
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id
    LEFT JOIN pipelines p ON a.pipeline_id = p.id
    WHERE j.id = :job_id
        {$filterWhere}
    GROUP BY j.id, j.view_count
";

$stmt = $db->prepare($overviewSql);
$bindAllParams($stmt);
$stmt->execute();
$overviewData = $stmt->fetch(PDO::FETCH_ASSOC);

$viewCount = (int) ($overviewData['view_count'] ?? 0);
$applicationCount = (int) ($overviewData['application_count'] ?? 0);
$interviewCount = (int) ($overviewData['interview_count'] ?? 0);

$overview = [
    'view_count' => $viewCount,
    'application_count' => $applicationCount,
    'interview_count' => $interviewCount,
    'conversion_rate' => $viewCount > 0
        ? round(($applicationCount / $viewCount) * 100, 1)
        : 0
];

// --- 2. BAŞVURU TRENDİ (Son 7 Gün) ---
$trendSql = "
    SELECT 
        DATE(a.created_at) as date, 
        COUNT(*) as count
    FROM applications a
    LEFT JOIN candidates c ON a.candidate_id = c.id
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id
    WHERE a.job_id = :job_id
        AND a.created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
        {$filterWhere}
    GROUP BY DATE(a.created_at)
    ORDER BY date ASC
";

$stmt = $db->prepare($trendSql);
$bindAllParams($stmt);
$stmt->execute();
$trendRaw = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Son 7 günü doldur
$trend = [];
for ($i = 6; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $found = array_filter($trendRaw, fn($r) => $r['date'] === $date);
    $trend[] = [
        'date' => $date,
        'count' => $found ? (int) array_values($found)[0]['count'] : 0
    ];
}

// --- 3. PIPELINE ÖZETİ (TEK SORGU) ---
// Tüm pipeline'ları ve filtrelenmiş application sayılarını tek sorguda al
$pipelineSql = "
    SELECT 
        p.id, 
        p.name, 
        p.color, 
        p.order_index,
        COUNT(DISTINCT CASE 
            WHEN a.id IS NOT NULL THEN a.id 
            ELSE NULL 
        END) as count
    FROM pipelines p
    LEFT JOIN applications a ON p.id = a.pipeline_id AND a.job_id = :job_id
    LEFT JOIN candidates c ON a.candidate_id = c.id
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id
    WHERE p.job_id = :job_id_pipeline
        AND (a.id IS NULL OR 1=1 {$filterWhere})
    GROUP BY p.id, p.name, p.color, p.order_index
    ORDER BY p.order_index
";

$stmt = $db->prepare($pipelineSql);
$bindAllParams($stmt, [':job_id_pipeline' => $jobId]);
$stmt->execute();
$pipelineSummary = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Count'ları integer'a çevir
$pipelineSummary = array_map(function ($p) {
    $p['count'] = (int) $p['count'];
    return $p;
}, $pipelineSummary);

Response::success([
    'overview' => $overview,
    'trend' => $trend,
    'pipeline_summary' => $pipelineSummary
]);
