<?php
/**
 * [API: DIŞ KAYNAK ADAY SİLME]
 * Endpoint: POST /api/candidates/external-delete.php
 * 
 * Amaç: Şirkete ait external aday(lar)ı siler.
 * Güvenlik: JWT → company_id ile sahiplik kontrolü
 * 
 * Cascade Davranışı:
 *   - external_candidates silindiğinde, bağlı applications kayıtları da
 *     ON DELETE CASCADE ile otomatik silinir.
 *   - Bu davranış DB şemasında tanımlıdır.
 * 
 * Desteklenen Modlar:
 *   - Tekli silme: {"id": "..."}
 *   - Toplu silme: {"ids": ["...", "..."]}
 */

require_once __DIR__ . '/../common.php';

// ═══════════════════════════════════════════════════
// 1. AUTH & METHOD
// ═══════════════════════════════════════════════════
$user = AuthMiddleware::authorize(
    ['company'],
    ['admin', 'company_admin', 'recruiter']
    // 'user' rolü silme yetkisine sahip DEĞİL (güvenlik kararı)
);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$companyId = $user['context']['company_id'];
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_CANDIDATES);
$input = getJsonInput();

// ═══════════════════════════════════════════════════
// 2. ID LİSTESİ HAZIRLAMA
// ═══════════════════════════════════════════════════
$ids = [];

// Tekli silme modu
if (!empty($input['id']) && is_string($input['id'])) {
    $ids = [$input['id']];
}
// Toplu silme modu
elseif (!empty($input['ids']) && is_array($input['ids'])) {
    $ids = $input['ids'];
} else {
    Response::error('Silinecek aday ID\'si belirtilmedi. (id veya ids[] gerekli)', 422);
}

// ═══════════════════════════════════════════════════
// 3. ID VALİDASYON
// ═══════════════════════════════════════════════════
$guidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
$validIds = [];
$invalidCount = 0;

// Limit kontrolü (max 100 tekli silme)
$MAX_DELETE = 100;
if (count($ids) > $MAX_DELETE) {
    Response::error("Tek seferde en fazla {$MAX_DELETE} aday silinebilir.", 413);
}

foreach ($ids as $id) {
    if (is_string($id) && preg_match($guidPattern, trim($id))) {
        $validIds[] = trim($id);
    } else {
        $invalidCount++;
    }
}

if (empty($validIds)) {
    Response::error('Geçerli bir aday ID\'si bulunamadı.', 422);
}

// Unique IDs (mükerrer gönderim koruması)
$validIds = array_values(array_unique($validIds));

// ═══════════════════════════════════════════════════
// 4. SAHİPLİK KONTROLÜ + SİLME İŞLEMİ
// ═══════════════════════════════════════════════════
// Neden ayrı SELECT yapmıyoruz:
// DELETE sorgusu zaten WHERE company_id = ? koşulunu içeriyor.
// Başka şirkete ait ID gönderilse bile silinmez (rowCount = 0).
// Bu yaklaşım hem güvenli hem de performanslı.

$db = DbConnection::getInstance()->getConnection();

$placeholders = implode(',', array_fill(0, count($validIds), '?'));
$sql = "DELETE FROM external_candidates WHERE id IN ({$placeholders}) AND company_id = ?";

$params = array_merge($validIds, [$companyId]);

try {
    $db->beginTransaction();

    // [FIX] Silinmeden önce etkilenen iş ilanlarını bul (Count update için)
    // External candidate'e bağlı başvuruların job_id'lerini çek
    $affectedJobIds = [];
    if (!empty($validIds)) {
        $ph = implode(',', array_fill(0, count($validIds), '?'));
        $sqlJobs = "SELECT DISTINCT job_id FROM applications WHERE external_candidate_id IN ({$ph})";
        $stmtJobs = $db->prepare($sqlJobs);
        $stmtJobs->execute($validIds);
        $affectedJobIds = $stmtJobs->fetchAll(PDO::FETCH_COLUMN);
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $deletedCount = $stmt->rowCount();

    $db->commit();

    // [FIX] Job countlarını güncelle (Transaction dışı olabilir, kritik değil)
    if (!empty($affectedJobIds)) {
        require_once __DIR__ . '/../../models/Job.php';
        $jobModel = new Job();
        foreach ($affectedJobIds as $jid) {
            $jobModel->updateApplicationCount($jid);
        }
    }

    // Silinen ve silinemeyenlerin raporu
    $notFoundCount = count($validIds) - $deletedCount;

    Logger::info("[EXTERNAL_DELETE] Silme işlemi. Şirket: {$companyId}, Silinen: {$deletedCount}, Bulunamayan: {$notFoundCount}");

    Response::success([
        'deleted_count' => $deletedCount,
        'requested_count' => count($validIds),
        'not_found_count' => $notFoundCount,
        'invalid_id_count' => $invalidCount
    ], "{$deletedCount} aday ve bağlı başvuruları silindi.");

} catch (Exception $e) {
    $db->rollBack();
    Logger::error("[KRİTİK_HATA] External candidate silme hatası: " . $e->getMessage());
    Response::error('Silme sırasında bir hata oluştu.', 500);
}
