<?php
/**
 * [API: MAIL TEKRAR GÖNDERİM KONTROLÜ]
 * POST /api/mail/check-duplicates
 *
 * Aynı aday + aynı ilan + aynı kanal + aynı tag için daha önce mail kaydı var mı
 * kontrol eder. Gönderimi engellemez; frontend kullanıcı onayı ister.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$userData = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_MAIL_SEND);
$companyId = $userData['context']['company_id'] ?? null;

if (!$companyId) {
    Response::error('Şirket bilgisi bulunamadı.', 403);
}

$input = getJsonInput();
$jobId = trim((string) ($input['job_id'] ?? ''));
$tag = strtoupper(trim((string) ($input['tag'] ?? '')));
$recipients = $input['recipients'] ?? ($input['to'] ?? []);

if ($jobId === '' || $tag === '') {
    Response::error('job_id ve tag zorunludur.', 422);
}

if (!is_array($recipients)) {
    Response::error('Alıcı listesi geçersiz.', 422);
}

requireOwnership('job', $jobId, $companyId);

$candidateIds = [];
foreach ($recipients as $recipient) {
    if (!is_array($recipient)) {
        continue;
    }

    $candidateId = $recipient['id']
        ?? $recipient['candidate_id']
        ?? $recipient['candidateId']
        ?? $recipient['external_candidate_id']
        ?? $recipient['externalCandidateId']
        ?? null;

    $candidateId = trim((string) $candidateId);
    if ($candidateId !== '') {
        $candidateIds[] = $candidateId;
    }
}

$candidateIds = array_values(array_unique($candidateIds));
if (empty($candidateIds)) {
    Response::success([
        'success' => true,
        'total_checked' => 0,
        'duplicate_count' => 0,
        'duplicate_candidate_ids' => [],
    ]);
}

$db = DbConnection::getInstance()->getConnection();
$duplicateIds = [];

// Büyük seçimlerde tek dev IN listesi üretmeyelim; küçük chunk DB ve PHP tarafını rahat tutar.
foreach (array_chunk($candidateIds, 500) as $chunk) {
    $placeholders = [];
    $params = [
        ':company_id' => $companyId,
        ':job_id' => $jobId,
        ':tag' => $tag,
    ];

    foreach ($chunk as $index => $candidateId) {
        $key = ':candidate_' . $index;
        $placeholders[] = $key;
        $params[$key] = $candidateId;
    }

    $stmt = $db->prepare('
        SELECT DISTINCT candidate_id
        FROM candidate_communications
        WHERE company_id = :company_id
          AND job_id = :job_id
          AND channel = "EMAIL"
          AND tag = :tag
          AND candidate_id IN (' . implode(',', $placeholders) . ')
    ');
    $stmt->execute($params);

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $candidateId) {
        $duplicateIds[] = $candidateId;
    }
}

$duplicateIds = array_values(array_unique($duplicateIds));

Response::success([
    'success' => true,
    'total_checked' => count($candidateIds),
    'duplicate_count' => count($duplicateIds),
    'duplicate_candidate_ids' => $duplicateIds,
]);
