<?php
/**
 * ============================================================================
 * AUDIENCE QUERY ENGINE — paylaşılan yardımcılar
 * ============================================================================
 *
 * audience-query.php ve variable-audit.php burayı paylaşır.
 * Burada yalnız fonksiyon tanımları olmalı (top-level kod yok).
 */

require_once __DIR__ . '/../../../services/MasterDataTokenManager.php';

if (!function_exists('aqNormalizeGroups')) {
/**
 * Ham 'conditionGroups' girdisini iç koşul gruplarına normalize eder.
 * @return array<int, array<int, array{field:string,operator:string,value:mixed,applicableSources:?array<string>}>>
 */
function aqNormalizeGroups(array $rawGroups): array
{
    $validSources = ['platform', 'external', 'masterdata'];
    $groups       = [];
    foreach ($rawGroups as $rawGroup) {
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
    return $groups;
}
}

if (!function_exists('aqBuildLocalWhere')) {
function aqBuildLocalWhere(array $groups, string $source, string $alias): array
{
    $groupClauses     = [];
    $allBindings      = [];
    $needsCompanyJoin = false;
    $idx              = 0;

    foreach ($groups as $groupConditions) {
        if (empty($groupConditions)) continue;

        $condClauses             = [];
        $unscopedConditionCount  = 0;

        foreach ($groupConditions as $cond) {
            $as = $cond['applicableSources'];
            if ($as !== null && !in_array($source, $as, true)) {
                continue;
            }
            $unscopedConditionCount++;

            $result = aqBuildOneConditionSql($cond, $source, $alias, $idx);
            if ($result === null) continue;

            [$condSql, $condBindings, $usesCompany] = $result;
            if ($usesCompany) $needsCompanyJoin = true;

            $condClauses[] = $condSql;
            $allBindings   = array_merge($allBindings, $condBindings);
        }

        if (!empty($condClauses)) {
            $groupClauses[] = count($condClauses) === 1
                ? $condClauses[0]
                : '(' . implode(' OR ', $condClauses) . ')';
        } elseif ($unscopedConditionCount > 0) {
            $groupClauses[] = '1=0';
        }
    }

    $whereSql = empty($groupClauses) ? '' : implode(' AND ', $groupClauses);
    return [$whereSql, $allBindings, $needsCompanyJoin];
}
}

if (!function_exists('aqSourceCanSatisfyAllGroups')) {
function aqSourceCanSatisfyAllGroups(array $groups, string $source): bool
{
    foreach ($groups as $groupConditions) {
        if (empty($groupConditions)) continue;

        $hasUnscopedCondition   = false;
        $hasApplicableCondition = false;

        foreach ($groupConditions as $cond) {
            $as = $cond['applicableSources'];
            if ($as !== null && !in_array($source, $as, true)) continue;
            $hasUnscopedCondition = true;

            if (aqIsFieldApplicableToSource((string) $cond['field'], $source)) {
                $hasApplicableCondition = true;
                break;
            }
        }

        if ($hasUnscopedCondition && !$hasApplicableCondition) return false;
    }
    return true;
}
}

if (!function_exists('aqIsFieldApplicableToSource')) {
function aqIsFieldApplicableToSource(string $field, string $source): bool
{
    static $map = [
        'gender'             => ['platform', 'external'],
        'university'         => ['platform', 'external', 'masterdata'],
        'department'         => ['platform', 'external', 'masterdata'],
        'grade'              => ['platform', 'external', 'masterdata'],
        'graduationYear'     => ['platform'],
        'resumeStatus'       => ['platform'],
        'sourceLabel'        => ['external'],
        'company'            => ['external'],
        'sourceNames'        => ['masterdata'],
        'createdAt'          => ['platform', 'external', 'masterdata'],
        'appliedToJob'       => ['platform'],
        'registeredForEvent' => ['platform'],
    ];
    return isset($map[$field]) && in_array($source, $map[$field], true);
}
}

if (!function_exists('aqBuildOneConditionSql')) {
function aqBuildOneConditionSql(array $cond, string $source, string $alias, int &$idx): ?array
{
    $field    = $cond['field'];
    $operator = $cond['operator'];
    $value    = $cond['value'];

    if ($field === 'appliedToJob') {
        return aqBuildAppliedToJobSql($operator, $value, $source, $alias, $idx);
    }
    if ($field === 'registeredForEvent') {
        if ($source !== 'platform') return null;
        return aqBuildRegisteredForEventSql($operator, $value, $idx);
    }
    if ($field === 'resumeStatus') {
        if ($source !== 'platform') return null;
        return aqBuildResumeStatusSql($value);
    }
    if ($field === 'company') {
        if ($source !== 'external') return null;
        return aqBuildCompanySql($operator, $value, $idx);
    }
    if ($field === 'sourceNames') return null;

    static $platformOnlyFields = ['graduationYear'];
    static $externalOnlyFields = ['sourceLabel'];
    if (in_array($field, $platformOnlyFields, true) && $source !== 'platform') return null;
    if (in_array($field, $externalOnlyFields, true) && $source !== 'external') return null;

    $columnMap = [
        'university'     => "{$alias}.university",
        'department'     => "{$alias}.department",
        'grade'          => "{$alias}.grade",
        'createdAt'      => "{$alias}.created_at",
        'gender'         => "{$alias}.gender",
        'graduationYear' => 'c.graduation_year',
        'sourceLabel'    => 'ec.source_label',
    ];

    $column = $columnMap[$field] ?? null;
    if ($column === null) return null;

    if ($field === 'createdAt') {
        [$sql, $bindings] = aqBuildDateSql($column, $operator, $value, $idx);
        return [$sql, $bindings, false];
    }

    [$sql, $bindings] = aqBuildGenericSql($column, $operator, $value, $idx);
    return [$sql, $bindings, false];
}
}

if (!function_exists('aqBuildDateSql')) {
function aqBuildDateSql(string $column, string $operator, $value, int &$idx): array
{
    $extractDate = function ($v): ?string {
        if (is_string($v) && $v !== '') return substr($v, 0, 10);
        if (is_array($v)) {
            $s = $v['start'] ?? $v[0] ?? null;
            return $s ? substr((string) $s, 0, 10) : null;
        }
        return null;
    };

    $bindings = [];

    switch ($operator) {
        case 'gte': {
            $d = $extractDate($value);
            if ($d === null) return ['1=1', []];
            $k = ":p{$idx}"; $idx++;
            $bindings[$k] = $d . ' 00:00:00';
            return ["{$column} >= {$k}", $bindings];
        }
        case 'lte': {
            $d = $extractDate($value);
            if ($d === null) return ['1=1', []];
            $k = ":p{$idx}"; $idx++;
            $bindings[$k] = $d . ' 23:59:59';
            return ["{$column} <= {$k}", $bindings];
        }
        case 'between': {
            $start = null; $end = null;
            if (is_array($value)) {
                $start = isset($value['start']) ? (string) $value['start'] : (isset($value[0]) ? (string) $value[0] : null);
                $end   = isset($value['end'])   ? (string) $value['end']   : (isset($value[1]) ? (string) $value[1] : null);
            }
            $parts = [];
            if ($start) {
                $k = ":p{$idx}"; $idx++;
                $bindings[$k] = substr($start, 0, 10) . ' 00:00:00';
                $parts[] = "{$column} >= {$k}";
            }
            if ($end) {
                $k = ":p{$idx}"; $idx++;
                $bindings[$k] = substr($end, 0, 10) . ' 23:59:59';
                $parts[] = "{$column} <= {$k}";
            }
            if (empty($parts)) return ['1=1', []];
            return [implode(' AND ', $parts), $bindings];
        }
        case 'is_set':     return ["({$column} IS NOT NULL)", []];
        case 'is_not_set': return ["({$column} IS NULL)", []];
        default:           return ['1=1', []];
    }
}
}

if (!function_exists('aqBuildGenericSql')) {
function aqBuildGenericSql(string $column, string $operator, $value, int &$idx): array
{
    $bindings = [];

    switch ($operator) {
        case 'in':
        case 'not_in': {
            $vals = array_values(array_filter(array_map('strval', (array) $value)));
            if (empty($vals)) return ['1=1', []];
            $phs = [];
            foreach ($vals as $v) {
                $k = ":p{$idx}"; $idx++;
                $phs[]       = $k;
                $bindings[$k] = $v;
            }
            $not = $operator === 'not_in' ? 'NOT ' : '';
            return ["{$column} {$not}IN (" . implode(', ', $phs) . ")", $bindings];
        }
        case 'contains':
        case 'not_contains': {
            $k = ":p{$idx}"; $idx++;
            $bindings[$k] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $value) . '%';
            $not = $operator === 'not_contains' ? 'NOT ' : '';
            return ["{$column} {$not}LIKE {$k}", $bindings];
        }
        case 'equals':
        case 'not_equals': {
            $k = ":p{$idx}"; $idx++;
            $bindings[$k] = (string) $value;
            $op = $operator === 'equals' ? '=' : '<>';
            return ["{$column} {$op} {$k}", $bindings];
        }
        case 'gte': {
            $k = ":p{$idx}"; $idx++;
            $bindings[$k] = is_numeric($value) ? (int) $value : (string) $value;
            return ["{$column} >= {$k}", $bindings];
        }
        case 'lte': {
            $k = ":p{$idx}"; $idx++;
            $bindings[$k] = is_numeric($value) ? (int) $value : (string) $value;
            return ["{$column} <= {$k}", $bindings];
        }
        case 'between': {
            $start = is_array($value) ? ($value['start'] ?? $value[0] ?? null) : null;
            $end   = is_array($value) ? ($value['end']   ?? $value[1] ?? null) : null;
            $parts = [];
            if ($start !== null && $start !== '') {
                $k = ":p{$idx}"; $idx++;
                $bindings[$k] = is_numeric($start)
                    ? (int) $start
                    : preg_replace('/\s.*/', '', (string) $start) . ' 00:00:00';
                $parts[] = "{$column} >= {$k}";
            }
            if ($end !== null && $end !== '') {
                $k = ":p{$idx}"; $idx++;
                $bindings[$k] = is_numeric($end)
                    ? (int) $end
                    : preg_replace('/\s.*/', '', (string) $end) . ' 23:59:59';
                $parts[] = "{$column} <= {$k}";
            }
            if (empty($parts)) return ['1=1', []];
            return [implode(' AND ', $parts), $bindings];
        }
        case 'is_set':     return ["({$column} IS NOT NULL AND {$column} <> '')", []];
        case 'is_not_set': return ["({$column} IS NULL OR {$column} = '')", []];
        default:           return ['1=1', []];
    }
}
}

if (!function_exists('aqBuildAppliedToJobSql')) {
function aqBuildAppliedToJobSql(string $operator, $value, string $source, string $alias, int &$idx): ?array
{
    $vals = array_values(array_filter(array_map('strval', (array) $value)));
    if (empty($vals)) return null;

    $candidateCol = $source === 'external' ? 'external_candidate_id' : 'candidate_id';
    $phs          = [];
    $bindings     = [];
    foreach ($vals as $v) {
        $k = ":p{$idx}"; $idx++;
        $phs[]       = $k;
        $bindings[$k] = $v;
    }

    $negOps  = ['not_in', 'not_contains', 'not_equals'];
    $not     = in_array($operator, $negOps, true) ? 'NOT ' : '';
    $inClause = implode(', ', $phs);
    $sql     = "{$not}EXISTS (SELECT 1 FROM applications WHERE {$candidateCol} = {$alias}.id AND job_id IN ({$inClause}))";

    return [$sql, $bindings, false];
}
}

if (!function_exists('aqBuildRegisteredForEventSql')) {
function aqBuildRegisteredForEventSql(string $operator, $value, int &$idx): ?array
{
    $vals = array_values(array_filter(array_map('strval', (array) $value)));
    if (empty($vals)) return null;

    $phs      = [];
    $bindings = [];
    foreach ($vals as $v) {
        $k = ":p{$idx}"; $idx++;
        $phs[]       = $k;
        $bindings[$k] = $v;
    }

    $negOps   = ['not_in', 'not_contains', 'not_equals'];
    $not      = in_array($operator, $negOps, true) ? 'NOT ' : '';
    $inClause = implode(', ', $phs);
    $sql      = "{$not}EXISTS (SELECT 1 FROM event_registrations WHERE candidate_id = c.id AND event_id IN ({$inClause}))";

    return [$sql, $bindings, false];
}
}

if (!function_exists('aqBuildResumeStatusSql')) {
function aqBuildResumeStatusSql($value): array
{
    if ((string) $value === 'exists') {
        return ["(c.resume_url IS NOT NULL AND c.resume_url <> '')", [], false];
    }
    return ["(c.resume_url IS NULL OR c.resume_url = '')", [], false];
}
}

if (!function_exists('aqBuildCompanySql')) {
function aqBuildCompanySql(string $operator, $value, int &$idx): array
{
    $k1 = ":p{$idx}"; $idx++;
    $k2 = ":p{$idx}"; $idx++;

    if ($operator === 'equals') {
        $pattern = (string) $value;
    } else {
        $pattern = '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $value) . '%';
    }

    return [
        "(co.name LIKE {$k1} OR co.slug LIKE {$k2})",
        [$k1 => $pattern, $k2 => $pattern],
        true,
    ];
}
}

if (!function_exists('aqBindValues')) {
function aqBindValues(PDOStatement $stmt, array $bindings): void
{
    foreach ($bindings as $key => $val) {
        $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
}
}

if (!function_exists('aqBuildMasterDataFilter')) {
function aqBuildMasterDataFilter(array $groups): array
{
    $universities   = [];
    $departments    = [];
    $classes        = [];
    $sourceNames    = [];
    $createdAtStart = null;
    $createdAtEnd   = null;

    foreach ($groups as $groupConditions) {
        foreach ($groupConditions as $cond) {
            $as = $cond['applicableSources'];
            if ($as !== null && !in_array('masterdata', $as, true)) continue;

            $field    = $cond['field'];
            $operator = $cond['operator'];
            $value    = $cond['value'];

            switch ($field) {
                case 'university':
                    if ($operator === 'in' && is_array($value)) {
                        $universities = array_values(array_unique(array_merge(
                            $universities,
                            array_filter(array_map('strval', $value))
                        )));
                    }
                    break;
                case 'department':
                    if ($operator === 'in' && is_array($value)) {
                        $departments = array_values(array_unique(array_merge(
                            $departments,
                            array_filter(array_map('strval', $value))
                        )));
                    }
                    break;
                case 'grade':
                    if ($operator === 'in' && is_array($value)) {
                        $classes = array_values(array_unique(array_merge(
                            $classes,
                            array_filter(array_map('strval', $value))
                        )));
                    }
                    break;
                case 'sourceNames':
                    if ($operator === 'in' && is_array($value)) {
                        $sourceNames = array_values(array_unique(array_merge(
                            $sourceNames,
                            array_filter(array_map('strval', $value))
                        )));
                    }
                    break;
                case 'createdAt': {
                    $asDate = function ($v): ?string {
                        if (is_string($v) && $v !== '') return substr($v, 0, 10);
                        if (is_array($v)) {
                            $s = $v['start'] ?? $v[0] ?? null;
                            return $s ? substr((string) $s, 0, 10) : null;
                        }
                        return null;
                    };
                    if ($operator === 'between' && is_array($value)) {
                        $s = $value['start'] ?? $value[0] ?? null;
                        $e = $value['end']   ?? $value[1] ?? null;
                        if ($s !== null && $createdAtStart === null) $createdAtStart = substr((string) $s, 0, 10);
                        if ($e !== null && $createdAtEnd   === null) $createdAtEnd   = substr((string) $e, 0, 10);
                    } elseif ($operator === 'gte') {
                        $d = $asDate($value);
                        if ($d !== null && $createdAtStart === null) $createdAtStart = $d;
                    } elseif ($operator === 'lte') {
                        $d = $asDate($value);
                        if ($d !== null && $createdAtEnd === null) $createdAtEnd = $d;
                    }
                    break;
                }
            }
        }
    }

    $filter = [];
    if (!empty($universities))    $filter['universities']  = $universities;
    if (!empty($departments))     $filter['departments']   = $departments;
    if (!empty($classes))         $filter['classes']       = $classes;
    if (!empty($sourceNames))     $filter['sourceNames']   = $sourceNames;
    if ($createdAtStart !== null) $filter['createdAtStart'] = $createdAtStart;
    if ($createdAtEnd   !== null) $filter['createdAtEnd']   = $createdAtEnd;

    return $filter;
}
}

if (!function_exists('aqDeduplicateCandidates')) {
function aqDeduplicateCandidates(array $localRows, array $mdRows): array
{
    $seen   = [];
    $merged = [];

    foreach ($localRows as $row) {
        if ($row['source'] !== 'platform') continue;
        $email = (string) ($row['email'] ?? '');
        $key   = $email !== '' ? $email : '__noemail_p_' . $row['id'];
        if (!isset($seen[$key])) { $seen[$key] = true; $merged[] = $row; }
    }
    foreach ($localRows as $row) {
        if ($row['source'] !== 'external') continue;
        $email = (string) ($row['email'] ?? '');
        $key   = $email !== '' ? $email : '__noemail_e_' . $row['id'];
        if (!isset($seen[$key])) { $seen[$key] = true; $merged[] = $row; }
    }
    foreach ($mdRows as $row) {
        $email = (string) ($row['email'] ?? '');
        $key   = $email !== '' ? $email : '__noemail_m_' . $row['id'];
        if (!isset($seen[$key])) { $seen[$key] = true; $merged[] = $row; }
    }
    return $merged;
}
}

if (!function_exists('aqBuildGlobalExcludeWhere')) {
/**
 * globalExclude listesinden SQL WHERE koşulları ve binding'ler üretir.
 *
 * @param array  $excludeEmails  lowercase email listesi
 * @param array  $excludePhones  telefon listesi
 * @param string $emailCol       tam nitelenmiş sütun adı (örn: 'c.email' veya 'LOWER(c.email)')
 * @param string $phoneCol       tam nitelenmiş sütun adı (örn: 'c.phone')
 * @param string $prefix         binding anahtar ön eki
 * @return array ['where' => string[], 'bindings' => array]
 */
function aqBuildGlobalExcludeWhere(array $excludeEmails, array $excludePhones, string $emailCol, string $phoneCol, string $prefix): array
{
    $where    = [];
    $bindings = [];

    $cleanEmails = array_values(array_filter(array_map(static fn($e) => strtolower(trim((string) $e)), $excludeEmails)));
    if (!empty($cleanEmails)) {
        $phs = [];
        foreach ($cleanEmails as $i => $em) {
            $k = ":{$prefix}em{$i}";
            $phs[]       = $k;
            $bindings[$k] = $em;
        }
        $where[] = "LOWER({$emailCol}) NOT IN (" . implode(', ', $phs) . ')';
    }

    $cleanPhones = array_values(array_filter(array_map(static fn($p) => trim((string) $p), $excludePhones)));
    if (!empty($cleanPhones)) {
        $phs = [];
        foreach ($cleanPhones as $i => $ph) {
            $k = ":{$prefix}ph{$i}";
            $phs[]       = $k;
            $bindings[$k] = $ph;
        }
        $where[] = "{$phoneCol} NOT IN (" . implode(', ', $phs) . ')';
    }

    return ['where' => $where, 'bindings' => $bindings];
}
}

if (!function_exists('aqRunQueryDsl')) {
/**
 * Verilen DSL'i çalıştırıp tekilleştirilmiş, createdAt DESC sıralı aday listesi döner.
 *
 * @param PDO    $db
 * @param array  $sources           ['platform', 'external', 'masterdata'] alt kümesi
 * @param array  $rawGroups         Ham conditionGroups girdisi (henüz normalize edilmemiş)
 * @param int    $maxCandidates     Toplam aday sınırı (default 50000)
 * @param array  $globalExclude     ['emails' => string[], 'phones' => string[]] toplu hariç tutma
 * @return array{candidates: array<int, array<string, mixed>>}
 */
function aqRunQueryDsl(PDO $db, array $sources, array $rawGroups, int $maxCandidates = 50000, int $mdTimeoutSec = 15, array $globalExclude = []): array
{
    $validSources   = ['platform', 'external', 'masterdata'];
    $sources        = array_values(array_intersect($sources, $validSources));
    $groups         = aqNormalizeGroups($rawGroups);
    $excludeEmails  = array_values(array_filter(array_map(static fn($e) => strtolower(trim((string) $e)), (array) ($globalExclude['emails'] ?? []))));
    $excludePhones  = array_values(array_filter(array_map(static fn($p) => trim((string) $p), (array) ($globalExclude['phones'] ?? []))));
    $excludeEmailSet = !empty($excludeEmails) ? array_flip($excludeEmails) : [];

    $localCandidates = [];
    $mdCandidates    = [];

    foreach (['platform', 'external'] as $src) {
        if (!in_array($src, $sources, true)) continue;
        if (!aqSourceCanSatisfyAllGroups($groups, $src)) continue;

        $isExternal = $src === 'external';
        $alias      = $isExternal ? 'ec' : 'c';

        [$whereSql, $bindings, $needsCompanyJoin] = aqBuildLocalWhere($groups, $src, $alias);
        $whereParts = ($whereSql === '') ? [] : [$whereSql];

        // globalExclude: e-posta/telefon bazlı SQL düzeyinde hariç tutma
        if (!empty($excludeEmails) || !empty($excludePhones)) {
            $gePrefix  = $isExternal ? 'ge_ec_' : 'ge_c_';
            $emailCol  = "{$alias}.email";
            $phoneCol  = "{$alias}.phone";
            $geResult  = aqBuildGlobalExcludeWhere($excludeEmails, $excludePhones, $emailCol, $phoneCol, $gePrefix);
            foreach ($geResult['where'] as $clause) $whereParts[] = $clause;
            $bindings = array_merge($bindings, $geResult['bindings']);
        }

        $whereClause = empty($whereParts) ? '1=1' : implode(' AND ', $whereParts);

        if ($isExternal) {
            $companyJoin = $needsCompanyJoin ? 'LEFT JOIN companies co ON co.id = ec.company_id' : '';
            $fromClause  = "FROM external_candidates ec {$companyJoin}";
            $colList     = 'ec.id, ec.first_name AS firstName, ec.last_name AS lastName,
                            ec.email, ec.phone, ec.university, ec.department, ec.grade,
                            ec.created_at AS createdAt';
            $orderCol    = 'ec.created_at';
        } else {
            $fromClause = 'FROM candidates c';
            $colList    = 'c.id, c.first_name AS firstName, c.last_name AS lastName,
                           c.email, c.phone, c.university, c.department, c.grade,
                           c.created_at AS createdAt';
            $orderCol   = 'c.created_at';
        }

        $fetchLimit = max(1, $maxCandidates);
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

    if (in_array('masterdata', $sources, true) && aqSourceCanSatisfyAllGroups($groups, 'masterdata')) {
        $mdFilter             = aqBuildMasterDataFilter($groups);
        $mdFilter['page']     = 1;
        $mdFilter['pageSize'] = min(5000, max(50, $maxCandidates));
        // globalExclude: MasterData API'sine ilet
        if (!empty($excludeEmails)) $mdFilter['excludeEmails'] = $excludeEmails;
        if (!empty($excludePhones)) $mdFilter['excludePhones'] = $excludePhones;

        try {
            $token = MasterDataTokenManager::getToken();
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
                CURLOPT_TIMEOUT        => max(2, $mdTimeoutSec),
            ]);

            $mdResp = curl_exec($ch);
            $mdHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $mdErr  = curl_error($ch);
            curl_close($ch);

            if (!$mdErr && $mdHttp === 200) {
                $mdData = json_decode($mdResp, true);
                if (is_array($mdData) && isset($mdData['data'])) {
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
            } else {
                error_log("[AudienceEngine] MasterData HTTP:{$mdHttp} cURL:{$mdErr}");
            }
        } catch (RuntimeException $e) {
            error_log('[AudienceEngine] MasterData token alınamadı: ' . $e->getMessage());
        }
    }

    $merged = aqDeduplicateCandidates($localCandidates, $mdCandidates);

    // globalExclude son filtre: SQL/API katmanından geçen ama normalize farklılığı olan kayıtlar için güvenlik katmanı
    if (!empty($excludeEmailSet) || !empty($excludePhones)) {
        $excludePhoneSet = !empty($excludePhones) ? array_flip($excludePhones) : [];
        $merged = array_values(array_filter($merged, static function (array $row) use ($excludeEmailSet, $excludePhoneSet): bool {
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            if ($email !== '' && isset($excludeEmailSet[$email])) return false;
            $phone = trim((string) ($row['phone'] ?? ''));
            if ($phone !== '' && isset($excludePhoneSet[$phone])) return false;
            return true;
        }));
    }

    usort($merged, static fn ($a, $b) => strcmp(
        (string) ($b['createdAt'] ?? ''),
        (string) ($a['createdAt'] ?? '')
    ));

    if (count($merged) > $maxCandidates) {
        $merged = array_slice($merged, 0, $maxCandidates);
    }

    return ['candidates' => $merged];
}
}
