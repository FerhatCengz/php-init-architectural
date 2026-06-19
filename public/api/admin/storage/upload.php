<?php
/**
 * Endpoint: POST /api/admin/storage/upload
 * Amaç: Admin panelinden belirli bir şirkete ait CDN dosyası yükler.
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/../companies/_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminAnyPermission(['companies.create', 'companies.update']);

if (empty($_FILES['file'])) {
    Response::error('Dosya yüklenmedi. "file" alanı gerekli.', 400);
}

$companyId = trim((string) ($_POST['companyId'] ?? $_POST['company_id'] ?? ''));
if ($companyId === '') {
    Response::error('Şirket ID zorunludur.', 422);
}

$category = trim((string) ($_POST['category'] ?? 'documents'));
$allowedCategories = ['logos', 'covers'];

if (!in_array($category, $allowedCategories, true)) {
    Response::error('Geçersiz kategori. İzin verilenler: ' . implode(', ', $allowedCategories), 422);
}

$db = DbConnection::getInstance()->getConnection();
$stmt = $db->prepare('SELECT slug FROM companies WHERE id = :id LIMIT 1');
$stmt->bindValue(':id', $companyId);
$stmt->execute();
$company = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$company || empty($company['slug'])) {
    Response::error('Şirket bulunamadı veya slug tanımlı değil.', 404);
}

$storage = new StorageService();
$result = $storage->uploadCompanyFile((string) $company['slug'], $category, $_FILES['file'], false);

if (!$result['success']) {
    Response::error($result['error'] ?? 'Dosya yüklenemedi.', 400);
}

Response::success([
    'cdn_url' => $result['cdn_url'],
    'file_name' => $result['file_name'],
    'category' => $category,
], 'Dosya başarıyla yüklendi.');
