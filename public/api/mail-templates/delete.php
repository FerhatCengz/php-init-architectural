<?php
/**
 * [MODÜL: COMPANY MAIL TEMPLATE DELETE]
 * API: POST /api/mail-templates/delete.php?id=UUID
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

$model = new CompanyMailTemplate();
$existing = $model->verifyOwnership($templateId, $companyId);
if (!$existing) {
    Response::error('Şablon bulunamadı veya bu şirkete ait değil.', 404);
}

try {
    $model->deleteTemplate($templateId);
    Response::success([], 'Mail şablonu silindi.');
} catch (\Throwable $e) {
    error_log('[MAIL_TEMPLATE_DELETE_ERROR] ' . $e->getMessage());
    Response::error('Şablon silinirken bir hata oluştu.', 500);
}
