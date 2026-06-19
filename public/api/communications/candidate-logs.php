<?php
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/CandidateCommunication.php';

// Auth: Sadece yetkili şirket görebilir
$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);
$companyId = $user['context']['company_id'] ?? null;

if (!$companyId) {
    Response::error('Şirket yetkisi bulunamadı.', 403);
}

// Get Parameters
$candidateId = $_GET['candidate_id'] ?? null;
$jobId = $_GET['job_id'] ?? null;

if (empty($candidateId)) {
    Response::error('candidate_id parametresi zorunludur.', 400);
}

$commModel = new CandidateCommunication();

try {
    $logs = $commModel->getCandidateLogs($candidateId, $companyId, $jobId);
    
    Response::success([
        'candidate_id' => $candidateId,
        'job_id' => $jobId,
        'total' => count($logs),
        'logs' => $logs
    ], 'Aday iletişim geçmişi alındı');
} catch (\Exception $e) {
    Logger::error("[COMMUNICATIONS_FETCH_ERROR] " . $e->getMessage());
    Response::error('İletişim geçmişi alınırken bir hata oluştu.', 500);
}
