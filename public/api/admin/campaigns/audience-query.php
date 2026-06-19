<?php
/**
 * ============================================================================
 * HEDEF KİTLE SORGU MOTORU — AUDIENCE QUERY ENGINE
 * ============================================================================
 *
 * Endpoint : POST /api/admin/campaigns/audience-query
 * Amaç     : Query DSL ile çok kaynaklı hedef kitle sorgusu.
 *            count_only: true  → sadece kitle sayısı
 *            count_only: false → sayfalı aday listesi (UnifiedCandidate[])
 *
 * Desteklenen kaynaklar : platform, external, masterdata
 * AND logic gruplar arası, OR logic grup içi koşullar.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_audience_engine.php';
require_once __DIR__ . '/../../../services/MasterDataTokenManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
    exit;
}

AuthMiddleware::requireAdminAnyPermission(['notifications.smsSend', 'notifications.mailSend']);

$input = getJsonInput();

// ─── Kaynaklar ────────────────────────────────────────────────────────────────

$validSources = ['platform', 'external', 'masterdata'];
$sources      = array_values(array_unique(array_intersect(
    array_map('strval', (array) ($input['sources'] ?? ['platform'])),
    $validSources
)));
if (empty($sources)) {
    Response::error('En az bir kaynak seçilmelidir.', 422);
    exit;
}

// ─── Parametreler ─────────────────────────────────────────────────────────────

$countOnly  = (bool) ($input['count_only'] ?? false);
$pagination = is_array($input['pagination'] ?? null) ? (array) $input['pagination'] : [];
$limit      = min(100, max(1, (int) ($pagination['limit']  ?? 25)));
$offset     = max(0,            (int) ($pagination['offset'] ?? 0));

// Toplu hariç tutma (globalExclude veya üst düzey exclude_emails/exclude_phones)
$rawGlobalExclude = is_array($input['globalExclude'] ?? null) ? $input['globalExclude'] : [];
$excludeEmails    = array_values(array_filter(array_map(
    static fn($e) => strtolower(trim((string) $e)),
    array_merge((array) ($rawGlobalExclude['emails'] ?? []), (array) ($input['exclude_emails'] ?? []))
)));
$excludePhones    = array_values(array_filter(array_map(
    static fn($p) => trim((string) $p),
    array_merge((array) ($rawGlobalExclude['phones'] ?? []), (array) ($input['exclude_phones'] ?? []))
)));

// ─── Koşul gruplarını normalize et ───────────────────────────────────────────

$groups = [];
foreach ((array) ($input['conditionGroups'] ?? []) as $rawGroup) {
    if (!is_array($rawGroup)) continue;
    $conditions = [];
    foreach ((array) ($rawGroup['conditions'] ?? []) as $rc) {
        if (!is_array($rc)) continue;
        $field    = trim((string) ($rc['field']    ?? ''));
        $operator = trim((string) ($rc['operator'] ?? ''));
        if ($field === '' || $operator === '') continue;
        $conditions[] = [
            'field'             => $field,
            'operator'          => $operator,
            'value'             => $rc['value'] ?? null,
            'applicableSources' => is_array($rc['applicableSources'] ?? null)
                ? array_values(array_intersect((array) $rc['applicableSources'], $validSources))
                : null,
        ];
    }
    if (!empty($conditions)) {
        $groups[] = $conditions;
    }
}

// ─── Local DB sorgusu (platform + external) ───────────────────────────────────

$db = DbConnection::getInstance()->getConnection();

$platformCount   = 0;
$externalCount   = 0;
$localCandidates = [];

foreach (['platform', 'external'] as $src) {
    if (!in_array($src, $sources, true)) continue;

    // Tutarlılık kontrolü: Eğer bu kaynak için hiçbir grubun karşılanması mümkün değilse,
    // (örn: yalnız 'sourceNames' koşulu olan grup, platform/external alanlarına sahip değil)
    // sorguyu atla — kaynak hiç katkı yapmamalı.
    if (!aqSourceCanSatisfyAllGroups($groups, $src)) {
        continue;
    }

    $isExternal = $src === 'external';
    $alias      = $isExternal ? 'ec' : 'c';

    [$whereSql, $bindings, $needsCompanyJoin] = aqBuildLocalWhere($groups, $src, $alias);
    $whereParts  = ($whereSql === '') ? [] : [$whereSql];

    if (!empty($excludeEmails) || !empty($excludePhones)) {
        $geResult = aqBuildGlobalExcludeWhere($excludeEmails, $excludePhones, "{$alias}.email", "{$alias}.phone", "aq_{$src}_");
        foreach ($geResult['where'] as $clause) $whereParts[] = $clause;
        $bindings = array_merge($bindings, $geResult['bindings']);
    }

    $whereClause = empty($whereParts) ? '1=1' : implode(' AND ', $whereParts);

    if ($isExternal) {
        $companyJoin = $needsCompanyJoin ? 'LEFT JOIN companies co ON co.id = ec.company_id' : '';
        $fromClause  = "FROM external_candidates ec {$companyJoin}";
    } else {
        $fromClause  = 'FROM candidates c';
    }

    if ($countOnly) {
        $stmt = $db->prepare("SELECT COUNT(*) {$fromClause} WHERE {$whereClause}");
        aqBindValues($stmt, $bindings);
        $stmt->execute();
        if ($src === 'platform') {
            $platformCount = (int) $stmt->fetchColumn();
        } else {
            $externalCount = (int) $stmt->fetchColumn();
        }
    } else {
        // Tekilleştirme payı için offset+limit'ten biraz fazla çekiyoruz
        $fetchLimit = min(5000, ($offset + $limit) * 3 + 300);
        $colList    = $isExternal
            ? 'ec.id, ec.first_name AS firstName, ec.last_name AS lastName,
               ec.email, ec.phone, ec.university, ec.department, ec.grade,
               ec.created_at AS createdAt'
            : 'c.id, c.first_name AS firstName, c.last_name AS lastName,
               c.email, c.phone, c.university, c.department, c.grade,
               c.created_at AS createdAt';
        $orderCol = $isExternal ? 'ec.created_at' : 'c.created_at';

        $stmt = $db->prepare(
            "SELECT {$colList} {$fromClause} WHERE {$whereClause}
             ORDER BY {$orderCol} DESC LIMIT {$fetchLimit}"
        );
        aqBindValues($stmt, $bindings);
        $stmt->execute();

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['email']  = strtolower(trim((string) ($row['email'] ?? '')));
            $row['source'] = $src;
            $localCandidates[] = $row;
        }
    }
}

// ─── MasterData sorgusu ───────────────────────────────────────────────────────

$mdCount      = 0;
$mdCandidates = [];

if (in_array('masterdata', $sources, true) && aqSourceCanSatisfyAllGroups($groups, 'masterdata')) {
    $mdFilter             = aqBuildMasterDataFilter($groups);
    $mdFilter['page']     = 1;
    $mdFilter['pageSize'] = $countOnly ? 1 : min(200, ($offset + $limit) * 2 + 50);
    if (!empty($excludeEmails)) $mdFilter['excludeEmails'] = $excludeEmails;
    if (!empty($excludePhones)) $mdFilter['excludePhones'] = $excludePhones;

    try {
        $token   = MasterDataTokenManager::getToken();
        EnvLoader::load();
        $baseUrl = rtrim(EnvLoader::get('MASTERDATA_API_URL', ''), '/');

        $ch = curl_init($baseUrl . '/AllData/filter');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($mdFilter),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);

        $mdResp = curl_exec($ch);
        $mdHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $mdErr  = curl_error($ch);
        curl_close($ch);

        if (!$mdErr && $mdHttp === 200) {
            $mdData = json_decode($mdResp, true);
            if (is_array($mdData) && isset($mdData['data'])) {
                $mdCount = (int) ($mdData['isUniqueEmailCount'] ?? count($mdData['data']));
                if (!$countOnly) {
                    foreach ((array) $mdData['data'] as $md) {
                        $rawClass = (string) ($md['class'] ?? '');
                        preg_match('/\d+/', $rawClass, $m);
                        $mdCandidates[] = [
                            'id'         => 'md_' . ($md['id'] ?? ''),
                            'firstName'  => (string) ($md['name']       ?? ''),
                            'lastName'   => (string) ($md['surname']    ?? ''),
                            'email'      => strtolower(trim((string) ($md['email'] ?? ''))),
                            'phone'      => (string) ($md['phone']      ?? ''),
                            'university' => (string) ($md['university'] ?? ''),
                            'department' => (string) ($md['department'] ?? ''),
                            'grade'      => $m[0] ?? $rawClass,
                            'createdAt'  => (string) ($md['createdAt']  ?? ''),
                            'source'     => 'masterdata',
                        ];
                    }
                }
            }
        } else {
            error_log("[AudienceQuery] MasterData HTTP:{$mdHttp} cURL:{$mdErr}");
        }
    } catch (RuntimeException $e) {
        error_log('[AudienceQuery] MasterData token alınamadı: ' . $e->getMessage());
        // Graceful degradation: MasterData olmadan devam et
    }
}

// ─── Yanıt ────────────────────────────────────────────────────────────────────

if ($countOnly) {
    Response::success(['count' => $platformCount + $externalCount + $mdCount]);
    exit;
}

// Email bazlı tekilleştirme: platform > external > masterdata önceliği
$merged = aqDeduplicateCandidates($localCandidates, $mdCandidates);

// createdAt DESC sırala
usort($merged, static fn ($a, $b) => strcmp(
    (string) ($b['createdAt'] ?? ''),
    (string) ($a['createdAt'] ?? '')
));

$totalCount = count($merged);
$pageItems  = array_values(array_slice($merged, $offset, $limit));

Response::success([
    'count'      => $totalCount,
    'candidates' => $pageItems,
    'hasMore'    => ($offset + $limit) < $totalCount,
]);
