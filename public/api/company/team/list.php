<?php
/**
 * [MODÜL: ŞİRKET EKİP LİSTESİ]
 * Amaç: Şirkete ait ekip üyelerini listeler.
 * Güvenlik: JWT + Ekip okuma izni (PERM_TEAM_READ)
 */

require_once __DIR__ . '/../../common.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_TEAM_READ);

// Ekip listesi (SQL bilgisi model katmanında, role JSON decode dahil)
$companyUserModel = new CompanyUser();
$team = $companyUserModel->listByCompany($user['context']['company_id']);

Response::success(['data' => $team]);
