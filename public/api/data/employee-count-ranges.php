<?php
require_once __DIR__ . '/../common.php';

// Şirket Çalışan Sayısı Aralıkları
$employeeCountRanges = [
    ["value" => "0-1"],
    ["value" => "1-10"],
    ["value" => "2-10"],
    ["value" => "11-50"],
    ["value" => "51-200"],
    ["value" => "201-500"],
    ["value" => "501-1.000"],
    ["value" => "501-1000"],
    ["value" => "1.001-5.000"],
    ["value" => "5.001-10.000"],
    ["value" => "1000+"],
    ["value" => "10.000+"]
];

Response::success($employeeCountRanges);
