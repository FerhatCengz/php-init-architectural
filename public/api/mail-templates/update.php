<?php
/**
 * [MODÜL: COMPANY MAIL TEMPLATE UPDATE]
 * API: POST /api/mail-templates/update.php?id=UUID
 */

require_once __DIR__ . '/../common.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_TEAM_MANAGE);
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_MAIL_TEMPLATES);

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
    Response::error('Kullanıcı bilgisi doğrulanamadı.', 403);
}

$input = getJsonInput();

$model = new CompanyMailTemplate();
$existing = $model->verifyOwnership($templateId, $companyId);
if (!$existing) {
    Response::error('Şablon bulunamadı veya bu şirkete ait değil.', 404);
}

$updateData = [];

if (array_key_exists('name', $input)) {
    $name = trim((string) $input['name']);
    if ($name === '') {
        Response::error('name alanı boş olamaz.', 400);
    }
    if (mb_strlen($name) > 150) {
        Response::error('name en fazla 150 karakter olabilir.', 400);
    }
    $updateData['name'] = $name;
}

if (array_key_exists('category', $input)) {
    $category = $input['category'];
    if ($category === null) {
        $updateData['category'] = null;
    } else {
        $cleanCategory = trim((string) $category);
        if (mb_strlen($cleanCategory) > 100) {
            Response::error('category en fazla 100 karakter olabilir.', 400);
        }
        $updateData['category'] = $cleanCategory === '' ? null : $cleanCategory;
    }
}

if (array_key_exists('subject', $input)) {
    $subject = trim((string) $input['subject']);
    if ($subject === '') {
        Response::error('subject alanı boş olamaz.', 400);
    }
    if (mb_strlen($subject) > 255) {
        Response::error('subject en fazla 255 karakter olabilir.', 400);
    }
    $updateData['subject'] = $subject;
}

if (array_key_exists('body', $input)) {
    $body = trim((string) $input['body']);
    if ($body === '') {
        Response::error('body alanı boş olamaz.', 400);
    }
    $updateData['body'] = $body;
}

if (array_key_exists('custom_tokens', $input)) {
    if (!is_array($input['custom_tokens'])) {
        Response::error('custom_tokens alanı bir dizi olmalıdır.', 400);
    }
    $updateData['custom_tokens'] = $input['custom_tokens'];
}

if (array_key_exists('is_active', $input)) {
    $updateData['is_active'] = (bool) $input['is_active'];
}

if (empty($updateData)) {
    Response::error('Güncellenecek alan belirtilmedi.', 400);
}

try {
    $model->updateTemplate($templateId, $updateData, $userId);
    Response::success(['id' => $templateId], 'Mail şablonu güncellendi.');
} catch (\InvalidArgumentException $e) {
    Response::error($e->getMessage(), 400);
} catch (\Throwable $e) {
    error_log('[MAIL_TEMPLATE_UPDATE_ERROR] ' . $e->getMessage());
    Response::error('Şablon güncellenirken bir hata oluştu.', 500);
}
