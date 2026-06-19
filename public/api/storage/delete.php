<?php
/**
 * [API: STORAGE DELETE]
 * Amaç: Şirketin CDN dosyasını siler
 * Auth: Company (OWNER, ADMIN)
 * Method: DELETE veya POST
 */
require_once __DIR__ . '/../common.php';

// 1. Auth kontrolü
$user = requireAuth();

// 2. Şirket kullanıcısı kontrolü
if (empty($user['context']['company_id'])) {
    Response::error('Bu endpoint sadece şirket hesapları içindir.', 403);
}

// 3. Yetki kontrolü (sadece OWNER ve ADMIN silebilir)
$role = $user['context']['role'] ?? '';
if (!in_array($role, ['OWNER', 'ADMIN'])) {
    Response::error('Dosya silme yetkisi sadece OWNER ve ADMIN kullanıcılara aittir.', 403);
}

// 4. Request body al
$input = json_decode(file_get_contents('php://input'), true) ?? [];
$filePath = $input['file_path'] ?? $input['cdn_url'] ?? null;

if (empty($filePath)) {
    Response::error('file_path veya cdn_url gerekli.', 400);
}

// 5. Şirket slug'ını al ve dosyanın o şirkete ait olduğunu doğrula
$companyId = $user['context']['company_id'];
$db = DbConnection::getInstance()->getConnection();
$stmt = $db->prepare("SELECT slug FROM companies WHERE id = ?");
$stmt->execute([$companyId]);
$company = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$company || empty($company['slug'])) {
    Response::error('Şirket bulunamadı.', 404);
}

$companySlug = $company['slug'];

// 6. Güvenlik: Dosya bu şirkete mi ait?
// CDN URL veya path içinde şirket slug'ı olmalı
if (strpos($filePath, "/companies/{$companySlug}/") === false) {
    Logger::error("[SECURITY] Yetkisiz dosya silme denemesi. Şirket: {$companySlug}, Path: {$filePath}");
    Response::error('Bu dosya size ait değil.', 403);
}

// 7. StorageService ile sil
$storage = new StorageService();
$result = $storage->deleteFile($filePath);

if ($result['success']) {
    Logger::info("[DELETE] Şirket '{$companySlug}' dosya sildi: {$filePath}");
    Response::success(null, 'Dosya başarıyla silindi.');
} else {
    Response::error($result['error'] ?? 'Dosya silinemedi.', 500);
}
