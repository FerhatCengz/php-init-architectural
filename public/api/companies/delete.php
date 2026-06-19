<?php
// public/api/companies/delete.php

require_once __DIR__ . '/../common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
    Response::error('Method Not Allowed', 405);
}

$id = $_GET['id'] ?? null;
if (!$id) {
    Response::error('ID parametresi gereklidir.', 400);
}

$user = requireAuth();

// Security: Only SUPER_ADMIN can delete companies
if (!in_array('SUPER_ADMIN', $user['role'])) {
    Response::error('Bu işlemi yapmaya yetkiniz yok.', 403);
}

$model = new Company();
if ($model->entity_delete($id)) {
    Response::success(null, 'Şirket silindi.');
} else {
    Response::error('Silme başarısız.', 500);
}
