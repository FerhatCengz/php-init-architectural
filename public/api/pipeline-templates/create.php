<?php
/**
 * [MODÜL: PIPELINE ŞABLON OLUŞTURMA]
 * Amaç: Yeni pipeline süreç şablonu oluşturur.
 * Güvenlik: JWT + İlan yönetimi izni (PERM_JOB_MANAGE)
 * 
 * API: POST /api/pipeline-templates/create
 * 
 * Body:
 * {
 *   "name": "Staj Alım Süreci",
 *   "description": "Stajyer adayları için standart süreç",  // Opsiyonel
 *   "stages": [
 *     { "name": "Başvuru", "color": "#2563eb", "type": "DEFAULT" },
 *     { "name": "Ön Görüşme", "color": "#475569" }
 *   ]
 * }
 * 
 * Mimar Notu: created_by alanı JWT'den otomatik alınır — dışarıdan gönderilmez.
 */

require_once __DIR__ . '/../common.php';

// İlan yönetimi izni gerekli — şablon oluşturmak pipeline yönetimi kapsamında
$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

// Girdi doğrulama
$valid = Validator::validate($input, [
    'name'        => 'required|max:150',
    'description' => 'max:1000'
]);

// stages zorunlu ve array olmalı — Validator JSON/array doğrulamasını desteklemiyorsa manuel kontrol
if (empty($input['stages']) || !is_array($input['stages'])) {
    Response::error('stages alanı zorunludur ve en az bir aşama içermelidir.', 400);
}

$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

$userId = $user['id'] ?? null;
if (!$userId) {
    Response::error('Kullanıcı kimliği doğrulanamadı.', 403);
}

try {
    $templateModel = new PipelineTemplate();
    $result = $templateModel->createTemplate([
        'company_id'  => $companyId,
        'name'        => $valid['name'],
        'description' => $valid['description'] ?? null,
        'stages'      => $input['stages'],
        'created_by'  => $userId
    ]);

    Response::success($result, 'Pipeline şablonu başarıyla oluşturuldu.', 201);

} catch (\InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400);
} catch (\Exception $e) {
    error_log("[KRİTİK_HATA] Pipeline şablon oluşturma başarısız: " . $e->getMessage());
    Response::error('Şablon oluşturulurken bir hata oluştu.', 500);
}
