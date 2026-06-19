<?php
/**
 * [MODÜL: İLAN PIN]
 * Amaç: İlanı sabitlemek veya sabitlemeyi kaldırmak.
 * Method: POST
 * Body: { "job_id": "uuid", "pinned": true|false }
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
$jobId = $input['job_id'] ?? null;
$pinnedRaw = $input['pinned'] ?? null;
$pinContextRaw = $input['pin_context'] ?? 'PANEL';

if (!$jobId || !is_string($jobId)) {
    Response::error('job_id zorunludur.', 400);
}

$isPinned = null;
if (is_bool($pinnedRaw)) {
    $isPinned = $pinnedRaw;
} elseif ($pinnedRaw === 1 || $pinnedRaw === '1') {
    $isPinned = true;
} elseif ($pinnedRaw === 0 || $pinnedRaw === '0') {
    $isPinned = false;
}

if ($isPinned === null) {
    Response::error('pinned alanı true/false olmalıdır.', 400);
}

$pinContext = strtoupper(trim((string) $pinContextRaw));
if (!in_array($pinContext, ['PANEL', 'VITRIN'], true)) {
    Response::error('pin_context yalnızca PANEL veya VITRIN olabilir.', 400);
}

$jobModel = new Job();
$job = $jobModel->verifyOwnership($jobId, $companyId);
if (!$job) {
    Response::error('İlan bulunamadı veya yetkiniz yok.', 404);
}

try {
    $result = $jobModel->setPinState($jobId, $companyId, $isPinned, $user['id'] ?? null, $pinContext);
    Response::success($result, $isPinned ? 'İlan sabitlendi.' : 'İlan sabitlemesi kaldırıldı.');
} catch (Throwable $e) {
    Logger::error('[JOB_PIN] Hata: ' . $e->getMessage(), ['job_id' => $jobId, 'company_id' => $companyId]);
    Response::error('Pin işlemi sırasında bir hata oluştu.', 500);
}
