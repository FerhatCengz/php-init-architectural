<?php
// public/api/jobs/stats-education.php
// İlan İstatistikleri - Eğitim & Profil - OPTIMIZE EDİLMİŞ VERSİYON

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

// --- FILTERS ---
// UNION ALL içindeki her blok için ayrı placeholder prefix'i kullanılır.
// Native prepare modunda aynı named placeholder bir SQL içinde tekrar edemez.
$filterDataUniv = FilterHelper::buildFilters($_GET, 'a', 'c', 'univ');
$filterWhereUniv = !empty($filterDataUniv['where']) ? " AND " . $filterDataUniv['where'] : "";
$filterParamsUniv = $filterDataUniv['bindings'];

$filterDataDept = FilterHelper::buildFilters($_GET, 'a', 'c', 'dept');
$filterWhereDept = !empty($filterDataDept['where']) ? " AND " . $filterDataDept['where'] : "";
$filterParamsDept = $filterDataDept['bindings'];

$filterDataGrade = FilterHelper::buildFilters($_GET, 'a', 'c', 'grade');
$filterWhereGrade = !empty($filterDataGrade['where']) ? " AND " . $filterDataGrade['where'] : "";
$filterParamsGrade = $filterDataGrade['bindings'];

$filterDataGender = FilterHelper::buildFilters($_GET, 'a', 'c', 'gender');
$filterWhereGender = !empty($filterDataGender['where']) ? " AND " . $filterDataGender['where'] : "";
$filterParamsGender = $filterDataGender['bindings'];

$filterParams = array_merge(
    $filterParamsUniv,
    $filterParamsDept,
    $filterParamsGrade,
    $filterParamsGender
);

// Helper to bind all params
$bindAllParams = function ($stmt, $jobParamMap = []) use ($jobId, $filterParams) {
    foreach ($jobParamMap as $jobParam) {
        $stmt->bindValue($jobParam, $jobId);
    }
    foreach ($filterParams as $key => $val) {
        $stmt->bindValue($key, $val);
    }
};

// --- TÜM İSTATİSTİKLERİ TEK SORGUDA AL ---
// UNION ALL ile tüm metrikleri birleştir, sonra PHP'de grupla
$sql = "
    SELECT 
        'university' as metric_type,
        COALESCE(c.university, ec.university) as value,
        COUNT(*) as count
    FROM applications a
    LEFT JOIN candidates c ON a.candidate_id = c.id
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id
    WHERE a.job_id = :job_id_univ
        AND COALESCE(c.university, ec.university) IS NOT NULL
        AND COALESCE(c.university, ec.university) != ''
        {$filterWhereUniv}
    GROUP BY COALESCE(c.university, ec.university)
    
    UNION ALL
    
    SELECT 
        'department' as metric_type,
        COALESCE(c.department, ec.department) as value,
        COUNT(*) as count
    FROM applications a
    LEFT JOIN candidates c ON a.candidate_id = c.id
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id
    WHERE a.job_id = :job_id_dept
        AND COALESCE(c.department, ec.department) IS NOT NULL
        AND COALESCE(c.department, ec.department) != ''
        {$filterWhereDept}
    GROUP BY COALESCE(c.department, ec.department)
    
    UNION ALL
    
    SELECT 
        'grade' as metric_type,
        COALESCE(c.grade, ec.grade) as value,
        COUNT(*) as count
    FROM applications a
    LEFT JOIN candidates c ON a.candidate_id = c.id
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id
    WHERE a.job_id = :job_id_grade
        AND COALESCE(c.grade, ec.grade) IS NOT NULL
        AND COALESCE(c.grade, ec.grade) != ''
        {$filterWhereGrade}
    GROUP BY COALESCE(c.grade, ec.grade)
    
    UNION ALL
    
    SELECT 
        'gender' as metric_type,
        COALESCE(c.gender, ec.gender) as value,
        COUNT(*) as count
    FROM applications a
    LEFT JOIN candidates c ON a.candidate_id = c.id
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id
    WHERE a.job_id = :job_id_gender
        AND COALESCE(c.gender, ec.gender) IS NOT NULL
        AND COALESCE(c.gender, ec.gender) != ''
        {$filterWhereGender}
    GROUP BY COALESCE(c.gender, ec.gender)
";

$stmt = $db->prepare($sql);
$bindAllParams($stmt, [':job_id_univ', ':job_id_dept', ':job_id_grade', ':job_id_gender']);
$stmt->execute();
$allResults = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Sonuçları metrik tipine göre grupla ve sırala
$topUniversities = [];
$topDepartments = [];
$gradeDistribution = [];
$genderDistribution = [];

foreach ($allResults as $row) {
    $item = [
        'value' => $row['value'],
        'count' => (int) $row['count']
    ];

    // Metric type'a göre ilgili diziye ekle
    switch ($row['metric_type']) {
        case 'university':
            $topUniversities[] = $item;
            break;
        case 'department':
            $topDepartments[] = $item;
            break;
        case 'grade':
            $gradeDistribution[] = $item;
            break;
        case 'gender':
            $genderDistribution[] = $item;
            break;
    }
}

// Sıralama ve limitleme (PHP tarafında)
usort($topUniversities, fn($a, $b) => $b['count'] <=> $a['count']);
usort($topDepartments, fn($a, $b) => $b['count'] <=> $a['count']);
usort($gradeDistribution, fn($a, $b) => $b['count'] <=> $a['count']);
usort($genderDistribution, fn($a, $b) => $b['count'] <=> $a['count']);

// Top 10 limit (university ve department için)
$topUniversities = array_slice($topUniversities, 0, 10);
$topDepartments = array_slice($topDepartments, 0, 10);

// Response için formatla (eski API format compatibility)
$formatForResponse = function ($items, $keyName) {
    return array_map(function ($item) use ($keyName) {
        return [
            $keyName => $item['value'],
            'count' => $item['count']
        ];
    }, $items);
};

Response::success([
    'top_universities' => $formatForResponse($topUniversities, 'university'),
    'top_departments' => $formatForResponse($topDepartments, 'department'),
    'grade_distribution' => $formatForResponse($gradeDistribution, 'grade'),
    'gender_distribution' => $formatForResponse($genderDistribution, 'gender')
]);
