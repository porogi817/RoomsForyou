
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/response.php';

requireMethod('GET');

try {
    $pdo = getDatabase();

    $pdo->query("SELECT 1");

    successResponse([
        'project' => 'RoomsForyou',
        'version' => '1.0',
        'api' => 'working',
        'database' => 'connected'
    ], 'API работает успешно');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка подключения к базе данных',
        500
    );
}
