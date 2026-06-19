<?php
/**
 * [MODÜL: SÖZLEŞME OLUŞTURMA]
 * Amaç: Şirket yeni bir sözleşme tanımlar.
 * Auth: Company (JWT zorunlu)
 * Method: POST
 *
 * Mühendislik Notu:
 *   PDF dosyası önceden storage/upload.php (category: documents)
 *   ile CDN'e yüklenmiş olmalıdır. Bu endpoint sadece metadata kaydeder.
 *
 * Body: { title, type, file_url, is_required? }
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$user = requireAuth();

if (empty($user['context']['company_id'])) {
    Response::error('Bu endpoint sadece şirket hesapları içindir.', 403);
}

$companyId = $user['context']['company_id'];
$input = getJsonInput();

// Girdi doğrulama
$valid = Validator::validate($input, [
    'title'    => 'required',
    'type'     => 'required',
    'file_url' => 'required',
]);

// Tip doğrulama
if (!in_array($valid['type'], ['job', 'event', 'both'], true)) {
    Response::error("Geçersiz sözleşme tipi. İzin verilenler: job, event, both", 400);
}

// Veri hazırlığı
$data = [
    'company_id'  => $companyId,
    'title'       => $valid['title'],
    'type'        => $valid['type'],
    'file_url'    => $valid['file_url'],
    'is_required' => isset($input['is_required']) ? (int) $input['is_required'] : 1,
    'is_active'   => 1,
];

$contractModel = new CompanyContract();
$id = $contractModel->entity_create($data);

if (!$id) {
    Response::error('Sözleşme oluşturulamadı.', 500);
}

Logger::info("[SÖZLEŞME] Yeni sözleşme oluşturuldu. ID: {$id}, Başlık: {$valid['title']}, Şirket: {$companyId}");

Response::success(['id' => $id], 'Sözleşme başarıyla oluşturuldu.', 201);
