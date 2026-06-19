<?php
/**
 * [API: STORAGE LIST]
 * Amaç: Şirketin CDN dosyalarını listeler
 * Auth: Company (OWNER, ADMIN, RECRUITER)
 * Method: GET
 */
require_once __DIR__ . '/../common.php';

// 1. Auth kontrolü
$user = requireAuth();

// 2. Şirket kullanıcısı kontrolü
if (empty($user['context']['company_id'])) {
    Response::error('Bu endpoint sadece şirket hesapları içindir.', 403);
}

// 3. Şirket slug'ını al
$companyId = $user['context']['company_id'];
$db = DbConnection::getInstance()->getConnection();
$stmt = $db->prepare("SELECT slug FROM companies WHERE id = ?");
$stmt->execute([$companyId]);
$company = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$company || empty($company['slug'])) {
    Response::error('Şirket bulunamadı veya slug tanımlı değil.', 404);
}

$companySlug = $company['slug'];

// 4. Opsiyonel kategori filtresi
$category = $_GET['category'] ?? null;

// 5. StorageService ile listele
$storage = new StorageService();
$result = $storage->listCompanyFiles($companySlug, $category);

if ($result['success']) {
    Response::success([
        'files' => $result['files'],
        'category' => $category,
        'company_slug' => $companySlug
    ]);
} else {
    Response::error($result['error'] ?? 'Dosyalar listelenemedi.', 500);
}
