<?php
/**
 * [MODÜL: SÖZLEŞME SİLME (SOFT-DELETE)]
 * Amaç: Sözleşmeyi pasif hale getirir (hukuki kayıtlar silinmez).
 * Auth: Company (JWT zorunlu)
 * Method: POST
 * Querystring: ?id=UUID
 *
 * Mühendislik Notu (Hukuki Zorunluluk):
 *   Önce kayıt fiziksel silinmeye (Hard Delete) çalışılır. Ancak contract_acceptances 
 *   tablosundaki hukuki kabul kayıtları bu sözleşmeye FK (1451) ile bağlıysa 
 *   SQL hata fırlatır. Bu yakalanıp is_active = 0 yapılarak "Soft Delete" uygulanır.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$user = requireAuth();

if (empty($user['context']['company_id'])) {
    Response::error('Bu endpoint sadece şirket hesapları içindir.', 403);
}

$companyId = $user['context']['company_id'];
$contractId = trim($_GET['id'] ?? '');

if (empty($contractId)) {
    Response::error('Sözleşme ID gereklidir. (?id=UUID)', 400);
}

// Sözleşmenin bu şirkete ait olduğunu doğrula
$contractModel = new CompanyContract();
$existing = $contractModel->entity_readById($contractId);

if (!$existing || $existing['company_id'] !== $companyId) {
    Response::error('Sözleşme bulunamadı veya bu şirkete ait değil.', 404);
}

try {
    // Önce kaba kuvvet Hard-Delete deneriz
    $result = $contractModel->entity_delete($contractId);
    if (!$result) {
        throw new Exception("Veritabanı silme komutu başarısız döndü.");
    }
    
    Logger::info("[SÖZLEŞME] Fiziksel olarak kalıcı silindi. ID: {$contractId}, Şirket: {$companyId}");
    Response::success(null, 'Sözleşme kalıcı olarak silindi.');

} catch (\PDOException $e) {
    // MySQL 1451 veya SQLSTATE 23000: Yabancı Anahtar kısıtlaması ihlali (Foreign Key Constraint)
    if ($e->getCode() == '23000' || strpos($e->getMessage(), '1451') !== false) {
        // Soft-delete Fallback: Fiziksel silme yerine pasif yap
        $contractModel->entity_update($contractId, ['is_active' => 0]);
        Logger::info("[SÖZLEŞME] FK Hatası nedeniyle Pasif yapıldı (soft-delete). ID: {$contractId}, Şirket: {$companyId}");
        
        Response::success(null, 'Sözleşme daha önceki başvurularla bağlantılı olduğu için kalıcı olarak silinemedi, ancak başarıyla "Pasif" duruma alındı.');
    } else {
        Logger::error("[SÖZLEŞME] Silinemedi (Database Hatası). ID: {$contractId}, Hata: " . $e->getMessage());
        Response::error('Sözleşme silinirken beklemediğimiz bir veritabanı hatası oluştu.', 500);
    }
} catch (\Exception $e) {
    Logger::error("[SÖZLEŞME] Silinemedi (Genel Hata). ID: {$contractId}, Şirket: {$companyId}");
    Response::error('Sözleşme silme işlemi sırasında genel bir hata oluştu.', 500);
}
