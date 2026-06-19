<?php
// public/api/events/my-list.php
// Şirketimin Etkinlikleri (Özel Endpoint)
// Sadece giriş yapmış şirket kullanıcısının kendi etkinliklerini listeler.

require_once __DIR__ . '/../common.php';

$user = requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// Sadece şirket yetkilileri veya company_id context'i olanlar
if (empty($user['context']['company_id'])) {
    Response::error('Bu endpoint sadece şirket hesapları içindir.', 403);
}

$companyId = $user['context']['company_id'];
$params = $_GET;

$pinContext = strtoupper(trim((string) ($params['pin_context'] ?? 'PANEL')));
if (!in_array($pinContext, ['PANEL', 'VITRIN'], true)) {
    $pinContext = 'PANEL';
}

// Zorunlu olarak company_id'yi override et
$params['company_id'] = $companyId;
$params['pin_context'] = $pinContext;

// Filtre parametrelerini array içine almamıza gerek yok, searchAndPaginate metoduna direkt $params gidiyor.
// Ancak AdvancedBaseModel kullanımından farklı olarak custom SQL yazdığımız için
// $params içinde gelen 'status', 'type', 'start_date_min' gibi keyler direkt işlenecek.
// Bu yüzden ekstra bir mapping yapmaya gerek yok.

// Model üzerinden arama yap
$model = new Event();
$result = $model->searchAndPaginate($params);

Response::success($result);
