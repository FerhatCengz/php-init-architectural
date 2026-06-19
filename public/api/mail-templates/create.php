<?php
/**
 * [MODÜL: COMPANY MAIL TEMPLATE CREATE]
 * API: POST /api/mail-templates/create.php
 */

require_once __DIR__ . '/../common.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_TEAM_MANAGE);
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_MAIL_TEMPLATES);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$name = trim((string) ($input['name'] ?? ''));
$subject = trim((string) ($input['subject'] ?? ''));
$body = trim((string) ($input['body'] ?? ''));
$category = isset($input['category']) ? trim((string) $input['category']) : null;
$customTokens = $input['custom_tokens'] ?? [];
$isActive = array_key_exists('is_active', $input) ? (bool) $input['is_active'] : true;

if ($name === '') {
    Response::error('name alanı zorunludur.', 400);
}
if (mb_strlen($name) > 150) {
    Response::error('name en fazla 150 karakter olabilir.', 400);
}
if ($subject === '') {
    Response::error('subject alanı zorunludur.', 400);
}
if (mb_strlen($subject) > 255) {
    Response::error('subject en fazla 255 karakter olabilir.', 400);
}
if ($body === '') {
    Response::error('body alanı zorunludur.', 400);
}
if ($category !== null && mb_strlen($category) > 100) {
    Response::error('category en fazla 100 karakter olabilir.', 400);
}
if (!is_array($customTokens)) {
    Response::error('custom_tokens alanı bir dizi olmalıdır.', 400);
}

$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

$userId = $user['id'] ?? null;
if (!$userId) {
    Response::error('Kullanıcı bilgisi doğrulanamadı.', 403);
}

try {
    $model = new CompanyMailTemplate();
    $result = $model->createTemplate([
        'company_id' => $companyId,
        'name' => $name,
        'category' => $category === '' ? null : $category,
        'subject' => $subject,
        'body' => $body,
        'custom_tokens' => $customTokens,
        'is_active' => $isActive,
        'created_by' => $userId,
    ]);

    Response::success($result, 'Mail şablonu oluşturuldu.', 201);
} catch (\InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400);
} catch (\Throwable $e) {
    error_log('[MAIL_TEMPLATE_CREATE_ERROR] ' . $e->getMessage());
    Response::error('Şablon oluşturulurken bir hata oluştu.', 500);
}
