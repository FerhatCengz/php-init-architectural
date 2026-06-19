<?php
/**
 * [MODÜL: ETKİNLİK GÜNCELLEME]
 * Amaç: Etkinlik bilgilerini, konuşmacıları ve programı günceller.
 * Güvenlik: JWT + Etkinlik yönetimi izni + Şirket izolasyonu
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../helpers/SecurityHelper.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_EVENT_MANAGE);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('id parametresi gereklidir.', 400);
}

$input = getJsonInput();

// Yetki kontrolü (SQL bilgisi model katmanında)
$eventModel = new Event();
$event = $eventModel->verifyOwnership($id, $user['context']['company_id']);

if (!$event) {
    Response::error('Etkinlik bulunamadı veya yetkiniz yok.', 404);
}

// Event Data Preparation
$eventData = [];
$speakers = null;
$agenda = null;

$allowedEventFields = [
    'title',
    'slug',
    'description',
    'type',
    'status',
    'start_date',
    'end_date',
    'location_type',
    'location',
    'city',
    'location_link',
    'quota',
    'image_url',
    'is_external_application',
    'external_application_url'
];

// Dış Kaynak (External Application) Kontrolü
if (isset($input['is_external_application'])) {
    $input['is_external_application'] = ($input['is_external_application'] === true || $input['is_external_application'] === 1 || $input['is_external_application'] === 'true') ? 1 : 0;
    
    if ($input['is_external_application'] === 1) {
        if (empty($input['external_application_url'])) {
            Response::error('Dış kaynak yönlendirmesi seçildiğinde URL zorunludur.', 400);
        }
        if (!filter_var($input['external_application_url'], FILTER_VALIDATE_URL)) {
            Response::error('Lütfen geçerli bir yönlendirme adresi (URL) giriniz.', 400);
        }
        $input['external_application_url'] = trim($input['external_application_url']);
    } else {
        $input['external_application_url'] = null;
    }
}

// Slug oluşturma (model katmanında company slug çekilir)
if (isset($input['title'])) {
    $companySlug = $eventModel->getCompanySlug($event['company_id']);

    require_once __DIR__ . '/../../helpers/SlugHelper.php';
    $db = DbConnection::getInstance()->getConnection();
    $input['slug'] = SlugHelper::generateUnique($db, 'events', $input['title'], $companySlug, $id);
}

// Girdiyi ayrıştır
foreach ($input as $key => $value) {
    if ($key === 'program') {
        $agenda = $value;
    } elseif ($key === 'speakers') {
        $speakers = $value;
    } elseif (in_array($key, $allowedEventFields)) {
        if (in_array($key, ['description', 'location'])) {
            $value = SecurityHelper::cleanHTML($value);
        }
        $eventData[$key] = $value;
    }
}

if (empty($eventData) && $speakers === null && $agenda === null) {
    Response::error('Güncellenecek alan belirtilmedi.', 400);
}

// Service ile güncelle
require_once __DIR__ . '/../../services/EventService.php';
$service = new EventService();

try {
    $service->updateWithRelations($id, $eventData, $speakers, $agenda);
    Response::success(null, 'Etkinlik başarıyla güncellendi.');
} catch (Exception $e) {
    Response::error('Etkinlik güncellenirken bir hata oluştu: ' . $e->getMessage(), 500);
}
