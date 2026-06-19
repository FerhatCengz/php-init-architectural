<?php
/**
 * Admin zamanlanmış SMS gönderim iptali endpoint'i.
 *
 * Yalnızca henüz başlamamış veya devam eden zamanlanmış gönderimler iptal edilebilir.
 * `driver` ile sağlayıcı override edilebilir (opsiyonel).
 */

require_once __DIR__ . '/../../../common.php';
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../../services/SMS/SmsManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('notifications.smsSend');

$input      = getJsonInput();
$campaignId = trim($input['id'] ?? '');

if ($campaignId === '') {
    Response::error('"id" alanı zorunludur.', 422);
}

$sms    = new SmsManager(resolveDriverName($input));
$result = $sms->cancelSending($campaignId);

if (!$result['success']) {
    Response::error($result['error'] ?? 'Gönderim iptal edilemedi.', 502, $result);
}

Response::success($result, 'Zamanlanmış gönderim başarıyla iptal edildi.');
