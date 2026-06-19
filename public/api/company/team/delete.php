<?php
// public/api/company/team/delete.php

require_once __DIR__ . '/../../common.php';

$user = AuthMiddleware::hasPermission(RoleManager::PERM_TEAM_MANAGE);

$input = getJsonInput();
if (empty($input['id'])) {
    Response::error('ID gerekli.', 400);
}

$model = new CompanyUser();
$member = $model->entity_readById($input['id']);

if (!$member) {
    Response::error('Kullanıcı bulunamadı.', 404);
}

// Güvenlik: Sadece kendi şirketinden silme
if ($member['company_id'] !== $user['context']['company_id']) {
    Response::error('Bu işlem için yetkiniz yok.', 403);
}

// Kendini silemez
if ($member['id'] === $user['id']) {
    Response::error('Kendi hesabınızı buradan silemezsiniz.', 400);
}

if ($model->entity_delete($input['id'])) {
    Response::success(null, 'Takım üyesi silindi.');
} else {
    Response::error('Silme başarısız.', 500);
}
