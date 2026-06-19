<?php
// public/api/events/get.php
// Etkinlik Detayı

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
$slug = $_GET['slug'] ?? null;

if (!$id && !$slug) {
    Response::error('id veya slug parametresi gereklidir.', 400);
}

$db = DbConnection::getInstance()->getConnection();

$sql = "
    SELECT 
        e.*,
        c.name as company_name,
        c.slug as company_slug,
        c.logo_url as company_logo,
        (SELECT COUNT(*) FROM event_registrations WHERE event_id = e.id AND status != 'IPTAL') as registration_count
    FROM events e
    JOIN companies c ON e.company_id = c.id
    WHERE " . ($id ? "e.id = :identifier" : "e.slug = :identifier");

$stmt = $db->prepare($sql);
$stmt->execute([':identifier' => $id ?: $slug]);
$event = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$event) {
    Response::error('Etkinlik bulunamadı.', 404);
}

// Sahiplik kontrolü: Sahibi olmayan kullanıcılar yalnızca YAYINDA etkinlikleri görebilir
$isOwner = false;
$headers = getallheaders();
$authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? null;
if ($authHeader && preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
    require_once __DIR__ . '/../../services/JwtService.php';
    $payload = JwtService::getInstance()->validateToken($matches[1]);
    if ($payload && ($payload['context']['company_id'] ?? null) === $event['company_id']) {
        $isOwner = true;
    }
}

if (!$isOwner && $event['status'] !== 'YAYINDA') {
    Response::error('Etkinlik bulunamadı.', 404);
}

require_once __DIR__ . '/../../models/EventSpeaker.php';
require_once __DIR__ . '/../../models/EventAgenda.php';

// Relational Data Fetch
$speakerModel = new EventSpeaker();
$agendaModel = new EventAgenda();

$relationalSpeakers = $speakerModel->getByEventId($event['id']);
$relationalAgenda = $agendaModel->getByEventId($event['id']);

// Program: Relational only
$event['program'] = !empty($relationalAgenda) ? $relationalAgenda : [];

// Speakers: Relational only
if (!empty($relationalSpeakers)) {
    foreach ($relationalSpeakers as &$sp) {
        // Construct clean company object
        $companyName = $sp['joined_company_name'] ?? $sp['company_name'];
        $companyLogo = $sp['joined_company_logo'] ?? $sp['company_logo'];

        // Map to frontend expectation
        $sp['linkedin'] = $sp['linkedin_url'] ?? null;
        $sp['image'] = $sp['image_url'] ?? null;
        unset($sp['linkedin_url'], $sp['image_url']);

        if ($sp['company_id'] || $companyName) {
            $sp['company'] = [
                'id' => $sp['company_id'],
                'name' => $companyName,
                'slug' => $sp['joined_company_slug'] ?? '',
                'logo' => $companyLogo,
                'logo_url' => $companyLogo
            ];
        }

        // Remove raw fields to clean up response
        unset($sp['joined_company_name'], $sp['joined_company_logo'], $sp['joined_company_slug']);
    }
    $event['speakers'] = $relationalSpeakers;
} else {
    $event['speakers'] = [];
}

// Company objesi
$event['company'] = [
    'id' => $event['company_id'],
    'name' => $event['company_name'],
    'slug' => $event['company_slug'],
    'logo_url' => $event['company_logo']
];
unset($event['company_name'], $event['company_slug'], $event['company_logo']);

// Kalan kontenjan
$event['is_external_application'] = (bool) $event['is_external_application'];
$event['remaining_quota'] = $event['quota'] > 0
    ? max(0, $event['quota'] - $event['registration_count'])
    : null; // null = sınırsız

// Şirket Sözleşmeleri (Etkinlik kaydı sırasında adayın kabul etmesi gereken)
$contractModel = new CompanyContract();
$event['contracts'] = $contractModel->getActiveByCompanyId($event['company_id'], 'event');
foreach ($event['contracts'] as &$contract) {
    $contract['is_required'] = (bool) $contract['is_required'];
}

Response::success($event);
