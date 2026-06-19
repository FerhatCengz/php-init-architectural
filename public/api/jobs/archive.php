<?php
/**
 * [MODÜL: İLAN ARŞİV]
 * Amaç: Şirket kullanıcısının kendi ilanını arşive alması veya arşivden çıkarması.
 * Method: POST
 * Body: { "job_id": "uuid", "archived": true|false }
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE);
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_JOB);
$companyId = $user['context']['company_id'] ?? null;

if (!$companyId) {
    Response::error('Bu işlem için şirket hesabı gereklidir.', 403);
}

$input = getJsonInput();
$jobId = $input['job_id'] ?? null;
$archivedRaw = $input['archived'] ?? null;

if (!$jobId || !is_string($jobId)) {
    Response::error('job_id zorunludur.', 400);
}

$isArchived = null;
if (is_bool($archivedRaw)) {
    $isArchived = $archivedRaw;
} elseif ($archivedRaw === 1 || $archivedRaw === '1') {
    $isArchived = true;
} elseif ($archivedRaw === 0 || $archivedRaw === '0') {
    $isArchived = false;
}

if ($isArchived === null) {
    Response::error('archived alanı true/false olmalıdır.', 400);
}

$jobModel = new Job();

try {
    $result = $jobModel->setArchiveState($jobId, $companyId, $isArchived);
    Response::success($result, $isArchived ? 'İlan arşive alındı.' : 'İlan arşivden çıkarıldı.');
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 404);
} catch (Throwable $e) {
    Logger::error('[JOB_ARCHIVE] Hata: ' . $e->getMessage(), ['job_id' => $jobId, 'company_id' => $companyId]);
    Response::error('Arşiv işlemi sırasında bir hata oluştu.', 500);
}
