<?php
require_once __DIR__ . '/../common.php';

// Çalışma Modelleri (Work Models)
$workModels = [
    ["value" => "Ofis"],
    ["value" => "Hibrit"],
    ["value" => "Uzaktan"]
];

Response::success($workModels);
