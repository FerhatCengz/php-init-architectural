<?php
/**
 * [MODÜL: BAŞVURU OLUŞTURMA]
 * Amaç: Aday iş ilanına başvuru yapar.
 * Güvenlik: Public endpoint (aday girişi opsiyonel)
 * 
 * Mühendislik Notu: pipeline_id verilmezse ilanın varsayılan pipeline'ı bulunur.
 */

require_once __DIR__ . '/../common.php';
require_once __DIR__ . '/../../models/Candidate.php';
require_once __DIR__ . '/../../services/ProfileCompletenessService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Sadece POST metoduna izin verilir.', 405);
}

// 1. JWT Yetkilendirme Kontrolü
$user = requireAuth();

if (!isset($user['scope']) || $user['scope'] !== 'candidate') {
    Response::error('İş başvurusunda bulunmak için Aday olarak giriş yapmalısınız.', 403);
}

// 2. Adayın kimliği (Dışarıdan request üzerinden alınan id yerine token üzerinden alınan id'ye güven)
$candidateId = $user['id'];
$input = getJsonInput();

$valid = Validator::validate($input, [
    'job_id' => 'required'
]);
$valid['candidate_id'] = $candidateId; // SQL kaydı için injection
$jobId = $valid['job_id'];

// 3. İlan doğrulaması (Gerçekten böyle bir ilan var mı?)
$jobModel = new Job();
$job = $jobModel->entity_readById($jobId);

if (!$job) {
    Response::error('Başvurmak istediğiniz iş ilanı bulunamadı veya sistemden kaldırılmış olabilir.', 404);
}

// 4. Profil Doluluk Oranı Barajı (%75 Kuralı)
$candidateModel = new Candidate();
$candidateProfile = $candidateModel->getProfileById($candidateId);

$completenessService = new ProfileCompletenessService();
$completenessInfo = $completenessService->calculate($candidateProfile);

if (!$completenessInfo['is_eligible']) {
    // 403 ile eksik alanları geriye dön
    Response::error([
        'status' => 'error',
        'code' => 403,
        'message' => 'Eksik profil bilgisi mevcut. ilana başvuru yapmak için profiliniz 75% dolu olması gerekiyor.',
        'missing_fields' => $completenessInfo['missing_fields']
    ], 403);
}

// 5. Mükerrer Başvuru ve İlan Doğrulama Eklentisi
require_once __DIR__ . '/../../models/Application.php';
$model = new Application();

if ($model->hasApplication($jobId, $candidateId, null)) {
     Response::error('Bu ilana zaten bir başvurunuz bulunmaktadır.', 409);
}

// Pipeline ID: Verilmediyse varsayılan pipeline'ı bul (SQL model katmanında)
$pipelineId = $input['pipeline_id'] ?? null;

if (!$pipelineId) {
    $pipelineId = $model->findDefaultPipeline($valid['job_id']);
    if (!$pipelineId) {
        Response::error('Bu ilan için varsayılan süreç aşaması bulunamadı.', 500);
    }
}

// Başvuru verisini hazırla
$valid['pipeline_id'] = $pipelineId;
if (isset($input['cover_letter'])) {
    $valid['cover_letter'] = $input['cover_letter'];
}

// 6. Soru Validasyonu (Zorunlu Soruların Kontrolü)
require_once __DIR__ . '/../../models/JobQuestion.php';
$questionModel = new JobQuestion();
$jobQuestions = $questionModel->getByJobId($jobId);

$requiredQuestions = array_filter($jobQuestions, fn($q) => $q['is_required']);
$providedAnswers = $input['answers'] ?? []; // [{question_id: 'x', answer: 'y'}]
$providedQuestionIds = array_column($providedAnswers, 'question_id');

$isMissingRequired = false;
foreach ($requiredQuestions as $reqQ) {
    if (!in_array($reqQ['id'], $providedQuestionIds)) {
        $isMissingRequired = true;
        break;
    }
}

// Zorunlu bir soru eksikse (veya hiç submit edilmemiş bir form varsa)
// Tüm soruları (opsiyonel dahil) Frontend form renderı için geri dönüyoruz.
if ($isMissingRequired) {
    $formattedQuestions = [];
    foreach ($jobQuestions as $q) {
        $formattedQuestions[] = [
            'id' => $q['id'],
            'text' => $q['text'],
            'type' => $q['type'],
            'options' => is_string($q['options']) ? json_decode($q['options'], true) : $q['options'],
            'is_required' => (bool)$q['is_required']
        ];
    }

    Response::error([
        'status' => 'error',
        'code' => 422,
        'message' => 'Lütfen ilandaki tüm zorunlu ön eleme sorularını yanıtlayın.',
        'questions' => $formattedQuestions
    ], 422);
}

// 6.5 Sözleşme Kabul Kontrolü
// Mühendislik Notu: Şirketin aktif 'job' veya 'both' tipli sözleşmeleri sorgulanır.
// Zorunlu sözleşmelerden herhangi biri accepted_contracts[] içinde yoksa 422 döner.
require_once __DIR__ . '/../../models/CompanyContract.php';
require_once __DIR__ . '/../../models/ContractAcceptance.php';

$contractModel = new CompanyContract();
$companyContracts = $contractModel->getActiveByCompanyId($job['company_id'], 'job');
$requiredContracts = array_filter($companyContracts, fn($c) => (bool) $c['is_required']);
$acceptedContractIds = $input['accepted_contracts'] ?? []; // ['uuid1', 'uuid2']

if (!empty($requiredContracts)) {
    $requiredIds = array_column($requiredContracts, 'id');
    $missingContracts = array_diff($requiredIds, $acceptedContractIds);

    if (!empty($missingContracts)) {
        // Eksik sözleşmeleri frontend'e bildir
        $missingDetails = array_values(array_filter($requiredContracts, fn($c) => in_array($c['id'], $missingContracts)));
        Response::error([
            'status'   => 'error',
            'code'     => 422,
            'message'  => 'Başvuru yapabilmek için tüm zorunlu sözleşmeleri kabul etmeniz gerekmektedir.',
            'contracts' => $missingDetails
        ], 422);
    }

    // Güvenlik: Gönderilen ID'lerin gerçekten bu şirkete ait olduğunu doğrula
    $validContracts = $contractModel->getByIds($acceptedContractIds, $job['company_id']);
    if (count($validContracts) !== count($acceptedContractIds)) {
        Response::error('Geçersiz sözleşme ID tespit edildi.', 400);
    }
}

// Scoring Service Integration
require_once __DIR__ . '/../../services/ScoringService.php';

$autoScore = 0;
if (!empty($valid['candidate_id'])) {
    $scoringService = new ScoringService();
    $autoScore = $scoringService->calculateScore($valid['job_id'], $valid['candidate_id']);
}

$valid['auto_score'] = $autoScore;

// 7. Transaction ve Atomic Kayıt İşlemi
require_once __DIR__ . '/../../models/ApplicationAnswer.php';
$answerModel = new ApplicationAnswer();

try {
    $db = $model->getConnection();
    $db->beginTransaction();

    $id = $model->entity_create($valid);
    if (!$id) {
        throw new Exception('Başvuru oluşturulamadı.');
    }

    // Performans: Liste ekranlarında COUNT(*) çalıştırmamak için denormalize sayaç atomik artırılır.
    $counterStmt = $db->prepare("UPDATE jobs SET application_count = application_count + 1 WHERE id = :job_id");
    $counterStmt->bindValue(':job_id', $jobId);
    $counterStmt->execute();

    if (!empty($providedAnswers)) {
        $answerInsertStatus = $answerModel->bulkInsertAnswers($id, $providedAnswers);
        if (!$answerInsertStatus) {
            throw new Exception('Ön eleme yanıtları kaydedilemedi.');
        }
    }

    // Sözleşme kabul kayıtlarını yaz (Hukuki kanıt)
    if (!empty($acceptedContractIds)) {
        $acceptanceModel = new ContractAcceptance();
        $ipAddress = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

        $acceptResult = $acceptanceModel->bulkAccept(
            $acceptedContractIds,
            $candidateId,
            'internal',
            $id,      // application_id
            null,     // registration_id (ilan başvurusu, etkinlik değil)
            $ipAddress,
            $userAgent
        );

        if (!$acceptResult) {
            throw new Exception('Sözleşme kabul kayıtları oluşturulamadı.');
        }
    }

    $db->commit();
    
    Response::success([
        'id' => $id,
        'pipeline_id' => $valid['pipeline_id'],
        'auto_score' => $autoScore
    ], 'Başvurunuz alındı.', 201);
}
catch (Exception $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    if (strpos($e->getMessage(), 'Duplicate entry') !== false) {
        Response::error('Bu ilana zaten başvurunuz var.', 409);
    }
    Response::error($e->getMessage(), 500);
}
