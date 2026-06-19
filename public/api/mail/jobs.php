<?php
/**
 * [API: ŞİRKET MAIL JOB LİSTESİ]
 * GET /api/mail/jobs
 *
 * Header'daki mail gönderim takip rozeti için şirket kapsamındaki aktif ve son
 * gönderimleri döndürür. Kullanıcı başka şirketin kuyruğunu göremez.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$userData = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_MAIL_SEND);
$companyId = $userData['context']['company_id'] ?? null;

if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

$db = DbConnection::getInstance()->getConnection();

$stmt = $db->prepare('
    SELECT
        j.id,
        j.job_id,
        COALESCE(job.title, j.subject, "İlan") AS job_title,
        j.status,
        j.total_count,
        j.sent_count,
        j.failed_count,
        j.tag,
        j.queued_at,
        j.started_at,
        j.finished_at
    FROM company_mail_jobs j
    LEFT JOIN jobs job
      ON job.id = j.job_id
     AND job.company_id = j.company_id
    WHERE j.company_id = :company_id
    ORDER BY
        CASE WHEN j.status IN ("queued", "processing") THEN 0 ELSE 1 END,
        COALESCE(j.started_at, j.queued_at) DESC,
        j.id DESC
    LIMIT 12
');
$stmt->execute([':company_id' => $companyId]);

$jobs = [];
$activeCount = 0;

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $total = (int) $row['total_count'];
    $sent = (int) $row['sent_count'];
    $failed = (int) $row['failed_count'];
    $done = $sent + $failed;
    $progress = $total > 0 ? (int) round(($done / $total) * 100) : 0;
    $progress = max(0, min(100, $progress));

    if (in_array($row['status'], ['queued', 'processing'], true)) {
        $activeCount++;
    }

    $jobs[] = [
        'id' => (int) $row['id'],
        'job_id' => $row['job_id'],
        'job_title' => $row['job_title'],
        'status' => $row['status'],
        'total_count' => $total,
        'sent_count' => $sent,
        'failed_count' => $failed,
        'progress' => $progress,
        'tag' => $row['tag'],
        'queued_at' => $row['queued_at'],
        'started_at' => $row['started_at'],
        'finished_at' => $row['finished_at'],
    ];
}

Response::success([
    'jobs' => $jobs,
    'active_count' => $activeCount,
]);
