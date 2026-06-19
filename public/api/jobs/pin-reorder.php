<?php
/**
 * [MODÜL: İLAN PIN SIRALAMA]
 * Amaç: Pinli ilanların kendi iç sırasını güncellemek.
 * Method: POST
 * Body: { "job_ids": ["uuid-1", "uuid-2", ...] }
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_PIN_MANAGE);
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_JOB);
$companyId = $user['context']['company_id'] ?? null;

if (!$companyId) {
    Response::error('Bu işlem için şirket hesabı gereklidir.', 403);
}

$input = getJsonInput();
$jobIds = $input['job_ids'] ?? null;
$pinContextRaw = $input['pin_context'] ?? 'PANEL';

if (!is_array($jobIds) || empty($jobIds)) {
    Response::error('"job_ids" alanı boş olmayan dizi olmalıdır.', 400);
}

foreach ($jobIds as $jobId) {
    if (!is_string($jobId) || trim($jobId) === '') {
        Response::error('job_ids içindeki tüm değerler geçerli metin olmalıdır.', 400);
    }
}

$pinContext = strtoupper(trim((string) $pinContextRaw));
if (!in_array($pinContext, ['PANEL', 'VITRIN'], true)) {
    Response::error('pin_context yalnızca PANEL veya VITRIN olabilir.', 400);
}

$jobModel = new Job();
$success = $jobModel->batchUpdatePinOrder($jobIds, $companyId, $pinContext);

if (!$success) {
    Response::error('Pin sıralaması güncellenemedi. Listeyi yenileyip tekrar deneyin.', 400);
}

Response::success(null, 'Pinli ilan sırası güncellendi.');
