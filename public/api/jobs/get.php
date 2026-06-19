<?php
// public/api/jobs/get.php
// İlan Detay Sayfası için tüm ilişkisel verileri döner

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
$slug = $_GET['slug'] ?? null;

if (!$id && !$slug) {
    Response::error('ID veya Slug parametresi gereklidir.', 400);
}

$db = DbConnection::getInstance()->getConnection();

// 1. İlan Bilgisi + Şirket Bilgisi (JOIN)
$whereClause = $id ? "j.id = :identifier" : "j.slug = :identifier";
$sql = "
    SELECT 
        j.*,
        c.id as company_id,
        c.name as company_name,
        c.slug as company_slug,
        c.logo_url as company_logo,
        c.sector as company_sector,
        c.employee_count_range as company_size
    FROM jobs j
    JOIN companies c ON j.company_id = c.id
    WHERE {$whereClause}
    LIMIT 1
";
$stmt = $db->prepare($sql);
$stmt->bindValue(':identifier', $id ?? $slug);
$stmt->execute();
$job = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$job) {
    Response::error('İlan bulunamadı.', 404);
}

// Sahiplik kontrolü: Yalnızca ilan sahibi şirket pipeline/stats/criteria görebilir
$isOwner = false;
$headers = getallheaders();
$authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? null;
if ($authHeader && preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
    require_once __DIR__ . '/../../services/JwtService.php';
    $payload = JwtService::getInstance()->validateToken($matches[1]);
    if ($payload && ($payload['context']['company_id'] ?? null) === $job['company_id']) {
        $isOwner = true;
    }
}

if (!$isOwner && $job['status'] !== 'YAYINDA') {
    Response::error('İlan bulunamadı.', 404);
}

// JSON alanları decode et
$job['is_external_application'] = (bool) $job['is_external_application'];
if (!empty($job['locations'])) {
    $decoded = json_decode($job['locations'], true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        $job['locations'] = $decoded;
    } else {
        // Fallback: Virgülle ayrılmış string veya düz metin ise array'e çevir
        $job['locations'] = array_filter(array_map('trim', explode(',', $job['locations'])));
    }
} else {
    $job['locations'] = [];
}

// 2. Pipeline Aşamaları — Yalnızca ilan sahibi şirket görebilir
if ($isOwner) {
    $stmt = $db->prepare("SELECT id, name, color, order_index, type FROM pipelines WHERE job_id = :job_id ORDER BY order_index");
    $stmt->bindValue(':job_id', $job['id']);
    $stmt->execute();
    $job['pipelines'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $job['pipelines'] = [];
}

// 3. İlan Soruları (Başvuru formu için herkese açık)
$stmt = $db->prepare("SELECT id, text, type, options, is_required, order_index FROM job_questions WHERE job_id = :job_id ORDER BY order_index");
$stmt->bindValue(':job_id', $job['id']);
$stmt->execute();
$questions = $stmt->fetchAll(PDO::FETCH_ASSOC);
// JSON decode options
foreach ($questions as &$q) {
    if ($q['options']) {
        $q['options'] = json_decode($q['options'], true);
    }
    $q['is_required'] = (bool) $q['is_required'];
}
$job['questions'] = $questions;

// 4. İlan Kriterleri (Puanlama) — Yalnızca ilan sahibi şirket görebilir
if ($isOwner) {
    require_once __DIR__ . '/../../models/JobCriteria.php';
    $criteriaModel = new JobCriteria();
    $job['criteria'] = $criteriaModel->getByJobId($job['id']);
} else {
    $job['criteria'] = [];
}

// 5. Hızlı İstatistikler — Yalnızca ilan sahibi şirket görebilir
if ($isOwner) {
    $stmt = $db->prepare("
        SELECT
            COUNT(*) as total_applications
        FROM applications
        WHERE job_id = :job_id
    ");
    $stmt->bindValue(':job_id', $job['id']);
    $stmt->execute();
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);

    $job['stats'] = [
        'view_count' => (int) $job['view_count'],
        'application_count' => (int) $stats['total_applications'],
        'conversion_rate' => $job['view_count'] > 0
            ? round(($stats['total_applications'] / $job['view_count']) * 100, 1)
            : 0
    ];
} else {
    $job['stats'] = [];
}

// Gereksiz alanları temizle
unset($job['view_count'], $job['application_count']);

// 6. Şirket Sözleşmeleri (Başvuru sırasında adayın kabul etmesi gereken)
$contractModel = new CompanyContract();
$job['contracts'] = $contractModel->getActiveByCompanyId($job['company_id'], 'job');
foreach ($job['contracts'] as &$contract) {
    $contract['is_required'] = (bool) $contract['is_required'];
}

Response::success($job);
