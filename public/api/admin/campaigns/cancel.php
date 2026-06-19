<?php
/**
 * [API: KAMPANYA İPTAL]
 * POST /api/admin/campaigns/cancel
 *
 * Kuyruktaki veya zamanlanmış kampanyayı iptal eder.
 * Gönderim başlamış (sending) kampanyalar bu endpoint ile iptal EDİLEMEZ.
 *
 * Request Body:
 * {
 *   "campaign_id": 123
 * }
 *
 * Response (200):
 * {
 *   "status": "success",
 *   "message": "Kampanya başarıyla iptal edildi."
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

$campaignId = (int) ($input['campaign_id'] ?? 0);
if ($campaignId <= 0) {
    Response::error('"campaign_id" zorunludur ve pozitif bir tamsayı olmalıdır.', 422);
}

// ─── İptal Et ─────────────────────────────────────────────────────────────────

$db      = DbConnection::getInstance()->getConnection();
$service = new CampaignQueueService($db);
$result  = $service->cancel($campaignId);

if (!$result['success']) {
    Response::error($result['message'], 422);
}

Response::success([
    'campaign_id' => $campaignId,
], $result['message']);
