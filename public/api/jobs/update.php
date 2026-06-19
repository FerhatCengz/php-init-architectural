<?php
// public/api/jobs/update.php

$timeStart = microtime(true);

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    Response::error('Method Not Allowed', 405);
}

// Yetki: OWNER, ADMIN veya RECRUITER ilanı güncelleyebilir
// Yetki: İlan Yönetimi İzni
$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE);
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_JOB);

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('id parametresi gereklidir.', 400);
}

$db = DbConnection::getInstance()->getConnection();

// Sahiplik kontrolü: Sadece kendi şirketinin ilanını güncelleyebilir
$stmt = $db->prepare("SELECT id, company_id FROM jobs WHERE id = :id");
$stmt->execute([':id' => $id]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$job) {
    Response::error('İlan bulunamadı.', 404);
}

if ($job['company_id'] !== $user['context']['company_id']) {
    Response::error('Bu ilana erişim yetkiniz yok.', 403);
}

$input = getJsonInput();

// Dış Kaynak (External Application) Kontrolü
if (isset($input['is_external_application'])) {
    $input['is_external_application'] = ($input['is_external_application'] === true || $input['is_external_application'] === 1 || $input['is_external_application'] === 'true') ? 1 : 0;
    
    if ($input['is_external_application'] === 1) {
        if (empty($input['external_application_url'])) {
            Response::error('Dış kaynak yönlendirmesi seçildiğinde URL zorunludur.', 400);
        }
        if (!filter_var($input['external_application_url'], FILTER_VALIDATE_URL)) {
            Response::error('Lütfen geçerli bir yönlendirme adresi (URL) giriniz.', 400);
        }
        $input['external_application_url'] = trim($input['external_application_url']);
    } else {
        $input['external_application_url'] = null;
    }
}

// Güvenlik: Güncellenebilir alanlar
$allowedFields = ['title', 'slug', 'description', 'type', 'work_model', 'category', 'status', 'is_featured', 'publish_date', 'expiration_date', 'locations', 'cover_image_url', 'is_external_application', 'external_application_url'];
$updateData = array_intersect_key($input, array_flip($allowedFields));

if (empty($updateData)) {
    Response::error('Güncellenecek alan belirtilmedi.', 400);
}

if (array_key_exists('expiration_date', $updateData) && !empty($updateData['expiration_date'])) {
    $expirationTimestamp = strtotime(str_replace('T', ' ', trim($updateData['expiration_date'])));
    if ($expirationTimestamp === false) {
        Response::error('Son başvuru tarihi formatı geçersiz.', 400);
    }
    $updateData['expiration_date'] = date('Y-m-d H:i:s', $expirationTimestamp);
}

// Status Change Security Check
// Yetkili herkes (OWNER, JOB_MANAGER) durumu değiştirebilir.
// if (isset($updateData['status'])) { ... } (Removed legacy restriction)

// Locations array -> JSON string conversion
if (isset($updateData['locations']) && is_array($updateData['locations'])) {
    $updateData['locations'] = json_encode($updateData['locations'], JSON_UNESCAPED_UNICODE);
}

// Başlık değiştiyse Slug'ı da güncelle
if (isset($updateData['title'])) {
    // Company Slug'ı çek
    $companyStmt = $db->prepare("SELECT slug FROM companies WHERE id = :id");
    $companyStmt->execute([':id' => $job['company_id']]);
    $company = $companyStmt->fetch(PDO::FETCH_ASSOC);
    $companySlug = $company ? $company['slug'] : 'sirket';

    require_once __DIR__ . '/../../helpers/SlugHelper.php';
    $updateData['slug'] = SlugHelper::generateUnique($db, 'jobs', $updateData['title'], $companySlug, $id);
}

$model = new Job();
if ($model->entity_update($id, $updateData)) {
    // Kriterleri Güncelle (Varsa)
    // Strateji: Önce eskileri sil, sonra yenileri ekle.
    $criteriaChanged = false;

    if (isset($input['criteria']) && is_array($input['criteria'])) {
        require_once __DIR__ . '/../../models/JobCriteria.php';
        $criteriaModel = new JobCriteria();

        // Önce temizle
        $criteriaModel->deleteByJobId($id);

        // Sonra ekle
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

        $criteriaChanged = true;
    }

    // ─────────────────────────────────────────────────────────────────────
    // SENKRON PUANLAMA (Güvenilirlik için)
    // ─────────────────────────────────────────────────────────────────────
    // Mimar Notu: Kriter güncellemelerinde hesaplamanın kesintiye uğramaması
    // için işlem senkron (beklenerek) yapılmalıdır.
    if ($criteriaChanged) {
        try {
            require_once __DIR__ . '/../../services/ScoringService.php';
            $scoringService = new ScoringService();
            $scoringService->recalculateJobScores($id);
        } catch (Exception $e) {
            // Hata loglanabilir ancak kullanıcının başarılı güncelleme mesajını
            // görmesini engellemek istemiyoruz.
            error_log("Skor hesaplama hatası: " . $e->getMessage());
        }
    }

    $timeEnd = microtime(true);
    error_log(sprintf("Jobs Update Endpoint Execution Time for ID %s: %.4f seconds", $id, $timeEnd - $timeStart));

    Response::success(null, 'İlan başarıyla güncellendi.');
    exit;
} else {
    Response::error('Güncelleme sırasında hata oluştu.', 500);
}
