<?php
/**
 * [ENDPOINT: Admin → Gönderici Hesapları → Gönderim Limitleri]
 *
 * GET /api/admin/sender-accounts/quotas
 *
 * AKTİF gönderici hesaplarının provider bağımsız kapasite/kredi bilgisini
 * döndürür. Kampanya sihirbazında her hesap kartının altında "kota/kredi"
 * göstergesi için kullanılır.
 *
 * config_json (kimlik bilgisi) yanıta ASLA dahil edilmez.
 *
 * Hata izolasyonu: Bir hesabın sağlayıcı çağrısı patlarsa diğer hesaplar
 * etkilenmez; o hesap için { quota: null, error: "..." } döner.
 *
 * Desteklenmeyen sağlayıcılar limit/kredi sorgusunu desteklemez → quota: null.
 *
 * Yanıt:
 *   {
 *     status: "success",
 *     data: {
 *       accounts: [
 *         { id, label, provider_key, kind,
 *           quota: { max_24h, sent_24h, reserved, effective_used_24h, remaining_24h, max_send_rate } | { credits } | null,
 *           error: string | null }
 *       ]
 *     }
 *   }
 *
 * @solid
 *   SRP : Yalnızca HTTP adaptörü; kapasite toplama service katmanındadır.
 *   DIP : Provider detaylarına değil, SenderAccountCapacityService'e bağımlıdır.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../services/Providers/SenderAccountCapacityService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// Yetki: limitleri/kredileri ilgili kanalda gönderebilen admin'ler görür.
AuthMiddleware::requireAdminAnyPermission(['notifications.mailSend', 'notifications.smsSend']);

$service    = new SenderAccountCapacityService();
$serialized = $service->listActiveAccountCapacities();

// Limit verisi gerçek-zamanlıya yakındır ama kart başına AWS çağrısı pahalıdır;
// 60 sn tarayıcı cache'i kabul edilebilir tazeliktir.
header('Cache-Control: private, max-age=60');

Response::success(['accounts' => $serialized], 'Gönderici hesap limitleri alındı.');
