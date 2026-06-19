<?php
/**
 * [MODÜL: İLAN OLUŞTURMA]
 * Amaç: Yeni iş ilanı oluşturur, varsayılan pipeline ve kriterleri ekler.
 * Güvenlik: JWT + İlan yönetimi izni (PERM_JOB_MANAGE)
 * 
 * Mühendislik Notu: Transaction ile atomik işlem.
 *   İlan + Varsayılan Pipeline + Kriterler tek seferde oluşturulur.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE);
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_JOB);

$input = getJsonInput();

$rules = [
    'title' => 'required|min:5',
    'description' => 'required',
    'type' => 'required|in:Tam Zamanlı,Yarı Zamanlı,Staj,Freelance',
    'work_model' => 'required|in:Ofis,Hibrit,Uzaktan',
    'locations' => 'array',
    'cover_image_url' => 'required|url'
];

if ($user['scope'] !== 'company') {
    $rules['company_id'] = 'required';
}

$valid = Validator::validate($input, $rules);

if (!empty($input['expiration_date'])) {
    $expirationTimestamp = strtotime(str_replace('T', ' ', trim($input['expiration_date'])));
    if ($expirationTimestamp === false) {
        Response::error('Son başvuru tarihi formatı geçersiz.', 400);
    }
    $valid['expiration_date'] = date('Y-m-d H:i:s', $expirationTimestamp);
}

// Dış Kaynak (External Application) Kontrolü
if (isset($input['is_external_application']) && ($input['is_external_application'] === true || $input['is_external_application'] === 1 || $input['is_external_application'] === 'true')) {
    $valid['is_external_application'] = 1;
    if (empty($input['external_application_url'])) {
        Response::error('Dış kaynak yönlendirmesi seçildiğinde URL zorunludur.', 400);
    }
    if (!filter_var($input['external_application_url'], FILTER_VALIDATE_URL)) {
        Response::error('Lütfen geçerli bir yönlendirme adresi (URL) giriniz.', 400);
    }
    $valid['external_application_url'] = trim($input['external_application_url']);
} else {
    $valid['is_external_application'] = 0;
    $valid['external_application_url'] = null;
}

// Şirket kullanıcısı ise ID'yi token'dan zorla
if ($user['scope'] === 'company') {
    $valid['company_id'] = $user['context']['company_id'];
}
if ($user['scope'] !== 'company' && empty($valid['company_id'])) {
    Response::error('Yönetici olarak company_id belirtmelisiniz.', 400);
}

// Company slug'ı model üzerinden çek (SQL bilgisi model katmanında)
$jobModel = new Job();
$companySlug = $jobModel->getCompanySlug($valid['company_id']);

// Slug oluştur
require_once __DIR__ . '/../../helpers/SlugHelper.php';
require_once __DIR__ . '/../../helpers/GuidHelper.php';

$db = DbConnection::getInstance()->getConnection();
$valid['slug'] = SlugHelper::generateUnique($db, 'jobs', $valid['title'], $companySlug);

// Locations array -> JSON
if (isset($valid['locations']) && is_array($valid['locations'])) {
    $valid['locations'] = json_encode($valid['locations'], JSON_UNESCAPED_UNICODE);
}

// Status belirleme
if (!AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE)) {
    $valid['status'] = 'ONAY_BEKLIYOR';
} else {
    $valid['status'] = $input['status'] ?? 'ONAY_BEKLIYOR';
}

// TRANSACTION BAŞLANGICI
$db->beginTransaction();

try {
    // 1. İlanı oluştur
    $id = $jobModel->entity_create($valid);

    if (!$id) {
        throw new Exception('İlan veritabanına kaydedilemedi.');
    }

    // 2. Varsayılan pipeline oluştur (Pipeline model ile)
    $pipelineModel = new Pipeline();
    $pipelineModel->createPipeline([
        'job_id' => $id,
        'name' => 'Başvurular',
        'color' => '#10b981',
        'type' => 'DEFAULT'
    ]);

    // 3. Kriter kaydı (varsa)
    if (!empty($input['criteria']) && is_array($input['criteria'])) {
        require_once __DIR__ . '/../../models/JobCriteria.php';
        $criteriaModel = new JobCriteria();

        foreach ($input['criteria'] as $criterion) {
            if (empty($criterion['type']) || empty($criterion['values'])) {
                continue;
            }

            $criteriaModel->create([
                'job_id' => $id,
                'criteria_type' => $criterion['type'],
                'criteria_values' => $criterion['values'],
                'weight' => $criterion['weight'] ?? 1
            ]);
        }
    }

    $db->commit();
    Response::success(['id' => $id], 'İlan başarıyla yayınlandı.', 201);

} catch (Exception $e) {
    $db->rollBack();
    Logger::error("[JOB_CREATE_ERROR] " . $e->getMessage());
    Response::error('İlan oluşturulurken bir hata oluştu: ' . $e->getMessage(), 500);
}
