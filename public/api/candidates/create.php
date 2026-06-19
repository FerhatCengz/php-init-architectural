<?php
// public/api/candidates/create.php

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('Method Not Allowed', 405);
}

$input = getJsonInput();
$rules = [
    'first_name' => 'required',
    'last_name' => 'required',
    'phone' => 'required',
    'email' => 'required|email',
    'university' => 'required',
    'department' => 'required',
    'grade' => 'required'
];

// Şifre varsa kuralları ekle
if (!empty($input['password'])) {
    $rules['password'] = 'min:6';
}

$valid = Validator::validate($input, $rules);

$model = new Candidate();
if ($model->findByEmail($valid['email'])) {
    Response::error('Bu e-posta adresi zaten kayıtlı.', 409);
}

// Şifre yoksa otomatik oluştur
$generatedPassword = null;
if (empty($input['password'])) {
    $generatedPassword = PasswordService::generateSecurePassword(10);
    $valid['password'] = $generatedPassword;
} else {
    $valid['password'] = $input['password'];
}

// Şifre hashleme
$valid['password_hash'] = password_hash($valid['password'], PASSWORD_BCRYPT);
unset($valid['password']);

$id = $model->entity_create($valid);
if ($id) {
    $responseData = ['id' => $id];

    // Eğer şifre otomatik oluşturulduysa yanıta ekle (veya e-posta ile gönderilmeli)
    if ($generatedPassword) {
        $responseData['generated_password'] = $generatedPassword;
        $responseData['message'] = 'Şifreniz otomatik oluşturuldu. Lütfen kaydedin.';
    }

    Response::success($responseData, 'Aday kaydı oluşturuldu.', 201);
}
Response::error('Hata oluştu.', 500);
