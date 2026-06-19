<?php
/**
 * [API: KAMPANYA ZAMANLA]
 * POST /api/admin/campaigns/schedule
 *
 * Kampanyayı belirli bir tarih/saatte gönderilmek üzere zamanlar.
 * Cron scheduler zamanı geldiğinde kampanyayı başlatır.
 *
 * Request Body:
 * {
 *   "campaign_id":   123,
 *   "scheduled_at":  "2026-05-15 09:00:00",
 *   "spread_config": {              // Opsiyonel
 *     "start": "2026-05-15 09:00",
 *     "end":   "2026-05-18 09:00"
 *   }
 * }
 *
 * Response (200):
 * {
 *   "status": "success",
 *   "message": "Kampanya 2026-05-15 09:00:00 tarihinde gönderilecek.",
 *   "data": { "campaign_id": 123, "scheduled_at": "2026-05-15 09:00:00" }
 * }
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/CampaignConstants.php';
require_once __DIR__ . '/../../../cron-jobs/Campaign/CampaignQueueService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminAnyPermission(['notifications.smsSend', 'notifications.mailSend']);

$input = getJsonInput();

// ─── Girdi Doğrulama ──────────────────────────────────────────────────────────

$campaignId  = (int) ($input['campaign_id'] ?? 0);
$scheduledAt = trim((string) ($input['scheduled_at'] ?? ''));

if ($campaignId <= 0) {
    Response::error('"campaign_id" zorunludur ve pozitif bir tamsayı olmalıdır.', 422);
}

if ($scheduledAt === '') {
    Response::error('"scheduled_at" zorunludur (Y-m-d H:i:s formatında).', 422);
}

$ts = strtotime($scheduledAt);
if ($ts === false) {
    Response::error('"scheduled_at" geçersiz tarih formatında.', 422);
}

if ($ts <= time()) {
    Response::error('Zamanlama tarihi gelecekte olmalıdır.', 422);
}

// Standart formata normalize et
$scheduledAt = date('Y-m-d H:i:s', $ts);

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

// ─── Zamanla ──────────────────────────────────────────────────────────────────

$db      = DbConnection::getInstance()->getConnection();
$service = new CampaignQueueService($db);
$result  = $service->schedule($campaignId, $scheduledAt, $spreadConfig);

if (!$result['success']) {
    Response::error($result['message'], 422);
}

Response::success([
    'campaign_id'  => $campaignId,
    'scheduled_at' => $scheduledAt,
], $result['message']);
