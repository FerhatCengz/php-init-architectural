<?php
/**
 * Kampanya Aday Önizlemesi
 *
 * Editörde değişken önizlemesi için ilk N adayı döndürür.
 *
 * POST /api/admin/campaigns/preview-candidates
 * {
 *   segment_type : 'all_filtered' | 'manual',
 *   segment_ref  : { source, filters?, excluded_ids?, candidate_ids? },
 *   limit?       : number  (default 5, max 10)
 * }
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_audience_engine.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminAnyPermission(['notifications.smsSend', 'notifications.mailSend']);

$input       = getJsonInput();
$segmentType = trim((string) ($input['segment_type'] ?? ''));
$segmentRef  = (array)  ($input['segment_ref']  ?? []);
$limit       = min(10, max(1, (int) ($input['limit'] ?? 5)));

if (!in_array($segmentType, ['all_filtered', 'manual', 'query_dsl', 'file'], true)) {
    Response::error('"segment_type" all_filtered, manual, query_dsl veya file olmalıdır.', 422);
}

// File kaynağında önizleme tamamen client-side yapılır (rows bellekte tutulur),
// backend'in dosyaya erişimi yoktur — boş dönüp client'a bırakıyoruz.
if ($segmentType === 'file') {
    Response::success(['candidates' => []]);
}

$source = trim((string) ($segmentRef['source'] ?? 'platform'));
if (!in_array($source, ['platform', 'external', 'masterdata'], true)) {
    $source = 'platform';
}

$db = DbConnection::getInstance()->getConnection();

if ($segmentType === 'all_filtered') {
    $filters     = (array) ($segmentRef['filters']      ?? []);
    $excludedIds = array_values(array_filter((array) ($segmentRef['excluded_ids'] ?? [])));
    $candidates  = fetchAllFilteredCandidates($db, $source, $filters, $excludedIds, $limit);
} elseif ($segmentType === 'query_dsl') {
    $dsl        = (array) ($segmentRef['query_dsl'] ?? []);
    $dslSources = (array) ($dsl['sources'] ?? ['platform']);
    $rawGroups  = (array) ($dsl['conditionGroups'] ?? []);
    // MasterData yanıtı bazen 10sn'ye yaklaşır; sayım ile preview'in aynı sonuçları
    // göstermesi için audience-query ile aynı timeout'u kullanıyoruz.
    $result     = aqRunQueryDsl($db, $dslSources, $rawGroups, $limit, 12);
    $candidates = $result['candidates'];
} else {
    $candidateIds = array_values(array_filter((array) ($segmentRef['candidate_ids'] ?? [])));
    if (empty($candidateIds)) {
        Response::success(['candidates' => []]);
    }
    if ($source === 'masterdata') {
        $candidatesData = (array) ($segmentRef['candidates_data'] ?? []);
        $candidates = array_slice(fetchMasterDataCandidates($candidatesData, $candidateIds), 0, $limit);
    } else {
        $candidates = fetchManualCandidates($db, $source, array_slice($candidateIds, 0, $limit), $limit);
    }
}

Response::success(['candidates' => $candidates]);
