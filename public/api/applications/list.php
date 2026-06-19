<?php
// public/api/applications/list.php
// Başvuru Listesi (Başvurular Tab'ı için)

require_once __DIR__ . '/../common.php';

$user = requireAuth();
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_APPLICATIONS);

$start = microtime(true);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$jobId = $_GET['job_id'] ?? null;
if (!$jobId) {
    Response::error('job_id parametresi gereklidir.', 400);
}

requireOwnership('job', $jobId, $user['context']['company_id']);

$db = DbConnection::getInstance()->getConnection();

$params = $_GET;
$limit = isset($params['limit']) ? (int) $params['limit'] : 20;
$offset = isset($params['offset']) ? (int) $params['offset'] : 0;
$search = $params['q'] ?? null;
$pipelineId = $params['pipeline_id'] ?? null;
$rating = $params['rating'] ?? null;
$sort = $params['sort'] ?? 'auto_score';
$dir = strtoupper($params['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

// Advanced Filters
$dateMin = $params['date_min'] ?? null;
$dateMax = $params['date_max'] ?? null;
$scoreMin = $params['score_min'] ?? null;
$scoreMax = $params['score_max'] ?? null;
$universities = isset($params['university']) ? (is_array($params['university']) ? $params['university'] : explode(',', $params['university'])) : null;
$departments = isset($params['department']) ? (is_array($params['department']) ? $params['department'] : explode(',', $params['department'])) : null;
$gradYearMin = $params['grad_year_min'] ?? null;
$gradYearMax = $params['grad_year_max'] ?? null;
$gender = $params['gender'] ?? null;

// Dynamic WHERE
$where = ["a.job_id = :job_id"];
$bindings = [':job_id' => $jobId];

// Optimized Filter Building for Dual Tables
$filtersC = FilterHelper::buildFilters($params, 'a', 'c', 'c');
$filtersEC = FilterHelper::buildFilters($params, 'a', 'ec', 'ec');

// Combine bindings (values are identical for same params, so merge is safe)
$bindings = array_merge($bindings, $filtersC['bindings'], $filtersEC['bindings']);

// Combine WHERE clauses: (FiltersForC OR FiltersForEC)
// This strictly works because App is either C or EC.
// If App is C: (True AND MatchesC) OR (True AND MatchesAppButECisNull_SoFalse) -> MatchesC
// Logic: (AppFilters AND CandFilters) OR (AppFilters AND ExtCandFilters)
// Factor out AppFilters? FilterHelper mixes them.
// Let's rely on the property: (A AND B) OR (A AND C) <=> A AND (B OR C)
// Since FilterHelper returns "A AND B", using OR between results is correct.

// =============================================================================
// ÖN ELEME CEVAP FİLTRESİ (EXISTS Subquery — CPU Dostu, Short-Circuit)
// =============================================================================
// Mimar Notu: answer_filter parametresi JSON encode edilmiş bir dizi bekler:
// [{"question_id":"UUID","value":"Evet"}, {"question_id":"UUID2","value":"Hayır"}]
// Her elemanı AND mantığıyla birleştirir: Soru1=X VE Soru2=Y olan adayları getirir.

$answerFilterSql = "";
$answerFilterRaw = $params['answer_filter'] ?? null;
if ($answerFilterRaw) {
    $answerFilters = json_decode($answerFilterRaw, true);
    if (is_array($answerFilters) && !empty($answerFilters)) {
        // Aynı soru için çoklu cevap seçildiyse (OR mantığı) gruplayalım
        $groupedFilters = [];
        foreach ($answerFilters as $af) {
            if (empty($af['question_id']) || !isset($af['value'])) continue;
            $groupedFilters[$af['question_id']][] = $af['value'];
        }

        $afIndex = 0;
        foreach ($groupedFilters as $qid => $values) {
            $qidKey = ":af_qid_{$afIndex}";
            $bindings[$qidKey] = $qid;
            
            // Aynı soruya ait tüm seçilen değerleri OR ile bağla
            $orConditions = [];
            foreach ($values as $vIdx => $val) {
                $valKey = ":af_val_{$afIndex}_{$vIdx}";
                $orConditions[] = "aa{$afIndex}.answer LIKE {$valKey}";
                $bindings[$valKey] = '%' . $val . '%';
            }
            $orSql = implode(' OR ', $orConditions);
            
            // EXISTS: ilk eşleşmede döner, tüm tabloyu taramaz (performans avantajı)
            $answerFilterSql .= " AND EXISTS (
                SELECT 1 FROM application_answers aa{$afIndex}
                WHERE aa{$afIndex}.application_id = a.id
                  AND aa{$afIndex}.question_id = {$qidKey}
                  AND ({$orSql})
            )";
            
            $afIndex++;
        }
    }
}

$complexWhere = "";
if (!empty($filtersC['where']) || !empty($filtersEC['where'])) {
    $cWhere = $filtersC['where'] ?: '1=0'; // Fallback if empty, though unlikely with job_id
    $ecWhere = $filtersEC['where'] ?: '1=0';
    $complexWhere = "AND (({$cWhere}) OR ({$ecWhere}))";
}

// Ön eleme cevap filtresini ek AND koşulu olarak birleştir
$complexWhere .= $answerFilterSql;

// =============================================================================
// BİLDİRİM KANALI FİLTRESİ (comm_channel[], comm_channel_mode)
// =============================================================================
// Mimar Notu: EXISTS subquery kullanılır — INNER JOIN'e göre daha hafif ve
// duplicate satır üretmez. İletişim kaydı başvuru sahibinin efektif aday ID'si
// üzerinden tutulur; registered ve external adaylar aynı sorgu kuralını kullanır.
// company_id: requireOwnership zaten doğruladı, user context'ten güvenle alınır.

$commRepo = new CandidateCommunicationRepository($db);
$commRepo->appendChannelFilter(
    $complexWhere,
    $bindings,
    'COALESCE(a.candidate_id, a.external_candidate_id)',
    $user['context']['company_id'],
    $jobId,
    $params['comm_channel'] ?? null,
    (string) ($params['comm_channel_mode'] ?? ''),
    'list'
);

// Whitelist for ORDER BY
$allowedSorts = ['created_at', 'rating', 'first_name', 'last_name', 'auto_score'];
$sortColumn = in_array($sort, $allowedSorts) ? $sort : 'auto_score';
// For Coalesced columns (first_name, last_name), use alias (empty prefix). 
// For Application columns, use 'a.'.
$orderPrefix = in_array($sort, ['first_name', 'last_name']) ? '' : 'a.';


// Total Count Query
$countSql = "
    SELECT COUNT(*) 
    FROM applications a 
    LEFT JOIN candidates c ON a.candidate_id = c.id 
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id 
    WHERE a.job_id = :job_id {$complexWhere}
";
$stmt = $db->prepare($countSql);
foreach ($bindings as $k => $v)
    $stmt->bindValue($k, $v);
$stmt->execute();
$total = (int) $stmt->fetchColumn();

// Main Query
// COALESCE fields to normalize C/EC data
$sql = "
    SELECT 
        a.id as application_id,
        a.rating,
        a.auto_score,
        a.is_favorite,
        a.is_viewed,
        a.cover_letter,
        a.created_at as applied_at,
        
        (SELECT COUNT(id) FROM candidate_notes cn WHERE cn.candidate_id = COALESCE(a.candidate_id, a.external_candidate_id) AND cn.deleted_at IS NULL) as notes_count,
        
        COALESCE(c.id, ec.id) as candidate_id,
        COALESCE(c.first_name, ec.first_name) as first_name,
        COALESCE(c.last_name, ec.last_name) as last_name,
        COALESCE(c.email, ec.email) as email,
        COALESCE(c.phone, ec.phone) as phone,
        COALESCE(c.university, ec.university) as university,
        COALESCE(c.department, ec.department) as department,
        COALESCE(c.grade, ec.grade) as grade,
        COALESCE(c.graduation_year, NULL) as graduation_year, -- EC has no grad year usually?
        COALESCE(c.gender, ec.gender) as gender,
        
        CASE 
            WHEN c.id IS NOT NULL THEN 'REGISTERED' 
            ELSE 'EXTERNAL' 
        END as candidate_type,
        
        CASE 
            WHEN c.id IS NOT NULL THEN NULL 
            ELSE ec.source_label 
        END as source_label,

        p.id as pipeline_id,
        p.name as pipeline_name,
        p.color as pipeline_color,
        p.type as pipeline_type
    FROM applications a
    LEFT JOIN candidates c ON a.candidate_id = c.id
    LEFT JOIN external_candidates ec ON a.external_candidate_id = ec.id
    JOIN pipelines p ON a.pipeline_id = p.id
    WHERE a.job_id = :job_id {$complexWhere}
    ORDER BY {$orderPrefix}{$sortColumn} {$dir}
    LIMIT :limit OFFSET :offset
";

$stmt = $db->prepare($sql);
foreach ($bindings as $k => $v)
    $stmt->bindValue($k, $v);
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$duration = microtime(true) - $start;
error_log("Query Duration: " . $duration . " seconds");
$applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Eager Loading: Fetch details (socials, avatar, resume) for Registered Candidates
$registeredCandidateIds = [];
foreach ($applications as $app) {
    if ($app['candidate_type'] === 'REGISTERED') {
        $registeredCandidateIds[] = $app['candidate_id'];
    }
}

$candidateDetails = [];
if (!empty($registeredCandidateIds)) {
    // Unique IDs only
    $registeredCandidateIds = array_unique($registeredCandidateIds);
    if (!empty($registeredCandidateIds)) { // Check again after unique
        $placeholders = implode(',', array_fill(0, count($registeredCandidateIds), '?'));
        $detailSql = "SELECT id, avatar_url, resume_url, socials FROM candidates WHERE id IN ($placeholders)";
        $stmtDetails = $db->prepare($detailSql);
        $stmtDetails->execute(array_values($registeredCandidateIds));
        $rows = $stmtDetails->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $candidateDetails[$row['id']] = $row;
        }
    }
}

// Merge details and decode JSON
foreach ($applications as &$app) {
    // Default values
    $app['avatar_url'] = null;
    $app['resume_url'] = null;
    $app['socials'] = null;

    if ($app['candidate_type'] === 'REGISTERED' && isset($candidateDetails[$app['candidate_id']])) {
        $details = $candidateDetails[$app['candidate_id']];
        $app['avatar_url'] = $details['avatar_url'];
        $app['resume_url'] = $details['resume_url'];
        $app['socials'] = $details['socials'];
    }

    if ($app['socials']) {
        $app['socials'] = json_decode($app['socials'], true);
    }

    // Pipeline object
    $app['pipeline'] = [
        'id' => $app['pipeline_id'],
        'name' => $app['pipeline_name'],
        'color' => $app['pipeline_color'],
        'type' => $app['pipeline_type']
    ];
    unset($app['pipeline_id'], $app['pipeline_name'], $app['pipeline_color'], $app['pipeline_type']);
}
unset($app); // KRİTİK FİX: PHP Referans Bug'ını önlemek için referans temizliği

// -----------------------------------------------------------------------------
// ADAY GEÇMİŞİ (Application History)
// -----------------------------------------------------------------------------
// Adayın AYNI ŞİRKET İÇİNDEKİ diğer başvurularını getirir.
// N+1 sorunu olmaması için "Batch Fetch" yöntemi kullanılır.

// 1. Şirket ID'sini al (Job üzerinden)
$companyId = null;
if ($jobId) {
    $stmt = $db->prepare("SELECT company_id FROM jobs WHERE id = :job_id");
    $stmt->execute([':job_id' => $jobId]);
    $companyId = $stmt->fetchColumn();
}

if ($companyId && !empty($applications)) {
    // 2. Aday ID'lerini topla
    $candidateIds = [];
    $externalCandidateIds = [];

    foreach ($applications as $app) {
        if ($app['candidate_type'] === 'REGISTERED') {
            $candidateIds[] = $app['candidate_id'];
        } else {
            $externalCandidateIds[] = $app['candidate_id'];
        }
    }

    $candidateIds = array_unique($candidateIds);
    $externalCandidateIds = array_unique($externalCandidateIds);

    // 3. Geçmiş Başvuruları Çek (Tek Sorgu)
    $historyMap = []; // [ 'candidate_id' => [app1, app2...], 'ext_id' => [app1...] ]

    if (!empty($candidateIds) || !empty($externalCandidateIds)) {
        $historySql = "
            SELECT 
                a.id as application_id,
                a.created_at,
                a.candidate_id,
                a.external_candidate_id,
                j.title as job_title,
                p.name as pipeline_name,
                p.color as pipeline_color
            FROM applications a
            JOIN jobs j ON a.job_id = j.id
            JOIN pipelines p ON a.pipeline_id = p.id
            WHERE j.company_id = :company_id
            AND a.job_id != :current_job_id -- Şu anki ilanı listede tekrar gösterme
            AND (
                " . (!empty($candidateIds) ? "a.candidate_id IN (" . implode(',', array_fill(0, count($candidateIds), '?')) . ")" : "1=0") . "
                OR 
                " . (!empty($externalCandidateIds) ? "a.external_candidate_id IN (" . implode(',', array_fill(0, count($externalCandidateIds), '?')) . ")" : "1=0") . "
            )
            ORDER BY a.created_at DESC
        ";

        $params = [':company_id' => $companyId, ':current_job_id' => $jobId];
        // Parametreleri birleştir: [company, job, ...candIds, ...extIds]
        if (!empty($candidateIds)) {
            $params = array_merge($params, array_values($candidateIds));
        }
        if (!empty($externalCandidateIds)) {
            $params = array_merge($params, array_values($externalCandidateIds));
        }

        // Keys'i kaldır, PDO array_values bekler (fakat biz named params + positional karıştırdık, bu PHP PDO'da sorun olabilir)
        // Düzeltme: Hepsini positional yapalım ya da named params kullanalım.
        // Hepsini ? positional yapalım en temizi.

        $historySql = "
            SELECT 
                a.id as application_id,
                a.created_at,
                a.candidate_id,
                a.external_candidate_id,
                j.title as job_title,
                p.name as pipeline_name,
                p.color as pipeline_color
            FROM applications a
            JOIN jobs j ON a.job_id = j.id
            JOIN pipelines p ON a.pipeline_id = p.id
            WHERE j.company_id = ?
            AND a.job_id != ?
            AND (
                " . (!empty($candidateIds) ? "a.candidate_id IN (" . implode(',', array_fill(0, count($candidateIds), '?')) . ")" : "1=0") . "
                OR 
                " . (!empty($externalCandidateIds) ? "a.external_candidate_id IN (" . implode(',', array_fill(0, count($externalCandidateIds), '?')) . ")" : "1=0") . "
            )
            ORDER BY a.created_at DESC
        ";

        $pdoParams = [$companyId, $jobId];
        if (!empty($candidateIds)) {
            $pdoParams = array_merge($pdoParams, array_values($candidateIds));
        }
        if (!empty($externalCandidateIds)) {
            $pdoParams = array_merge($pdoParams, array_values($externalCandidateIds));
        }

        $stmtHistory = $db->prepare($historySql);
        $stmtHistory->execute($pdoParams);
        $historyRows = $stmtHistory->fetchAll(PDO::FETCH_ASSOC);

        // 4. Sonuçları Grupla
        foreach ($historyRows as $row) {
            $key = $row['candidate_id'] ? 'c:' . $row['candidate_id'] : 'e:' . $row['external_candidate_id'];
            if (!isset($historyMap[$key])) {
                $historyMap[$key] = [];
            }
            $historyMap[$key][] = [
                'id' => $row['application_id'],
                'job_title' => $row['job_title'],
                'pipeline_name' => $row['pipeline_name'],
                'pipeline_color' => $row['pipeline_color'],
                'created_at' => $row['created_at']
            ];
        }
    }

    // 5. Ana Listeye Ekle
    foreach ($applications as &$app) {
        $key = ($app['candidate_type'] === 'REGISTERED') ? 'c:' . $app['candidate_id'] : 'e:' . $app['candidate_id'];
        $app['history'] = $historyMap[$key] ?? [];
    }
    unset($app);
} else {
    // Veri yoksa veya hata varsa boş array dön
    foreach ($applications as &$app) {
        $app['history'] = [];
    }
    unset($app);
}

// =============================================================================
// ÖN ELEME CEVAPLARI — EAGER LOADING (Batch Fetch — N+1 Engeli)
// =============================================================================
// Mimar Notu: Cevaplar, yalnızca başvuru listesindeki application_id'ler ile
// tek bir SQL sorgusunda çekilip HashMap'e dönüştürülür (CPU/RAM dostu).

if (!empty($applications)) {
    $appIds = array_column($applications, 'application_id');
    $appIds = array_unique($appIds);

    if (!empty($appIds)) {
        $placeholders = implode(',', array_fill(0, count($appIds), '?'));
        $answerSql = "
            SELECT 
                aa.application_id,
                aa.question_id,
                jq.text as question_text,
                jq.type as question_type,
                aa.answer
            FROM application_answers aa
            JOIN job_questions jq ON aa.question_id = jq.id
            WHERE aa.application_id IN ({$placeholders})
            ORDER BY jq.order_index ASC
        ";
        $stmtAnswers = $db->prepare($answerSql);
        $stmtAnswers->execute(array_values($appIds));
        $answerRows = $stmtAnswers->fetchAll(PDO::FETCH_ASSOC);

        // HashMap: application_id => answers[]
        $answerMap = [];
        foreach ($answerRows as $row) {
            $answerMap[$row['application_id']][] = [
                'question_id' => $row['question_id'],
                'question_text' => $row['question_text'],
                'question_type' => $row['question_type'],
                'answer' => $row['answer']
            ];
        }

        // Ana listeye ekle
        foreach ($applications as &$app) {
            $app['answers'] = $answerMap[$app['application_id']] ?? [];
        }
        unset($app); // Referans temizliği
    }
} else {
    foreach ($applications as &$app) {
        $app['answers'] = [];
    }
    unset($app);
}

// =============================================================================
// SON İLETİŞİM ETİKETİ — BATCH FETCH (N+1 Engeli)
// =============================================================================
// Mimar Notu: İletişim etiketi başvuru sahibinin efektif aday ID'siyle okunur.
// Registered adayda candidate_id, dış kaynak adayda external_candidate_id kullanılır.
// Self-join + MAX(created_at): MySQL 5.7 uyumlu, ROW_NUMBER() gerekmez.

if (!empty($applications) && $companyId) {
    $communicationCandidateIds = array_unique(array_filter(array_map(
        fn($app) => $app['candidate_id'] ?: ($app['external_candidate_id'] ?? null),
        $applications
    )));

    if (!empty($communicationCandidateIds)) {
        $commMap = $commRepo->getLatestByJobForCandidates($communicationCandidateIds, $companyId, $jobId);

        foreach ($applications as &$app) {
            $communicationCandidateId = $app['candidate_id'] ?: ($app['external_candidate_id'] ?? null);
            if ($communicationCandidateId && isset($commMap[$communicationCandidateId])) {
                $app['last_comm_tag']     = $commMap[$communicationCandidateId]['last_comm_tag'];
                $app['last_comm_channel'] = $commMap[$communicationCandidateId]['last_comm_channel'];
                $app['last_comm_at']      = $commMap[$communicationCandidateId]['last_comm_at'];
            } else {
                $app['last_comm_tag']     = null;
                $app['last_comm_channel'] = null;
                $app['last_comm_at']      = null;
            }
        }
        unset($app);
    } else {
        foreach ($applications as &$app) {
            $app['last_comm_tag']     = null;
            $app['last_comm_channel'] = null;
            $app['last_comm_at']      = null;
        }
        unset($app);
    }
}

Response::success([
    'data' => $applications,
    'pagination' => [
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'has_more' => ($offset + $limit) < $total
    ]
]);
