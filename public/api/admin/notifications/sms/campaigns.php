<?php
/**
 * Admin SMS kampanya listesi endpoint'i.
 *
 * Hesaptaki kampanya ID'lerini sayfalı olarak listeler (50 adet/sayfa, yeniden eskiye).
 * `page`   — Sayfa numarası, ilk sayfa 0 (opsiyonel, varsayılan: 0)
 * `driver` — Sağlayıcı override (opsiyonel)
 */

require_once __DIR__ . '/../../../common.php';
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../../services/SMS/SmsManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('notifications.smsRead');

$page   = max(0, (int) ($_GET['page'] ?? 0));
$sms    = new SmsManager(resolveDriverName($_GET));
$result = $sms->getCampaignList($page);

if (!$result['success']) {
    Response::error($result['error'] ?? 'Kampanya listesi alınamadı.', 502, $result);
}

Response::success($result, 'Kampanya listesi alındı.');
