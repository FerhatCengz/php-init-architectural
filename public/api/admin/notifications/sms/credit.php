<?php
/**
 * Admin SMS kredi sorgulama endpoint'i.
 * `driver` query parametresiyle sağlayıcı override edilebilir (opsiyonel).
 */

require_once __DIR__ . '/../../../common.php';
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../../services/SMS/SmsManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('notifications.smsRead');

$sms    = new SmsManager(resolveDriverName($_GET));
$result = $sms->checkCredit();

if (!$result['success']) {
    Response::error($result['error'] ?? 'Kredi sorgulanamadı.', 502, $result);
}

Response::success($result, 'Kredi bilgisi alındı.');
