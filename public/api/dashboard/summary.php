<?php
// public/api/dashboard/summary.php
// Şirket Dashboard Özet Verileri

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $user['context']['company_id']; // JWT context içinden
$db = DbConnection::getInstance()->getConnection();

// --- 1. GENEL SAYILAR ---
// Toplam Aktif İlan
$stmt = $db->prepare("SELECT COUNT(*) FROM jobs WHERE company_id = :cid AND status = 'YAYINDA'");
$stmt->bindValue(':cid', $companyId);
$stmt->execute();
$activeJobs = (int) $stmt->fetchColumn();

// Toplam Başvuru (Tüm ilanlara)
$stmt = $db->prepare("
    SELECT COUNT(*) FROM applications a
    JOIN jobs j ON a.job_id = j.id
    WHERE j.company_id = :cid
");
$stmt->bindValue(':cid', $companyId);
$stmt->execute();
$totalApplications = (int) $stmt->fetchColumn();

// Toplam Görüntülenme
$stmt = $db->prepare("SELECT SUM(view_count) FROM jobs WHERE company_id = :cid");
$stmt->bindValue(':cid', $companyId);
$stmt->execute();
$totalViews = (int) $stmt->fetchColumn();

// Mülakat Sürecindeki Adaylar
$stmt = $db->prepare("
    SELECT COUNT(*) FROM applications a
    JOIN jobs j ON a.job_id = j.id
    JOIN pipelines p ON a.pipeline_id = p.id
    WHERE j.company_id = :cid AND p.type IN ('CUSTOM', 'FINAL_POSITIVE')
");
$stmt->bindValue(':cid', $companyId);
$stmt->execute();
$inInterview = (int) $stmt->fetchColumn();

// --- 2. SON 7 GÜN TREND ---
$stmt = $db->prepare("
    SELECT DATE(a.created_at) as date, COUNT(*) as count
    FROM applications a
    JOIN jobs j ON a.job_id = j.id
    WHERE j.company_id = :cid AND a.created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    GROUP BY DATE(a.created_at)
    ORDER BY date ASC
");
$stmt->bindValue(':cid', $companyId);
$stmt->execute();
$trendRaw = $stmt->fetchAll(PDO::FETCH_ASSOC);

$trend = [];
for ($i = 6; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $found = array_filter($trendRaw, fn($r) => $r['date'] === $date);
    $trend[] = [
        'date' => $date,
        'count' => $found ? (int) array_values($found)[0]['count'] : 0
    ];
}

// --- 3. EN ÇOK BAŞVURU ALAN İLANLAR (Top 5) ---
$stmt = $db->prepare("
    SELECT id, title, slug, application_count, view_count
    FROM jobs
    WHERE company_id = :cid
    ORDER BY application_count DESC
    LIMIT 5
");
$stmt->bindValue(':cid', $companyId);
$stmt->execute();
$topJobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

Response::success([
    'overview' => [
        'active_jobs' => $activeJobs,
        'total_applications' => $totalApplications,
        'total_views' => $totalViews,
        'in_interview' => $inInterview,
        'conversion_rate' => $totalViews > 0 ? round(($totalApplications / $totalViews) * 100, 1) : 0
    ],
    'trend' => $trend,
    'top_jobs' => $topJobs
]);
