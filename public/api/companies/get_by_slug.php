<?php
// public/api/companies/get_by_slug.php

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

if (empty($_GET['slug'])) {
    Response::error('Slug parametresi zorunludur.', 400);
}

$slug = $_GET['slug'];
$model = new Company();
$data = $model->getBySlug($slug);

if (!$data) {
    Response::error('Şirket bulunamadı.', 404);
}

Response::success($data);
