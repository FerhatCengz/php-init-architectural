<?php
/**
 * [API: KAMPANYA DURUM SORGULAMA]
 * GET /api/admin/campaigns/status?campaign_id=123
 *
 * Kampanyanın anlık durumunu, batch ilerlemesini ve sayaçları döndürür.
 * Frontend'de progress bar ve durum göstergesi için kullanılır.
 *
 * Response (200):
 * {
 *   "status": "success",
 *   "data": {
 *     "campaign": {
 *       "id": 123,
 *       "name": "Burs Duyurusu",
 *       "channel": "email",
 *       "status": "sending",
 *       "total_recipients": 5000,
 *       "total_sent": 3200,
 *       "total_failed": 15,
 *       "started_at": "2026-05-13T14:00:00",
 *       "finished_at": null,
 *       "log_file_path": "storage/logs/campaigns/xxx.jsonl"
 *     },
 *     "batches": {
 *       "total": 10,
 *       "pending": 3,
 *       "processing": 1,
 *       "done": 5,
 *       "failed": 1,
 *       "retrying": 1
 *     },
 *     "last_error": "Bağlantı hatası: Operation timed out ...",
 *     "workers": {
 *       "active": 2,
 *       "total_for_campaign": 4
 *     },
 *     "progress_percent": 65.0
 *   }
 * }
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/CampaignConstants.php';
require_once __DIR__ . '/../../../services/Providers/ProviderRegistry.php';

function campaignStatusProviderLabel(?string $providerKey, ?string $fallbackProvider): ?string
{
    $key = trim((string) ($providerKey ?: $fallbackProvider));
    if ($key === '') {
        return null;
    }

    return match ($key) {
        'AWSSes', 'aws' => 'Amazon SES',
        'ElasticEmail', 'elastic' => 'Elastic Email',
        'InteraktifSms', 'interaktif' => 'Interaktif SMS',
        default => class_exists('ProviderRegistry') ? ProviderRegistry::humanLabel($key) : $key,
    };
}

function campaignStatusSafeBodyPath(int $campaignId, ?string $relativePath): ?string
{
    $relativePath = trim((string) $relativePath);
    if ($relativePath === '') {
        return null;
    }

    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
    if (!str_starts_with($relativePath, 'storage/campaigns/' . $campaignId . '/')) {
        return null;
    }

    $fullPath = PUBLIC_ROOT . '/' . $relativePath;
    $campaignStorageRoot = realpath(STORAGE_ROOT . '/campaigns/' . $campaignId);
    $realPath = is_file($fullPath) ? realpath($fullPath) : false;

    if (
        $campaignStorageRoot === false
        || $realPath === false
        || !str_starts_with($realPath, $campaignStorageRoot . DIRECTORY_SEPARATOR)
    ) {
        return null;
    }

    return $realPath;
}

function campaignStatusResolveBody(int $campaignId, array $campaign): array
{
    $inlineBody = (string) ($campaign['body'] ?? '');
    if (trim($inlineBody) !== '') {
        return [
            'body' => $inlineBody,
            'bodySource' => 'inline',
            'hasBody' => true,
        ];
    }

    $safePath = campaignStatusSafeBodyPath($campaignId, $campaign['body_path'] ?? null);
    if ($safePath !== null) {
        $body = file_get_contents($safePath);
        if (is_string($body) && trim($body) !== '') {
            return [
                'body' => $body,
                'bodySource' => 'file',
                'hasBody' => true,
            ];
        }
    }

    return [
        'body' => null,
        'bodySource' => $campaign['body_path'] ? 'missing' : 'none',
        'hasBody' => false,
    ];
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

/*
 * Bu endpoint gönderim başlatmaz; yalnızca kampanya detayını ve anlık durumunu
 * okur. Bu nedenle kanal gönderim izinleri yerine kampanya okuma izni gerekir.
 * Listeyi görebilen kullanıcı böylece listedeki detay aksiyonunu da kullanabilir.
 */
AuthMiddleware::requireAdminPermission('campaigns.read');

// ─── Girdi Doğrulama ──────────────────────────────────────────────────────────

$campaignId = (int) ($_GET['campaign_id'] ?? 0);
if ($campaignId <= 0) {
    Response::error('"campaign_id" query parametresi zorunludur.', 422);
}

$db = DbConnection::getInstance()->getConnection();

// ─── Kampanya Bilgisi ─────────────────────────────────────────────────────────

$stmt = $db->prepare('
    SELECT c.id, c.name, c.channel, c.status, c.subject, c.body, c.body_path,
           c.provider, c.sender_account_id, c.sender_header_id, c.from_email, c.from_name,
           total_recipients, total_sent, total_failed,
           c.scheduled_at, c.spread_start_at, c.spread_end_at,
           c.started_at, c.finished_at, c.log_file_path,
           c.created_at, c.updated_at,
           sa.label AS sender_account_label,
           sa.slug AS sender_account_slug,
           sa.provider_key AS sender_provider_key,
           sa.channel AS sender_account_channel,
           sh.header AS sender_header
    FROM   campaigns c
    LEFT JOIN sender_accounts sa ON sa.id = c.sender_account_id
    LEFT JOIN sender_headers sh ON sh.id = c.sender_header_id
    WHERE  c.id = :id
    LIMIT  1
');
$stmt->bindValue(':id', $campaignId, PDO::PARAM_INT);
$stmt->execute();
$campaign = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$campaign) {
    Response::error("Kampanya #{$campaignId} bulunamadı.", 404);
}

// ─── Batch İlerlemesi ─────────────────────────────────────────────────────────

$batchStmt = $db->prepare('
    SELECT
        COUNT(*)                                                        AS total,
        SUM(CASE WHEN status = :pending    THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN status = :processing THEN 1 ELSE 0 END) AS processing,
        SUM(CASE WHEN status = :done       THEN 1 ELSE 0 END) AS done,
        SUM(CASE WHEN status = :failed     THEN 1 ELSE 0 END) AS failed,
        SUM(CASE WHEN status = :pending_retry AND retry_count > 0 THEN 1 ELSE 0 END) AS retrying
    FROM campaign_batches
    WHERE campaign_id = :campaign_id
');
$batchStmt->bindValue(':pending',       CampaignConstants::BATCH_PENDING,    PDO::PARAM_STR);
$batchStmt->bindValue(':pending_retry', CampaignConstants::BATCH_PENDING,    PDO::PARAM_STR);
$batchStmt->bindValue(':processing',    CampaignConstants::BATCH_PROCESSING, PDO::PARAM_STR);
$batchStmt->bindValue(':done',          CampaignConstants::BATCH_DONE,       PDO::PARAM_STR);
$batchStmt->bindValue(':failed',        CampaignConstants::BATCH_FAILED,     PDO::PARAM_STR);
$batchStmt->bindValue(':campaign_id',   $campaignId,                          PDO::PARAM_INT);
$batchStmt->execute();
$batches = $batchStmt->fetch(PDO::FETCH_ASSOC);

// Default değerler (henüz batch oluşturulmamışsa)
$batchTotal = (int) ($batches['total'] ?? 0);
$batchDone  = (int) ($batches['done']  ?? 0);

// Son batch hata mesajı — frontend'de "yeniden deneniyor" bandında gösterilir
$errStmt = $db->prepare('
    SELECT error_msg
    FROM   campaign_batches
    WHERE  campaign_id = :campaign_id
      AND  error_msg IS NOT NULL
      AND  error_msg <> \'\'
    ORDER BY id DESC
    LIMIT  1
');
$errStmt->bindValue(':campaign_id', $campaignId, PDO::PARAM_INT);
$errStmt->execute();
$lastError = $errStmt->fetchColumn();
$lastError = ($lastError === false) ? null : (string) $lastError;
$content = campaignStatusResolveBody($campaignId, $campaign);
$providerLabel = campaignStatusProviderLabel($campaign['sender_provider_key'] ?? null, $campaign['provider'] ?? null);

// ─── Worker Durumu ────────────────────────────────────────────────────────────

// Bu kampanya için worker sağlığı.
//   active        : status='running' kayıt sayısı (geriye uyum)
//   healthy_active : running VE heartbeat'i taze (gerçekten çalışıyor)
//   stale_marked   : sistemce 'stale' işaretlenmiş (cron stale-recovery)
// Heartbeat tazelik eşiği = heartbeat aralığının 4 katı (~120 sn); kaçırılan
// bir-iki heartbeat'e tolerans tanır ama ölü process'i (zombie) yakalar.
$workerFreshSec = CampaignConstants::WORKER_HEARTBEAT_SEC * 4;
$workerStmt = $db->prepare('
    SELECT
        SUM(CASE WHEN status = :running THEN 1 ELSE 0 END) AS active,
        SUM(CASE WHEN status = :running2
                  AND heartbeat_at IS NOT NULL
                  AND heartbeat_at >= (NOW() - INTERVAL ' . (int) $workerFreshSec . ' SECOND)
                 THEN 1 ELSE 0 END) AS healthy_active,
        SUM(CASE WHEN status = :stale THEN 1 ELSE 0 END) AS stale_marked,
        COUNT(*) AS total_for_campaign
    FROM   worker_runs
    WHERE  campaign_id = :campaign_id
');
$workerStmt->bindValue(':running',     CampaignConstants::WORKER_RUNNING, PDO::PARAM_STR);
$workerStmt->bindValue(':running2',    CampaignConstants::WORKER_RUNNING, PDO::PARAM_STR);
$workerStmt->bindValue(':stale',       CampaignConstants::WORKER_STALE,   PDO::PARAM_STR);
$workerStmt->bindValue(':campaign_id', $campaignId,                       PDO::PARAM_INT);
$workerStmt->execute();
$workers = $workerStmt->fetch(PDO::FETCH_ASSOC);

$activeWorkers  = (int) ($workers['active']         ?? 0);
$healthyWorkers = (int) ($workers['healthy_active'] ?? 0);
// Bayat = sistemce stale + running ama heartbeat'i eski
$staleWorkers   = (int) ($workers['stale_marked'] ?? 0) + max(0, $activeWorkers - $healthyWorkers);

// ─── İlerleme Yüzdesi ────────────────────────────────────────────────────────

$progressPercent = 0.0;
$totalRecipients = (int) ($campaign['total_recipients'] ?? 0);
$totalSent       = (int) ($campaign['total_sent'] ?? 0);
$totalFailed     = (int) ($campaign['total_failed'] ?? 0);

if ($totalRecipients > 0) {
    $progressPercent = round(($totalSent + $totalFailed) / $totalRecipients * 100, 1);
}

// ─── Takılma Tespiti ───────────────────────────────────────────────────────────
// Runbook'un 1 numaralı arıza senaryosu: "sending görünüyor ama gönderim yok".
// 'sending' + iş kaldı (pending/processing batch) + sağlıklı worker YOK + başlangıçtan
// bu yana grace süresi geçtiyse → kampanya takılmış demektir. Grace, scheduler→worker
// spawn ve ilk batch gecikmesine tolerans tanır (yanlış-pozitif önlenir).
$remainingBatches = (int) ($batches['pending'] ?? 0) + (int) ($batches['processing'] ?? 0);
$startedAtTs = !empty($campaign['started_at']) ? strtotime((string) $campaign['started_at']) : false;
$startedAgoSec = $startedAtTs !== false ? (time() - $startedAtTs) : null;
$stallGraceSec = 180; // 3 dk

$isStalled = $campaign['status'] === 'sending'
    && $remainingBatches > 0
    && $healthyWorkers === 0
    && $startedAgoSec !== null
    && $startedAgoSec >= $stallGraceSec;

// ─── Cevap ────────────────────────────────────────────────────────────────────

Response::success([
    'campaign' => [
        'id'               => (int) $campaign['id'],
        'name'             => $campaign['name'],
        'channel'          => $campaign['channel'],
        'status'           => $campaign['status'],
        'subject'          => $campaign['subject'],
        'provider'         => $campaign['provider'],
        'sender_account_id' => $campaign['sender_account_id'] !== null ? (int) $campaign['sender_account_id'] : null,
        'sender_header_id' => $campaign['sender_header_id'] !== null ? (int) $campaign['sender_header_id'] : null,
        'from_email'       => $campaign['from_email'],
        'from_name'        => $campaign['from_name'],
        'total_recipients' => $totalRecipients,
        'total_sent'       => $totalSent,
        'total_failed'     => $totalFailed,
        'scheduled_at'     => $campaign['scheduled_at'],
        'spread_start_at'  => $campaign['spread_start_at'],
        'spread_end_at'    => $campaign['spread_end_at'],
        'started_at'       => $campaign['started_at'],
        'finished_at'      => $campaign['finished_at'],
        'log_file_path'    => $campaign['log_file_path'],
        'created_at'       => $campaign['created_at'],
    ],
    'sender' => [
        'accountId'     => $campaign['sender_account_id'] !== null ? (int) $campaign['sender_account_id'] : null,
        'accountLabel'  => $campaign['sender_account_label'],
        'accountSlug'   => $campaign['sender_account_slug'],
        'providerKey'   => $campaign['sender_provider_key'] ?? $campaign['provider'],
        'providerLabel' => $providerLabel,
        'channel'       => $campaign['sender_account_channel'] ?? $campaign['channel'],
        'headerId'      => $campaign['sender_header_id'] !== null ? (int) $campaign['sender_header_id'] : null,
        'header'        => $campaign['sender_header'],
        'fromEmail'     => $campaign['from_email'],
        'fromName'      => $campaign['from_name'],
    ],
    'content' => [
        'subject'    => $campaign['subject'],
        'body'       => $content['body'],
        'bodySource' => $content['bodySource'],
        'hasBody'    => $content['hasBody'],
    ],
    'batches' => [
        'total'      => $batchTotal,
        'pending'    => (int) ($batches['pending']    ?? 0),
        'processing' => (int) ($batches['processing'] ?? 0),
        'done'       => $batchDone,
        'failed'     => (int) ($batches['failed']     ?? 0),
        'retrying'   => (int) ($batches['retrying']   ?? 0),
    ],
    'workers' => [
        'active'             => $activeWorkers,
        'healthy_active'     => $healthyWorkers,
        'stale'              => $staleWorkers,
        'total_for_campaign' => (int) ($workers['total_for_campaign'] ?? 0),
    ],
    'last_error'       => $lastError,
    'stalled'          => $isStalled,
    'progress_percent' => $progressPercent,
]);
