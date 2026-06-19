<?php
/**
 * [API: STORAGE PROGRESS]
 * Amaç: Asenkron dosya yükleme durumunu sorgular.
 * Auth: Herhangi bir authenticated user (veya public? Güvenlik için auth şart)
 * Method: GET
 */
require_once __DIR__ . '/../common.php';

// 1. Auth kontrolü
// İleride public yapılabilir ama şimdilik auth şart
$user = requireAuth();

// 2. Parametre kontrolü (group_id + opsiyonel job_id fallback)
$groupId = trim((string) ($_GET['group_id'] ?? ''));
$jobIdParam = $_GET['job_id'] ?? null;
$jobId = (is_numeric($jobIdParam) && (int)$jobIdParam > 0) ? (int)$jobIdParam : null;

if ($groupId === '' && $jobId === null) {
    Response::error('group_id veya job_id parametresi gerekli.', 400);
}

// 3. StorageService ile durumu sor
$storage = new StorageService();
$progress = $storage->getTransferProgress($groupId, $jobId);

if ($progress['status'] === 'error') {
    Response::error($progress['message'], 500);
}

// 4. Yanıt dön
// Frontend'in kolay anlaması için basitleştirilmiş yanıt
Response::success($progress);
