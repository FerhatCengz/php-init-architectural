<?php
require_once __DIR__ . '/../common.php';

// Şirket Departmanları / İlan Kategorileri
$departments = [
    ["value" => "Bilgi Teknolojileri (IT)"],
    ["value" => "Yazılım Geliştirme"],
    ["value" => "İnsan Kaynakları (HR)"],
    ["value" => "Pazarlama"],
    ["value" => "Satış"],
    ["value" => "Muhasebe ve Finans"],
    ["value" => "Operasyon"],
    ["value" => "Müşteri İlişkileri"],
    ["value" => "Hukuk"],
    ["value" => "Üretim ve İmalat"],
    ["value" => "Ar-Ge (Araştırma ve Geliştirme)"],
    ["value" => "Lojistik ve Tedarik Zinciri"],
    ["value" => "Yönetim"],
    ["value" => "Tasarım (UX/UI & Grafik)"],
    ["value" => "Kalite Güvence (QA)"],
    ["value" => "Halkla İlişkiler (PR)"],
    ["value" => "Veri Bilimi ve Analitik"]
];

Response::success($departments);
