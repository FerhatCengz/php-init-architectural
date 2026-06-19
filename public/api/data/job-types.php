<?php
require_once __DIR__ . '/../common.php';

$jobTypes = [
    ["value" => "Tam Zamanlı"],
    ["value" => "Yarı Zamanlı"],
    ["value" => "Staj"],
    ["value" => "Freelance"]
];

Response::success($jobTypes);
