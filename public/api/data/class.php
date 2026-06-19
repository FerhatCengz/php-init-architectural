<?php
require_once __DIR__ . '/../common.php';

$departments = [
    ["value" => "Hazırlık"],
    ["value" => "1. Sınıf"],
    ["value" => "2. Sınıf"],
    ["value" => "3. Sınıf"],
    ["value" => "4. Sınıf"],
    ["value" => "Mezun"],
    ["value" => "Yüksek Lisans"],
    ["value" => "Doktora"],
    ["value" => "Diğer"],

];
Response::success($departments);
