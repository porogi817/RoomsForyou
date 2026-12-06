
<?php

require_once __DIR__ . '/../../config/auth.php';

requireMethod('GET');

try {

    $admin = requireAdmin();

    successResponse([
        'id' => $admin['id'],
        'full_name' => $admin['full_name'],
        'email' => $admin['email'],
        'role' => $admin['role'],
        'admin_access' => true
    ], 'Доступ к панели администратора разрешён');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка проверки прав доступа',
        500
    );
}
