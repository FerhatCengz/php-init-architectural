<?php
/**
 * [ENDPOINT: Admin → Gönderici Hesabı → SMS Başlıkları]
 *
 * GET /api/admin/sender-accounts/headers?account_id=3
 *
 * Belirli bir SMS hesabına ait AKTİF gönderici başlıklarını döndürür.
 * Yalnızca SMS hesapları için geçerli; email hesabında çağrılırsa boş liste döner.
 *
 * Yanıt:
 *   {
 *     status: "success",
 *     data: {
 *       headers: [{ id, header, is_default }, ...],
 *       default_header_id: number | null
 *     }
 *   }
 *
 * @solid
 *   SRP : Yalnızca başlık listeleme.
 *   DIP : SenderAccountRepository üzerinden çalışır.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../services/Providers/SenderAccountRepository.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// Aynı yetki kuralı (liste endpoint'iyle tutarlı).
AuthMiddleware::requireAdminAnyPermission(['notifications.smsSend', 'notifications.mailSend']);

$accountId = (int) ($_GET['account_id'] ?? 0);
if ($accountId <= 0) {
    Response::error("'account_id' parametresi zorunludur.", 422);
}

$repo = new SenderAccountRepository();

// Hesabın varlığını ve SMS kanalında olduğunu doğrula — yoksa anlamsız liste döner.
try {
    $account = $repo->findById($accountId);
} catch (RuntimeException $e) {
    Response::error('Gönderici hesabı bulunamadı.', 404);
}

if ($account->channel !== 'sms') {
    // Email hesabının başlığı olmaz — sessiz boş liste döner.
    Response::success(['headers' => [], 'default_header_id' => null], 'Bu hesabın başlığı yok (kanal: email).');
}

$headers = $repo->listHeadersByAccount($accountId);
$default = $repo->findDefaultHeaderForAccount($accountId);

$serialized = array_map(static function (SenderHeader $h): array {
    return [
        'id'         => $h->id,
        'header'     => $h->header,
        'is_default' => $h->isDefault,
    ];
}, $headers);

header('Cache-Control: private, max-age=60');

Response::success([
    'headers'           => $serialized,
    'default_header_id' => $default?->id,
], 'SMS başlık listesi alındı.');
