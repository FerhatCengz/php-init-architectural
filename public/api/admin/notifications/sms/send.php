<?php
/**
 * Admin SMS gönderim endpoint'i.
 *
 * `to` string ise tekil numara → SmsManager::send()
 * `to` dizi   ise 1-N toplu  → SmsManager::sendToMany()
 * `driver` ile sağlayıcı override edilebilir (opsiyonel).
 */

require_once __DIR__ . '/../../../common.php';
require_once __DIR__ . '/../_helpers.php';
require_once __DIR__ . '/../../../../services/SMS/SmsManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminPermission('notifications.smsSend');

$input   = getJsonInput();
$to      = $input['to']      ?? null;
$message = $input['message'] ?? null;

if (empty($to)) {
    Response::error('"to" alanı zorunludur.', 422);
}
if (!is_string($message) || trim($message) === '') {
    Response::error('"message" alanı zorunludur.', 422);
}

$options = [];
if (!empty($input['header']))  $options['header']  = $input['header'];
if (!empty($input['send_at'])) $options['send_at'] = $input['send_at'];

$sms = new SmsManager(resolveDriverName($input));

if (is_array($to)) {
    // 1-N toplu gönderim
    $to = array_values(array_filter(array_map('trim', $to)));
    if (empty($to)) {
        Response::error('"to" dizisi boş olamaz.', 422);
    }
    $result = $sms->sendToMany($to, trim($message), $options);
} else {
    // Tekil gönderim
    $result = $sms->send(trim($to), trim($message), $options);
}

if (!$result['success']) {
    Response::error($result['error'] ?? 'SMS gönderilemedi.', 502, $result);
}

Response::success($result, 'SMS başarıyla gönderildi.');
