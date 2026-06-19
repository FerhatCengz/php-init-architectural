<?php
// public/api/applications/mail-recipients.php
// Toplu mail için hafif alıcı çözümleme endpoint'i.

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_APPLICATIONS);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$jobId = trim((string) ($_GET['job_id'] ?? ''));
if ($jobId === '') {
    Response::error('job_id parametresi gereklidir.', 400);
}

$companyId = $user['context']['company_id'] ?? null;
requireOwnership('job', $jobId, $companyId);

$db = DbConnection::getInstance()->getConnection();
$params = $_GET;
$limit = min(max((int) ($params['limit'] ?? 50000), 1), 50000);

$filtersC = FilterHelper::buildFilters($params, 'a', 'c', 'mail_c');
$filtersEC = FilterHelper::buildFilters($params, 'a', 'ec', 'mail_ec');
$bindings = array_merge([':job_id' => $jobId], $filtersC['bindings'], $filtersEC['bindings']);

$where = "a.job_id = :job_id";
if (!empty($filtersC['where']) || !empty($filtersEC['where'])) {
    $cWhere = $filtersC['where'] ?: '1=0';
    $ecWhere = $filtersEC['where'] ?: '1=0';
    $where .= " AND (({$cWhere}) OR ({$ecWhere}))";
}

if (!empty($params['pipeline_id'])) {
    $pipelineIds = is_array($params['pipeline_id'])
        ? $params['pipeline_id']
        : array_map('trim', explode(',', (string) $params['pipeline_id']));
    $pipelineIds = array_values(array_filter($pipelineIds));
    if (!empty($pipelineIds)) {
        $keys = [];
        foreach ($pipelineIds as $idx => $pipelineId) {
            $key = ":mail_pipeline_{$idx}";
            $bindings[$key] = $pipelineId;
            $keys[] = $key;
        }
        $where .= " AND a.pipeline_id IN (" . implode(',', $keys) . ")";
    }
}

$answerFilterRaw = $params['answer_filter'] ?? null;
if ($answerFilterRaw) {
    $answerFilters = json_decode($answerFilterRaw, true);
    if (is_array($answerFilters) && !empty($answerFilters)) {
        $grouped = [];
        foreach ($answerFilters as $filter) {
            if (empty($filter['question_id']) || !isset($filter['value'])) {
                continue;
            }
            $grouped[$filter['question_id']][] = $filter['value'];
        }

        $idx = 0;
        foreach ($grouped as $questionId => $values) {
            $qidKey = ":mail_af_qid_{$idx}";
            $bindings[$qidKey] = $questionId;
            $or = [];
            foreach ($values as $vIdx => $value) {
                $valKey = ":mail_af_val_{$idx}_{$vIdx}";
                $bindings[$valKey] = '%' . $value . '%';
                $or[] = "aa{$idx}.answer LIKE {$valKey}";
            }
            if (!empty($or)) {
                $where .= " AND EXISTS (
                    SELECT 1 FROM application_answers aa{$idx}
                    WHERE aa{$idx}.application_id = a.id
                      AND aa{$idx}.question_id = {$qidKey}
                      AND (" . implode(' OR ', $or) . ")
                )";
            }
            $idx++;
        }
    }
}

$commRepo = new CandidateCommunicationRepository($db);
$commRepo->appendChannelFilter(
    $where,
    $bindings,
    'COALESCE(a.candidate_id, a.external_candidate_id)',
    (string) $companyId,
    $jobId,
    $params['comm_channel'] ?? null,
    (string) ($params['comm_channel_mode'] ?? ''),
    'mail_recip'
);

// Bu endpoint liste ekranı için değil, mail için gereken minimum alanları döndürür.
$sql = "
    SELECT
        a.id AS application_id,
        COALESCE(c.id, ec.id) AS candidate_id,
        COALESCE(c.email, ec.email) AS email,
        COALESCE(c.first_name, ec.first_name) AS first_name,
        COALESCE(c.last_name, ec.last_name) AS last_name,
        COALESCE(c.phone, ec.phone) AS phone,
        CASE WHEN c.id IS NOT NULL THEN 'REGISTERED' ELSE 'EXTERNAL' END AS candidate_type
    FROM applications a
    LEFT JOIN candidates c ON a.candidate_id = c.id
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id
    WHERE {$where}
    ORDER BY a.created_at DESC
    LIMIT :limit
";

$stmt = $db->prepare($sql);
foreach ($bindings as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->execute();

$recipients = [];
$skippedNoEmail = 0;
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $email = trim((string) ($row['email'] ?? ''));
    if ($email === '') {
        $skippedNoEmail++;
        continue;
    }

    $firstName = (string) ($row['first_name'] ?? '');
    $lastName = (string) ($row['last_name'] ?? '');
    $fullName = trim($firstName . ' ' . $lastName);

    $recipients[] = [
        'id' => $row['candidate_id'],
        'email' => $email,
        'fullName' => $fullName,
        'type' => $row['candidate_type'],
        'variables' => [
            'candidate.firstName' => $firstName,
            'candidate.lastName' => $lastName,
            'candidate.fullName' => $fullName,
            'candidate.email' => $email,
            'candidate.phone' => (string) ($row['phone'] ?? ''),
        ],
    ];
}

Response::success([
    'recipients' => $recipients,
    'total' => count($recipients),
    'skipped_no_email_count' => $skippedNoEmail,
    'limit' => $limit,
]);
