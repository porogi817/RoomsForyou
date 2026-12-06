
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/response.php';

requireMethod('GET');

// Проверка идентификатора помещения

$objectId = filter_var(
    $_GET['object_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($objectId === false) {
    errorResponse(
        'Укажите корректный ID помещения',
        400
    );
}

// Названия дней недели

$days = [
    1 => 'Понедельник',
    2 => 'Вторник',
    3 => 'Среда',
    4 => 'Четверг',
    5 => 'Пятница',
    6 => 'Суббота',
    7 => 'Воскресенье'
];

try {

    $pdo = getDatabase();

    // Проверяем существование помещения

    $stmt = $pdo->prepare(
        "SELECT id, name
         FROM objects
         WHERE id = ?
         AND is_active = 1"
    );

    $stmt->execute([$objectId]);

    $object = $stmt->fetch();

    if (!$object) {
        errorResponse(
            'Помещение не найдено',
            404
        );
    }

    // Получаем рабочее расписание

    $stmt = $pdo->prepare(
        "SELECT
            id,
            object_id,
            day_of_week,
            start_time,
            end_time,
            is_working
        FROM schedules
        WHERE object_id = ?
        ORDER BY day_of_week ASC"
    );

    $stmt->execute([$objectId]);

    $schedules = $stmt->fetchAll();

    // Преобразуем данные

    foreach ($schedules as &$schedule) {

        $schedule['id'] =
            (int) $schedule['id'];

        $schedule['object_id'] =
            (int) $schedule['object_id'];

        $schedule['day_of_week'] =
            (int) $schedule['day_of_week'];

        $schedule['day_name'] =
            $days[$schedule['day_of_week']];

        $schedule['is_working'] =
            (bool) $schedule['is_working'];
    }

    unset($schedule);

    // Формируем ответ

    successResponse([
        'object_id' => (int) $object['id'],
        'object_name' => $object['name'],
        'total' => count($schedules),
        'schedules' => $schedules
    ], 'Расписание помещения получено');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения расписания',
        500
    );
}
