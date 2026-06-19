<?php
/**
 * Admin kişiselleştirilmiş SMS gönderim endpoint'i (N-N).
 *
 * Her numaraya farklı mesaj gönderilir.
 * `driver` ile sağlayıcı override edilebilir (opsiyonel).
 */

require_once __DIR__ . '/../../../common.php';
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../../services/SMS/SmsManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('notifications.smsSend');

$input    = getJsonInput();
$messages = $input['messages'] ?? null;

if (!is_array($messages) || empty($messages)) {
    Response::error('"messages" dizisi zorunludur ve boş olamaz.', 422);
}

foreach ($messages as $idx => $item) {
    if (empty($item['gsm']) || empty($item['message'])) {
        Response::error("messages[{$idx}]: 'gsm' ve 'message' alanları zorunludur.", 422);
    }
}

$options = [];
if (!empty($input['header']))  $options['header']  = $input['header'];
if (!empty($input['send_at'])) $options['send_at'] = $input['send_at'];

$sms    = new SmsManager(resolveDriverName($input));
$result = $sms->sendPersonalized($messages, $options);

if (!$result['success']) {
    Response::error($result['error'] ?? 'Kişiselleştirilmiş SMS gönderilemedi.', 502, $result);
}

Response::success($result, 'Kişiselleştirilmiş SMS başarıyla gönderildi.');
