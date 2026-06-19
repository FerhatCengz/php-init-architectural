<?php
/**
 * [MODÜL: ŞİRKET OLUŞTURMA]
 * Amaç: Yeni şirket ve OWNER kullanıcısı oluşturur.
 * Güvenlik: Transaction ile atomik işlem. Duplicate entry kontrolü.
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();

$valid = Validator::validate($input, [
    'name' => 'required',
    'email' => 'required|email',
    'slug' => 'required|min:3',
    'password' => 'required|min:6'
]);

// Şirket + OWNER oluştur (Transaction ve SQL bilgisi model katmanında)
$companyModel = new Company();

try {
    $result = $companyModel->createWithOwner(
        ['name' => $valid['name'], 'slug' => $valid['slug']],
        ['email' => $valid['email'], 'password' => $valid['password'], 'name' => $valid['name'] . ' Yöneticisi']
    );

    Response::success(
        ['id' => $result['company_id'], 'user_id' => $result['user_id']],
        'Şirket ve Yönetici hesabı oluşturuldu.',
        201
    );

} catch (Exception $e) {
    $msg = $e->getMessage();
    $logId = time();
    Logger::error("Company Create Error (Ref: $logId): " . $msg);

    if (strpos($msg, 'Duplicate entry') !== false) {
        Response::error('Bu e-posta veya slug zaten kullanımda.', 409);
    }

    Response::error("Kayıt işlemi sırasında bir hata oluştu. (Ref: $logId)", 500);
}
