<?php
require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/CandidateCommunication.php';

// Auth & İzinler (Sadece şirket yetkilileri görebilmeli)
$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);
$companyId = $user['context']['company_id'] ?? null;

if (!$companyId) {
    Response::error('Şirket yetkisi bulunamadı.', 403);
}

// İşlem (POST İstediği)
$input = getJsonInput();

// Validasyon: Seçili adaylar, İlgili ilan ve Kontrol edilmek istenen Etiket
$valid = Validator::validate($input, [
    'candidate_ids' => 'required',
    'job_id' => 'required',
    'tag' => 'required'
]);

$candidateIds = $valid['candidate_ids'];
$jobId = $valid['job_id'];
$tag = strtoupper($valid['tag']);

if (!is_array($candidateIds)) {
    Response::error('candidate_ids bir dizi (array) olmalıdır.', 400);
}

if (empty($candidateIds)) {
    Response::success(['already_tagged_candidates' => []], 'Kontrol edilecek aday yok');
}

$commModel = new CandidateCommunication();

try {
    $alreadyTagged = $commModel->getCandidatesWithTag($candidateIds, $jobId, $tag, $companyId);
    
    Response::success([
        'tag' => $tag,
        'job_id' => $jobId,
        'total_checked' => count($candidateIds),
        'already_tagged_count' => count($alreadyTagged),
        'already_tagged_candidates' => $alreadyTagged
    ], 'Etiket kontrolü başarılı');
} catch (\Exception $e) {
    Logger::error("[COMMUNICATIONS_BULK_CHECK_ERROR] " . $e->getMessage());
    Response::error('Aday etiketleri kontrol edilirken sunucu hatası oluştu.', 500);
}
