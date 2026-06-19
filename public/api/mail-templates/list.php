<?php
/**
 * [MODÜL: COMPANY MAIL TEMPLATE LIST]
 * API: GET /api/mail-templates/list.php
 */

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_MAIL_TEMPLATES);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $user['context']['company_id'] ?? null;
if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

$model = new CompanyMailTemplate();
$templates = $model->getByCompanyId($companyId);

Response::success($templates);
