<?php
/**
 * Kampanya Değişken Veri Kontrolü
 *
 * Seçili hedef kitlede kullanılan değişkenlerin ve zorunlu iletişim alanının hangi adaylarda boş olduğunu döndürür.
 * Bu endpoint gönderimi değiştirmez; frontend bu sonucu adım geçiş kalite kapısı olarak kullanır.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_audience_engine.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminAnyPermission(['notifications.smsSend', 'notifications.mailSend']);

$input        = getJsonInput();
$segmentType  = trim((string) ($input['segment_type'] ?? ''));
$segmentRef   = (array)  ($input['segment_ref']  ?? []);
$variableKeys = array_values(array_unique(array_filter((array) ($input['variable_keys'] ?? []))));
$requiredContact = trim((string) ($input['required_contact'] ?? ''));

if (!in_array($segmentType, ['all_filtered', 'manual', 'query_dsl', 'file'], true)) {
    Response::error('"segment_type" all_filtered, manual, query_dsl veya file olmalıdır.', 422);
}

// File kaynağında denetim client-side yapılır (rows bellekte). Backend sadece boş audit döner.
if ($segmentType === 'file') {
    Response::success([
        'total'                  => 0,
        'contact'                => null,
        'variables'              => [],
        'affected_candidate_ids' => [],
    ]);
}

$source = trim((string) ($segmentRef['source'] ?? 'platform'));
if (!in_array($source, ['platform', 'external', 'masterdata'], true)) {
    $source = 'platform';
}

$fieldMap = [
    'ad'         => ['label' => 'Ad',              'field' => 'firstName'],
    'soyad'      => ['label' => 'Soyad',           'field' => 'lastName'],
    'universite' => ['label' => 'Üniversite',      'field' => 'university'],
    'bolum'      => ['label' => 'Bölüm',           'field' => 'department'],
    'sinif'      => ['label' => 'Sınıf / Cinsiyet','field' => 'grade'],
];

$variableKeys = array_values(array_filter($variableKeys, static fn ($key) => isset($fieldMap[$key])));

if (!in_array($requiredContact, ['email', 'phone'], true)) {
    $requiredContact = '';
}

if (empty($variableKeys) && $requiredContact === '') {
    Response::success([
        'total' => 0,
        'contact' => null,
        'variables' => [],
        'affected_candidate_ids' => [],
    ]);
}

// MasterData harici bir kaynaktır; filtre-bazlı kitle yerel DB'de denetlenemez
// (fetchAllFilteredCandidates platform tablosunu sorgular → yanlış ve yavaş).
// Satır-bazlı kontrol gönderim anına ertelenir; burada non-blocking boş audit döner.
if ($source === 'masterdata' && $segmentType !== 'manual') {
    Response::success([
        'total'                  => 0,
        'contact'                => null,
        'variables'              => [],
        'affected_candidate_ids' => [],
    ]);
}

$db = DbConnection::getInstance()->getConnection();

if ($segmentType === 'all_filtered') {
    $filters     = (array) ($segmentRef['filters']      ?? []);
    $excludedIds = array_values(array_filter((array) ($segmentRef['excluded_ids'] ?? [])));
    $candidates  = fetchAllFilteredCandidates($db, $source, $filters, $excludedIds);
} elseif ($segmentType === 'query_dsl') {
    // Gelişmiş hedef kitle oluşturucudan gelen DSL'i çalıştır
    $dsl          = (array) ($segmentRef['query_dsl'] ?? []);
    $dslSources   = (array) ($dsl['sources'] ?? ['platform']);
    $rawGroups    = (array) ($dsl['conditionGroups'] ?? []);
    $result       = aqRunQueryDsl($db, $dslSources, $rawGroups, 50000);
    $candidates   = $result['candidates'];
} else {
    $candidateIds = array_values(array_filter((array) ($segmentRef['candidate_ids'] ?? [])));
    if ($source === 'masterdata') {
        $candidatesData = (array) ($segmentRef['candidates_data'] ?? []);
        $candidates = fetchMasterDataCandidates($candidatesData, $candidateIds);
    } else {
        $candidates = fetchManualCandidates($db, $source, $candidateIds);
    }
}

$affectedIds = [];
$variables   = [];
$contact     = null;

if ($requiredContact !== '') {
    $contactMissingIds = [];
    foreach ($candidates as $candidate) {
        $value = trim((string) ($candidate[$requiredContact] ?? ''));
        if ($requiredContact === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $value = '';
        }

        if ($value === '') {
            $id = (string) ($candidate['id'] ?? '');
            if ($id !== '') {
                $contactMissingIds[] = $id;
                $affectedIds[$id] = true;
            }
        }
    }

    // Telefon/e-posta yoksa gerçek gönderim yapılamaz; bu kayıtlar kampanya hedefinden çıkarılmalıdır.
    $contact = [
        'key'           => $requiredContact,
        'label'         => $requiredContact === 'phone' ? 'Telefon Numarası' : 'E-posta Adresi',
        'total'         => count($candidates),
        'missing_count' => count($contactMissingIds),
        'missing_ids'   => $contactMissingIds,
    ];
}

foreach ($variableKeys as $key) {
    $field      = $fieldMap[$key]['field'];
    $missingIds = [];

    foreach ($candidates as $candidate) {
        $value = trim((string) ($candidate[$field] ?? ''));
        if ($value === '') {
            $id = (string) ($candidate['id'] ?? '');
            if ($id !== '') {
                $missingIds[] = $id;
                $affectedIds[$id] = true;
            }
        }
    }

    // Değişken eksikleri kalite kapısıdır; frontend bu adaylar çıkarılmadan adım geçişini açmaz.
    $variables[] = [
        'key'           => $key,
        'label'         => $fieldMap[$key]['label'],
        'total'         => count($candidates),
        'missing_count' => count($missingIds),
        'missing_ids'   => $missingIds,
    ];
}

Response::success([
    'total' => count($candidates),
    'contact' => $contact,
    'variables' => $variables,
    'affected_candidate_ids' => array_keys($affectedIds),
]);
