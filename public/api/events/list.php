<?php
// public/api/events/list.php

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('Method Not Allowed', 405);
}

$params = $_GET;
if (empty($params['status'])) {
    $params['status'] = 'YAYINDA';
}

$pinContext = strtoupper(trim((string) ($params['pin_context'] ?? 'VITRIN')));
if (!in_array($pinContext, ['PANEL', 'VITRIN'], true)) {
    $pinContext = 'VITRIN';
}
$params['pin_context'] = $pinContext;

$model = new Event();
$result = $model->searchAndPaginate($params);

Response::success($result);
