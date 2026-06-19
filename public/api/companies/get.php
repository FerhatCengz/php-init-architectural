<?php
// public/api/companies/get.php

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

if (empty($_GET['id'])) {
    Response::error('ID parametresi zorunludur.', 400);
}

$model = new Company();
$data = $model->entity_readById($_GET['id']);

if (!$data) {
    Response::error('Şirket bulunamadı.', 404);
}

Response::success($data);
