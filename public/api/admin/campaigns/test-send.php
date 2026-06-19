<?php
/**
 * Kampanya Test Gönderimi
 *
 * Kampanyayı başlatmadan önce tek bir hedefe test mesajı gönderir.
 * variable_mode ile değişkenlerin fallback veya önizlenen aday verisiyle çözüleceği açıkça seçilir.
 *
 * POST /api/admin/campaigns/test-send
 * {
 *   channel           : 'sms' | 'email'
 *   target            : '905XXXXXXXXX' | 'email@example.com'
 *   body              : string
 *   subject?          : string  (email için)
 *   variable_mode?    : 'fallback' | 'candidate' (default: fallback)
 *   fallbackVariables?: { ad?, soyad?, universite?, bolum?, sinif? }
 *   smsSettings?      : { optOutChecked?, optOutText?, b000Checked? }
 *   candidate_data?   : { firstName?, lastName?, email?, phone?, university?, department?, grade?, variables? }
 *   sender_account_id : number
 *   sender_header_id? : number|null
 *   from_local_part?  : string      // email için zorunlu
 *   from_domain?      : string|null // email için tek domain varsa otomatik tamamlanır
 *   from_name?        : string
 * }
 *
 * Ek dosya varsa multipart/form-data:
 *   payload       : Yukarıdaki JSON sözleşmesinin string hali
 *   attachments[]: E-posta test ek dosyaları
 */

require_once __DIR__ . '/../../common.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/../../../services/SMS/SmsManager.php';
require_once __DIR__ . '/../../../services/Mail/MailManager.php';
require_once __DIR__ . '/../../../services/Providers/SenderAccountRepository.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

AuthMiddleware::requireAdminAnyPermission(['notifications.smsSend', 'notifications.mailSend']);

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$isMultipart = str_contains($contentType, 'multipart/form-data');
$input = $isMultipart
    ? campaignReadMultipartPayload('payload', 'Test gönderimi')
    : getJsonInput();

if (!is_array($input)) {
    Response::error('Geçersiz test gönderimi payload formatı.', 422);
}

$channel         = trim((string) ($input['channel'] ?? ''));
$target          = trim((string) ($input['target']  ?? ''));
$body            = (string) ($input['body']           ?? '');
$variableMode    = trim((string) ($input['variable_mode'] ?? 'fallback'));
// Opsiyonel: kampanya kurulumunda seçili hesap/başlığı test'te de kullan.
$senderAccountId = (int)   ($input['sender_account_id'] ?? 0);
$senderHeaderId  = isset($input['sender_header_id']) && $input['sender_header_id'] !== null
    ? (int) $input['sender_header_id']
    : null;
// E-posta için kullanıcı tarafından parçalı verilen gönderici bilgisi.
$fromLocalPart   = trim((string) ($input['from_local_part'] ?? ''));
$fromDomain      = strtolower(trim((string) ($input['from_domain'] ?? '')));
$fromNameInput   = trim((string) ($input['from_name'] ?? ''));

if (!in_array($channel, ['sms', 'email'], true)) {
    Response::error('"channel" sms veya email olmalıdır.', 422);
}
if ($target === '') {
    Response::error('"target" alanı zorunludur.', 422);
}
if (trim($body) === '') {
    Response::error('"body" alanı zorunludur.', 422);
}
if (!in_array($variableMode, ['fallback', 'candidate'], true)) {
    Response::error('"variable_mode" fallback veya candidate olmalıdır.', 422);
}

$fallbacks    = (array) ($input['fallbackVariables'] ?? []);
$smsSettings  = (array) ($input['smsSettings']       ?? []);

$mailOptions = [];
if ($channel === 'email' && $isMultipart && !empty($_FILES['attachments'])) {
    $attachments = processCampaignUploadedAttachments($_FILES['attachments']);
    if (!empty($attachments)) {
        $mailOptions['attachments'] = $attachments;
    }
}

// Dinamik test modu seçildiyse kullanıcı özellikle önizlenen adayı test etmek istiyordur.
// Bu durumda aday datası olmadan fallback'e sessizce düşmek yanıltıcı olur.
$rawCandidateInput = $input['candidate_data'] ?? null;
if ($variableMode === 'candidate' && !is_array($rawCandidateInput)) {
    Response::error('"candidate" değişken modu için "candidate_data" zorunludur.', 422);
}

$candidateInput = $variableMode === 'candidate' ? (array) $rawCandidateInput : [];
$candidate = [
    'firstName'  => (string) ($candidateInput['firstName']  ?? ''),
    'lastName'   => (string) ($candidateInput['lastName']   ?? ''),
    'email'      => (string) ($candidateInput['email']      ?? ''),
    'phone'      => (string) ($candidateInput['phone']      ?? ''),
    'university' => (string) ($candidateInput['university'] ?? ''),
    'department' => (string) ($candidateInput['department'] ?? ''),
    'grade'      => (string) ($candidateInput['grade']      ?? ''),
    'variables'  => isset($candidateInput['variables']) && is_array($candidateInput['variables'])
        ? $candidateInput['variables']
        : [],
];

// Değişkenleri aday verisi + fallback ile çöz
$resolvedBody = resolveCampaignVariables($body, $candidate, $fallbacks);

// ─── SMS Testi ────────────────────────────────────────────────────────────────

if ($channel === 'sms') {
    $finalMessage = buildFinalSmsMessage($resolvedBody, $smsSettings);

    // Hesap-bağlı SmsManager: ID verildiyse onu kullan, verilmediyse varsayılan hesap.
    $senderRepo = new SenderAccountRepository();
    $sms        = $senderAccountId > 0
        ? SmsManager::forAccount($senderAccountId, $senderRepo)
        : SmsManager::default($senderRepo);

    // Başlık çözümü: ID verildiyse string'e çevir; yoksa hesabın default'unu kullan.
    $headerOptions = [];
    if ($senderHeaderId !== null) {
        try {
            $headerObj = $senderRepo->findHeaderById($senderHeaderId);
            $headerOptions['header'] = $headerObj->header;
        } catch (RuntimeException $e) {
            Response::error('Seçilen SMS başlığı bulunamadı.', 404);
        }
    }

    $result = $sms->send($target, $finalMessage, $headerOptions);

    if (!$result['success']) {
        Response::error($result['error'] ?? 'Test SMS gönderilemedi.', 502, $result);
    }

    Response::success(['dlr_id' => $result['dlr_id'] ?? null], 'Test SMS başarıyla gönderildi.');
}

// ─── E-posta Testi ────────────────────────────────────────────────────────────

if ($channel === 'email') {
    if (!filter_var($target, FILTER_VALIDATE_EMAIL)) {
        Response::error('Geçersiz e-posta adresi.', 422);
    }

    $subject        = (string) ($input['subject'] ?? 'Test: Kampanya Önizlemesi');
    $resolvedSubject = resolveCampaignVariables($subject, $candidate, $fallbacks);

    if ($senderAccountId <= 0) {
        Response::error('"sender_account_id" zorunludur (gönderici hesabı seçilmedi).', 422);
    }

    $senderRepo = new SenderAccountRepository();
    try {
        $account = $senderRepo->findById($senderAccountId);
    } catch (RuntimeException $e) {
        Response::error('Seçilen gönderici hesabı bulunamadı.', 404);
    }
    if ($account->channel !== 'email') {
        Response::error("Seçilen hesap 'email' kanalı için kullanılamaz (hesap kanalı: {$account->channel}).", 422);
    }
    if (!$account->isActive) {
        Response::error('Seçilen gönderici hesabı pasif durumda.', 422);
    }

    // Hesap-bağlı MailManager: test gönderimi de kampanya gönderimiyle aynı hesabı kullanır.
    $mail = new MailManager($account);

    // E-posta gönderici bilgisi create.php ile aynı kurallarla doğrulanır.
    $rawDomains = $account->config['Domains'] ?? [];
    if (is_string($rawDomains) && $rawDomains !== '') {
        $rawDomains = [$rawDomains];
    }
    $verifiedDomains = array_values(array_filter(array_map(
        static fn($d) => strtolower(trim((string) $d)),
        (array) $rawDomains
    )));

    if (empty($verifiedDomains)) {
        Response::error('Bu hesabın doğrulanmış (verified) domain tanımı yok.', 422);
    }
    if ($fromLocalPart === '' || !preg_match('/^[A-Za-z0-9._+-]+$/', $fromLocalPart)) {
        Response::error('"from_local_part" geçerli bir e-posta öncesi olmalıdır (sadece harf, rakam, .+-_).', 422);
    }
    if ($fromDomain === '') {
        if (count($verifiedDomains) === 1) {
            $fromDomain = $verifiedDomains[0];
        } else {
            Response::error('Bu hesapta birden fazla domain var; lütfen "from_domain" seçin.', 422);
        }
    }
    if (!in_array($fromDomain, $verifiedDomains, true)) {
        Response::error('"from_domain" hesabın verified domain listesinde değil.', 422);
    }

    $mailOptions['fromEmail'] = $fromLocalPart . '@' . $fromDomain;
    if ($fromNameInput !== '') {
        $mailOptions['fromName'] = $fromNameInput;
    }

    // Not: AWS SES rate limiti AwsSesDriver içinde send() çağrısında otomatik uygulanır.
    // Eşzamanlı kampanya çalışsa bile aynı sender_account için flock'lu limiter slot
    // sırasına sokar; burada ek bekleme gerekmez.
    $result = $mail->send($target, $resolvedSubject ?: 'Test: Kampanya Önizlemesi', $resolvedBody, $mailOptions);

    if (!$result['success']) {
        Response::error($result['error'] ?? 'Test e-postası gönderilemedi.', 502, $result);
    }

    Response::success([], 'Test e-postası başarıyla gönderildi.');
}
