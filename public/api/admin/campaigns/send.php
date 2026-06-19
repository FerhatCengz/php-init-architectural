<?php
/**
 * [API: KAMPANYA GÖNDER — HEMEN]
 * POST /api/admin/campaigns/send
 *
 * Mevcut create.php ile oluşturulmuş kampanyayı "hemen gönder" kuyruğuna alır.
 * Client'a 202 Accepted döner; gönderim background worker tarafından yapılır.
 *
 * Request Body:
 * {
 *   "campaign_id": 123,
 *   "spread_config": {              // Opsiyonel — time-spread
 *     "start": "2026-05-13 14:00",
 *     "end":   "2026-05-16 14:00"
 *   }
 * }
 *
 * Response (202):
 * {
 *   "status": "success",
 *   "message": "Kampanya kuyruğa alındı. Gönderim en kısa sürede başlayacak.",
 *   "data": {
 *     "campaign_id": 123,
 *     "log_file_path": "storage/logs/campaigns/xxx.jsonl"
 *   }
 * }
 *
 * Güvenlik: Admin yetkisi + kampanya izni gerekli.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../../../services/MasterDataTokenManager.php';
require_once __DIR__ . '/../../../services/MasterDataCampaignHelper.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/CampaignConstants.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/CampaignQueueService.php';
// Mimar Notu: Cron modülleri PROJECT_ROOT/PUBLIC_ROOT/STORAGE_ROOT sabitine bağımlı.
//             common.php PUBLIC_ROOT ve STORAGE_ROOT'u zaten tanımlar.
// Otomatik yapı tespiti — nested (public/) ve flat deploy uyumlu.
if (!defined('PROJECT_ROOT')) {
    define('PROJECT_ROOT', basename(PUBLIC_ROOT) === 'public' ? dirname(PUBLIC_ROOT) : PUBLIC_ROOT);
}
// Inline scheduler bağımlılıkları
require_once __DIR__ . '/../../../cron-jobs/Campaign/JsonlLogger.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/SegmentQueryValidator.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/BatchClaimer.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/SpreadPlanner.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/BatchBuilder.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/BatchProcessor.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/BatchWorker.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/StaleWorkerRecovery.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/WorkerSpawner.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/CampaignScheduler.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminAnyPermission(['notifications.smsSend', 'notifications.mailSend']);

$input = getJsonInput();

// ─── Girdi Doğrulama ──────────────────────────────────────────────────────────

$campaignId = (int) ($input['campaign_id'] ?? 0);
if ($campaignId <= 0) {
    Response::error('"campaign_id" zorunludur ve pozitif bir tamsayı olmalıdır.', 422);
}

// Time-spread konfigürasyonu (opsiyonel)
$spreadConfig = null;
if (!empty($input['spread_config']) && is_array($input['spread_config'])) {
    $spreadStart = trim((string) ($input['spread_config']['start'] ?? ''));
    $spreadEnd   = trim((string) ($input['spread_config']['end']   ?? ''));

    if ($spreadStart === '' || $spreadEnd === '') {
        Response::error('Time-spread konfigürasyonunda "start" ve "end" alanları zorunludur.', 422);
    }

    $tsStart = strtotime($spreadStart);
    $tsEnd   = strtotime($spreadEnd);

    if ($tsStart === false || $tsEnd === false) {
        Response::error('Time-spread tarihleri geçersiz formatta.', 422);
    }

    if ($tsEnd <= $tsStart) {
        Response::error('Time-spread bitiş tarihi başlangıç tarihinden sonra olmalıdır.', 422);
    }

    $spreadConfig = [
        'start' => date('Y-m-d H:i:s', $tsStart),
        'end'   => date('Y-m-d H:i:s', $tsEnd),
    ];
}

// ─── Kuyruğa Al ───────────────────────────────────────────────────────────────

$db      = DbConnection::getInstance()->getConnection();
$service = new CampaignQueueService($db);
$result  = $service->enqueue($campaignId, $spreadConfig);

if (!$result['success']) {
    Response::error($result['message'], 422);
}

// ─── Inline Scheduler Tetikleme ───────────────────────────────────────────────
// Mimar Notu: Cron'a bağımlı olmadan kampanyayı hemen başlatır.
//             Batch oluşturur + worker spawn eder. Cron yalnızca fallback/recovery.
//             API response süresini uzatmaz — batch oluşturma ms seviyesinde.

try {
    $scheduler = new CampaignScheduler($db);
    $schedResult = $scheduler->run();
    Logger::info(sprintf(
        '[SEND_API] Inline scheduler tetiklendi. Başlatılan: %d, Worker: %d',
        $schedResult['campaigns_started'],
        $schedResult['workers_spawned']
    ));
} catch (\Throwable $e) {
    // Inline scheduler hatası API yanıtını etkilememeli — kampanya zaten kuyruğa alındı.
    // Cron bir sonraki döngüde yakalayacak.
    Logger::error('[SEND_API] Inline scheduler hatası (cron fallback devrede): ' . $e->getMessage());
}

// 202 Accepted — gönderim arka planda yapılacak
http_response_code(202);
Response::success([
    'campaign_id'   => $campaignId,
    'log_file_path' => $result['log_file_path'] ?? null,
], $result['message']);
