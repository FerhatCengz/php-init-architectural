<?php
/**
 * [API: MAIL JOB DURUM SORGULAMA]
 * GET /api/mail/job-status?id=<mail_job_id>
 *
 * Frontend polling için: kuyruğa alınan toplu mail işinin ilerleme durumunu döndürür.
 *
 * Response:
 * {
 *   "success": true,
 *   "data": {
 *     "id": 42,
 *     "status": "processing",
 *     "total_count": 2000,
 *     "sent_count": 450,
 *     "failed_count": 12,
 *     "progress": 23,          // yüzde (sent+failed / total)
 *     "queued_at": "...",
 *     "started_at": "...",
 *     "finished_at": null
 *   }
 * }
 *
 * Güvenlik: Sadece kendi şirketine ait job_id sorgulanabilir.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// Auth
try {
    $userData  = AuthMiddleware::authenticate();
    // Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
    AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_MAIL_SEND);
    $companyId = $userData['context']['company_id'] ?? null;
} catch (Exception $e) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

$mailJobId = (int) ($_GET['id'] ?? 0);
if ($mailJobId <= 0) {
    Response::error('"id" parametresi zorunludur.', 422);
}

$db   = DbConnection::getInstance()->getConnection();

// Sahiplik kontrolü — başka şirketin job'una erişim engellenir
$stmt = $db->prepare('
    SELECT id, status, total_count, sent_count, failed_count,
           queued_at, started_at, finished_at
    FROM   company_mail_jobs
    WHERE  id         = :id
      AND  company_id = :company_id
    LIMIT 1
');
$stmt->execute([':id' => $mailJobId, ':company_id' => $companyId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$job) {
    Response::error('Mail job bulunamadı veya erişim yetkiniz yok.', 404);
}

$total    = (int) $job['total_count'];
$done     = (int) $job['sent_count'] + (int) $job['failed_count'];
$progress = $total > 0 ? (int) round($done / $total * 100) : 0;

Response::success([
    'id'           => (int) $job['id'],
    'status'       => $job['status'],
    'total_count'  => $total,
    'sent_count'   => (int) $job['sent_count'],
    'failed_count' => (int) $job['failed_count'],
    'progress'     => $progress,
    'queued_at'    => $job['queued_at'],
    'started_at'   => $job['started_at'],
    'finished_at'  => $job['finished_at'],
]);
