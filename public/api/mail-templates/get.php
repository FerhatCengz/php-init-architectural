<?php
/**
 * [MODÜL: COMPANY MAIL TEMPLATE DETAIL]
 * API: GET /api/mail-templates/get.php?id=UUID
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_MAIL_TEMPLATES);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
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
$template = $model->getById($templateId, $companyId);

if (!$template) {
    Response::error('Şablon bulunamadı veya bu şirkete ait değil.', 404);
}

Response::success($template);
