<?php
/**
 * [MODÜL: PIPELINE ŞABLON GÜNCELLEME]
 * Amaç: Var olan pipeline şablonunu günceller.
 * Güvenlik: JWT + İlan yönetimi izni + Şirket izolasyonu
 * 
 * API: POST /api/pipeline-templates/update?id=UUID
 * 
 * Body: (Sadece değişen alanlar gönderilir)
 * {
 *   "name": "Güncel Staj Süreci",
 *   "description": "v2 — envanter testleri eklendi",
 *   "stages": [...]
 * }
 * 
 * Mimar Notu: updated_by alanı JWT'den otomatik set edilir.
 */

require_once __DIR__ . '/../common.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$templateId = $_GET['id'] ?? null;
if (!$templateId) {
    Response::error('id parametresi gereklidir.', 400);
}

$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

$userId = $user['id'] ?? null;
if (!$userId) {
    Response::error('Kullanıcı kimliği doğrulanamadı.', 403);
}

$input = getJsonInput();

// Sahiplik kontrolü
$templateModel = new PipelineTemplate();
$existing = $templateModel->verifyOwnership($templateId, $companyId);

if (!$existing) {
    Response::error('Şablon bulunamadı veya bu şirkete ait değil.', 404);
}

// Güncellenecek verileri hazırla
$updateData = [];
if (isset($input['name'])) {
    if (strlen($input['name']) > 150) {
        Response::error('Şablon adı en fazla 150 karakter olabilir.', 400);
    }
    $updateData['name'] = $input['name'];
}
if (array_key_exists('description', $input)) {
    $updateData['description'] = $input['description'];
}
if (isset($input['stages'])) {
    if (!is_array($input['stages']) || empty($input['stages'])) {
        Response::error('stages alanı en az bir aşama içermelidir.', 400);
    }
    $updateData['stages'] = $input['stages'];
}

if (empty($updateData)) {
    Response::error('Güncellenecek alan belirtilmedi.', 400);
}

try {
    $templateModel->updateTemplate($templateId, $updateData, $userId);
    Response::success(['id' => $templateId], 'Şablon başarıyla güncellendi.');

} catch (\InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400);
} catch (\Exception $e) {
    error_log("[KRİTİK_HATA] Pipeline şablon güncelleme başarısız: " . $e->getMessage());
    Response::error('Şablon güncellenirken bir hata oluştu.', 500);
}
