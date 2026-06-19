<?php
/**
 * [ENDPOINT: Admin → Gönderici Hesapları → Liste]
 *
 * GET /api/admin/sender-accounts?channel=email|sms
 *
 * Belirli kanaldaki AKTİF gönderici hesaplarını döndürür. config_json
 * (kimlik bilgisi) yanıta ASLA dahil edilmez — sadece UI listeleme için
 * gerekli minimum alanlar gönderilir.
 *
 * Kanal filtresi opsiyoneldir; verilmezse her iki kanaldan da AKTİF hesaplar döner.
 *
 * Yanıt:
 *   {
 *     status: "success",
 *     data: {
 *       accounts: [
 *         { id, provider_key, provider_label, channel, label, slug, is_default }
 *       ]
 *     }
 *   }
 *
 * @solid
 *   SRP : Yalnızca hesap listeleme; başlık listesi başka endpoint'te.
 *   DIP : SenderAccountRepository soyutlamasını kullanır.
 *
 * Performans: Liste küçüktür (≤ 50 satır), HTTP cache header'ı ile
 * 60 sn boyunca tarayıcı cache'inde tutulabilir.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../../../services/Providers/SenderAccountRepository.php';
require_once __DIR__ . '/../../../services/Providers/ProviderRegistry.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// Yetki: hesap listesini sadece bildirim gönderebilen admin'ler görür.
AuthMiddleware::requireAdminAnyPermission(['notifications.smsSend', 'notifications.mailSend']);

$channel = trim((string) ($_GET['channel'] ?? ''));
$repo    = new SenderAccountRepository();

// Kanal verilmediyse hem email hem sms'i birleştirip dön.
if ($channel === '') {
    $accounts = array_merge(
        $repo->findActiveByChannel('email'),
        $repo->findActiveByChannel('sms')
    );
} else {
    if (!in_array($channel, ['email', 'sms'], true)) {
        Response::error("'channel' parametresi email veya sms olmalıdır.", 422);
    }
    $accounts = $repo->findActiveByChannel($channel);
}

// config_json kimlik bilgileri (AccessKey/SecretKey/ApiKey/Password) ASLA dışarı
// sızdırılmaz; sadece UI'da gönderici adresi inşası için gereken alanlar serileştirilir:
//   - domains[]         → email hesabı için domain seçici options
//   - default_from_name → "Gönderici Adı" alanının placeholder/default değeri
$serialized = array_map(static function (SenderAccount $acc): array {
    // Email hesabı için verified domain listesi; SMS hesabında boş.
    $domains         = [];
    $defaultFromName = '';
    if ($acc->channel === 'email') {
        $rawDomains = $acc->config['Domains'] ?? [];
        if (is_string($rawDomains) && $rawDomains !== '') {
            $rawDomains = [$rawDomains];
        }
        $domains = array_values(array_filter(array_map(
            static fn($d) => strtolower(trim((string) $d)),
            (array) $rawDomains
        )));
        $defaultFromName = (string) ($acc->config['FromName'] ?? $acc->label);
    }

    return [
        'id'                => $acc->id,
        'provider_key'      => $acc->providerKey,
        'provider_label'    => ProviderRegistry::humanLabel($acc->providerKey),
        'channel'           => $acc->channel,
        'label'             => $acc->label,
        'slug'              => $acc->slug,
        'is_default'        => $acc->isDefault,
        // Email hesapları için UI gönderici seçimi
        'domains'           => $domains,
        'default_from_name' => $defaultFromName,
    ];
}, $accounts);

// UI 60 sn cache'leyebilir; hesap listesi sık değişmez.
header('Cache-Control: private, max-age=60');

Response::success(['accounts' => $serialized], 'Gönderici hesap listesi alındı.');
