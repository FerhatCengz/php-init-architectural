<?php
/**
 * Admin SMS gönderici başlık listesi endpoint'i.
 *
 * Hesaptaki tüm onaylı originatör başlıklarını ve varsayılan başlığı döndürür.
 * `driver` query parametresiyle sağlayıcı override edilebilir (opsiyonel).
 */

require_once __DIR__ . '/../../../common.php';
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../../services/SMS/SmsManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('notifications.smsRead');

$sms     = new SmsManager(resolveDriverName($_GET));
$headers = $sms->getAvailableHeaders();
$default = $sms->getDefaultHeader();

Response::success([
    'default_header' => $default,
    'headers'        => $headers,
], 'Başlık listesi alındı.');
