<?php
/**
 * [API: STORAGE UPLOAD]
 * Amaç: Şirket dosyası yükler (CDN'e)
 * Auth: Company (OWNER, ADMIN, RECRUITER)
 * Method: POST (multipart/form-data)
 * 
 * İzin Verilen Kategoriler ve Tipler:
 * - logos: jpg, png, webp
 * - covers: jpg, png, webp
 * - culture: jpg, png, webp, mp4, mov, avi
 * - jobs: jpg, png, webp, pdf, doc, docx
 * - events: jpg, png, webp, mp4, mov, avi
 * - documents: pdf, doc, docx, jpg, png, webp
 */
require_once __DIR__ . '/../common.php';

// 1. Auth kontrolü
$user = requireAuth();

// 2. Şirket kullanıcısı kontrolü
if (empty($user['context']['company_id'])) {
    Response::error('Bu endpoint sadece şirket hesapları içindir.', 403);
}

// 3. POST kontrolü
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// 4. Dosya kontrolü
if (empty($_FILES['file'])) {
    Response::error('Dosya yüklenmedi. "file" alanı gerekli.', 400);
}

// 5. Kategori kontrolü
$category = $_POST['category'] ?? 'documents';
$allowedCategories = ['logos', 'covers', 'culture', 'jobs', 'events', 'documents', 'speakers', 'awards', 'gallery'];

if (!in_array($category, $allowedCategories)) {
    Response::error('Geçersiz kategori. İzin verilenler: ' . implode(', ', $allowedCategories), 400);
}

// 6. Şirket slug'ını al
$companyId = $user['context']['company_id'];
$db = DbConnection::getInstance()->getConnection();
$stmt = $db->prepare("SELECT slug FROM companies WHERE id = ?");
$stmt->execute([$companyId]);
$company = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$company || empty($company['slug'])) {
    Response::error('Şirket bulunamadı veya slug tanımlı değil.', 404);
}

$companySlug = $company['slug'];

// 7. StorageService ile yükle
$async = (
    (isset($_GET['async']) && $_GET['async'] === 'true') ||
    (isset($_POST['async']) && $_POST['async'] === 'true')
);

$storage = new StorageService();
$result = $storage->uploadCompanyFile($companySlug, $category, $_FILES['file'], $async);

if ($result['success']) {
    if ($async) {
        Logger::info("[UPLOAD-ASYNC] Şirket '{$companySlug}' asenkron yükleme başlattı. Job: {$result['job_id']}");
        Response::success([
            'job_id' => $result['job_id'],
            'group_id' => $result['group_id'],
            'file_name' => $result['file_name'],
            'cdn_url' => $result['cdn_url'], // URL'i dön
            'status' => 'pending',
            'message' => 'Dosya yükleme arka planda başlatıldı. İlerlemeyi /api/storage/progress?group_id=' . $result['group_id'] . '&job_id=' . $result['job_id'] . ' adresinden takip edebilirsiniz.'
        ], 'Yükleme başlatıldı.');
    } else {
        Logger::info("[UPLOAD] Şirket '{$companySlug}' dosya yükledi: {$result['cdn_url']}");
        Response::success([
            'cdn_url' => $result['cdn_url'],
            'file_name' => $result['file_name'],
            'category' => $category
        ], 'Dosya başarıyla yüklendi.');
    }
} else {
    Response::error($result['error'], 400);
}
