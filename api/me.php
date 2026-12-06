
<?php

require_once __DIR__ . '/../config/auth.php';

requireMethod('GET');

try {

    $user = requireAuth();

    successResponse(
        $user,
        'Данные пользователя получены'
    );

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения данных пользователя',
        500
    );
}
