<?php
// public/api/events/create.php
// Yeni Etkinlik Oluştur

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../helpers/SecurityHelper.php';

// Yetki: Etkinlik Yönetimi İzni
$user = AuthMiddleware::hasPermission(RoleManager::PERM_EVENT_MANAGE);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$valid = Validator::validate($input, [
    'title' => 'required|max:255',
    // 'slug' => 'required|max:255', // Otomatik
    'description' => 'required',
    'type' => 'required|in:Buluşma,Zirve,Networking,Webinar,Kamp,Hackathon,Eğitim,Finans',
    'start_date' => 'required'
]);

$db = DbConnection::getInstance()->getConnection();

// Company Slug'ı çek
$companyStmt = $db->prepare("SELECT slug FROM companies WHERE id = :id");
$companyStmt->execute([':id' => $user['context']['company_id']]);
$company = $companyStmt->fetch(PDO::FETCH_ASSOC);
$companySlug = $company ? $company['slug'] : 'etkinlik';

// Slug Oluştur
// Slug Oluştur
require_once __DIR__ . '/../../helpers/SlugHelper.php';
$valid['slug'] = SlugHelper::generateUnique($db, 'events', $valid['title'], $companySlug);

// Prepare Event Data
$eventData = [
    'company_id' => $user['context']['company_id'],
    'title' => $valid['title'],
    'slug' => $valid['slug'],
    'description' => SecurityHelper::cleanHTML($valid['description']),
    'type' => $valid['type'],
    'status' => $input['status'] ?? 'ONAY_BEKLIYOR',
    'start_date' => $valid['start_date'],
    'end_date' => $input['end_date'] ?? null,
    'location_type' => $input['location_type'] ?? 'Online',
    'location' => isset($input['location']) ? SecurityHelper::cleanHTML($input['location']) : null,
    'city' => $input['city'] ?? null,
    'location_link' => $input['location_link'] ?? null,
    'quota' => $input['quota'] ?? 0,
    'image_url' => $input['image_url'] ?? null
];

// Dış Kaynak (External Application) Kontrolü
if (isset($input['is_external_application'])) {
    $eventData['is_external_application'] = ($input['is_external_application'] === true || $input['is_external_application'] === 1 || $input['is_external_application'] === 'true') ? 1 : 0;
    
    if ($eventData['is_external_application'] === 1) {
        if (empty($input['external_application_url'])) {
            Response::error('Dış kaynak yönlendirmesi seçildiğinde URL zorunludur.', 400);
        }
        if (!filter_var($input['external_application_url'], FILTER_VALIDATE_URL)) {
            Response::error('Lütfen geçerli bir yönlendirme adresi (URL) giriniz.', 400);
        }
        $eventData['external_application_url'] = trim($input['external_application_url']);
    } else {
        $eventData['external_application_url'] = null;
    }
} else {
    $eventData['is_external_application'] = 0;
    $eventData['external_application_url'] = null;
}

// Relations
$speakers = isset($input['speakers']) && is_array($input['speakers']) ? $input['speakers'] : [];
$agenda = isset($input['program']) && is_array($input['program']) ? $input['program'] : [];

// Use Service
require_once __DIR__ . '/../../services/EventService.php';
$service = new EventService();

try {
    $id = $service->createWithRelations($eventData, $speakers, $agenda);
    Response::success(['id' => $id, 'slug' => $valid['slug']], 'Etkinlik başarıyla oluşturuldu.', 201);
} catch (Exception $e) {
    Response::error('Etkinlik oluşturulurken bir hata oluştu: ' . $e->getMessage(), 500);
}
