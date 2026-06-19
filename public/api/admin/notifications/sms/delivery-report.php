<?php
/**
 * Admin SMS teslimat raporu (DLR) sorgulama endpoint'i.
 *
 * `id`     — Gönderim sonrası dönen dlr_id değeri (zorunlu)
 * `driver` — Sağlayıcı override (opsiyonel)
 */

require_once __DIR__ . '/../../../common.php';
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../../services/SMS/SmsManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('notifications.smsRead');

$dlrId = trim($_GET['id'] ?? '');
if ($dlrId === '') {
    Response::error('"id" parametresi zorunludur.', 422);
}

$sms    = new SmsManager(resolveDriverName($_GET));
$result = $sms->getDeliveryReport($dlrId);

if (!$result['success']) {
    Response::error($result['error'] ?? 'Teslimat raporu alınamadı.', 502, $result);
}

Response::success($result, 'Teslimat raporu alındı.');
