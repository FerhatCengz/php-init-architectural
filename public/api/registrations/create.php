<?php
/**
 * [MODÜL: ETKİNLİK KAYDI OLUŞTURMA]
 * Amaç: Aday etkinliğe kayıt olur (Public endpoint).
 * Güvenlik: Kontenjan kontrolü, mükerrer kayıt engeli
 */

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

// Güvenli: Adayın kimliğini JWT üzerinden alırız.
$user = requireAuth(['candidate']);
$candidateId = $user['id'];

$input = getJsonInput();

$valid = Validator::validate($input, [
    'event_id' => 'required'
]);

// Etkinlik kontrolü (SQL bilgisi model katmanında)
$eventModel = new Event();
$event = $eventModel->entity_readById($valid['event_id']);

if (!$event) {
    Response::error('Etkinlik bulunamadı.', 404);
}

if ($event['status'] !== 'YAYINDA') {
    Response::error('Bu etkinlik kayıtlara kapalı.', 400);
}

// Kontenjan kontrolü (SQL bilgisi model katmanında)
$regModel = new EventRegistration();

if ($event['quota'] > 0) {
    $currentCount = $regModel->countActiveRegistrations($valid['event_id']);
    if ($currentCount >= $event['quota']) {
        Response::error('Etkinlik kontenjanı dolmuştur.', 400);
    }
}

// Mükerrer kayıt kontrolü
if ($regModel->hasRegistration($valid['event_id'], $candidateId)) {
    Response::error('Bu etkinliğe zaten kayıtlısınız.', 409);
}

// Sözleşme Kabul Kontrolü
// Mühendislik Notu: Şirketin aktif 'event' veya 'both' tipli sözleşmeleri sorgulanır.
require_once __DIR__ . '/../../models/CompanyContract.php';
require_once __DIR__ . '/../../models/ContractAcceptance.php';

$contractModel = new CompanyContract();
$companyContracts = $contractModel->getActiveByCompanyId($event['company_id'], 'event');
$requiredContracts = array_filter($companyContracts, fn($c) => (bool) $c['is_required']);
$acceptedContractIds = $input['accepted_contracts'] ?? [];

if (!empty($requiredContracts)) {
    $requiredIds = array_column($requiredContracts, 'id');
    $missingContracts = array_diff($requiredIds, $acceptedContractIds);

    if (!empty($missingContracts)) {
        $missingDetails = array_values(array_filter($requiredContracts, fn($c) => in_array($c['id'], $missingContracts)));
        Response::error([
            'status'   => 'error',
            'code'     => 422,
            'message'  => 'Etkinliğe kayıt olmak için tüm zorunlu sözleşmeleri kabul etmeniz gerekmektedir.',
            'contracts' => $missingDetails
        ], 422);
    }

    // Güvenlik: Gönderilen ID'lerin gerçekten bu şirkete ait olduğunu doğrula
    $validContracts = $contractModel->getByIds($acceptedContractIds, $event['company_id']);
    if (count($validContracts) !== count($acceptedContractIds)) {
        Response::error('Geçersiz sözleşme ID tespit edildi.', 400);
    }
}

// Kayıt oluştur — Transaction ile atomic (sözleşme kabul kayıtları dahil)
$db = $regModel->getConnection();

try {
    $db->beginTransaction();

    $id = $regModel->createRegistration([
        'event_id' => $valid['event_id'],
        'candidate_id' => $candidateId
    ]);

    if (!$id) {
        throw new Exception('Etkinlik kaydı oluşturulamadı.');
    }

    // Sözleşme kabul kayıtlarını yaz (Hukuki kanıt)
    if (!empty($acceptedContractIds)) {
        $acceptanceModel = new ContractAcceptance();
        $ipAddress = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

        $acceptResult = $acceptanceModel->bulkAccept(
            $acceptedContractIds,
            $candidateId,
            'internal',
            null,     // application_id (etkinlik kaydı, ilan değil)
            $id,      // registration_id
            $ipAddress,
            $userAgent
        );

        if (!$acceptResult) {
            throw new Exception('Sözleşme kabul kayıtları oluşturulamadı.');
        }
    }

    $db->commit();
    Response::success(['id' => $id], 'Etkinlik kaydınız alınmıştır.', 201);

} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    if (strpos($e->getMessage(), 'Duplicate entry') !== false) {
        Response::error('Bu etkinliğe zaten kayıtlısınız.', 409);
    }
    Response::error($e->getMessage(), 500);
}
