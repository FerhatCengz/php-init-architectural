<?php
// public/api/jobs/delete.php
require_once __DIR__ . '/../common.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE')
    Response::error('405', 405);

$id = $_GET['id'] ?? null;
if (!$id)
    Response::error('ID gerekli', 400);

$user = AuthMiddleware::hasPermission(RoleManager::PERM_JOB_MANAGE);
// Hesap turu yetenek kapisi (kulup kisiti, default-deny). Tur DB den canli cozulur.
AuthMiddleware::requireCompanyCapability(CompanyCapabilities::CAP_JOB);

$db = DbConnection::getInstance()->getConnection();
$stmt = $db->prepare("SELECT company_id FROM jobs WHERE id = :id");
$stmt->execute([':id' => $id]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$job) {
    Response::error('İlan bulunamadı', 404);
}

// Security: Allow if SUPER_ADMIN or Owner
if (!in_array('SUPER_ADMIN', $user['role']) && $job['company_id'] !== $user['context']['company_id']) {
    Response::error('Bu ilanı silme yetkiniz yok', 403);
}

$model = new Job();
if ($model->entity_delete($id))
    Response::success(null, 'İlan silindi');
Response::error('Hata', 500);
