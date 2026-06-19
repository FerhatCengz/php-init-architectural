<?php
// public/api/companies/list.php

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

// Parametreleri al (route param hariç)
$params = $_GET;

$model = new Company();
$result = $model->searchAndPaginate($params);

Response::success($result);
