
<?php

require_once __DIR__ . '/../../config/auth.php';

// Отмена транзакции при ошибке

function scheduleError(
    PDO $pdo,
    string $message,
    int $code = 400
): void {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    errorResponse($message, $code);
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

    // Проверяем права администратора

    $admin = requireAdmin();

    session_write_close();

    $pdo = getDatabase();

    $method = $_SERVER['REQUEST_METHOD'];

    // Проверяем HTTP-метод

    if (!in_array($method, ['GET', 'PUT'], true)) {

        header('Allow: GET, PUT');

        errorResponse(
            'Метод запроса не поддерживается',
            405
        );
    }

    // Проверяем ID помещения

    $objectId = filter_var(
        $_GET['object_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($objectId === false) {

        errorResponse(
            'Некорректный ID помещения',
            400
        );
    }

    // GET — получение расписания

    if ($method === 'GET') {

        $stmt = $pdo->prepare("
            SELECT id, name, is_active
            FROM objects
            WHERE id = ?
        ");

        $stmt->execute([$objectId]);

        $object = $stmt->fetch();

        if (!$object) {

            errorResponse(
                'Помещение не найдено',
                404
            );
        }

        $stmt = $pdo->prepare("
            SELECT
                id,
                object_id,
                day_of_week,
                start_time,
                end_time,
                is_working
            FROM schedules
            WHERE object_id = ?
            ORDER BY day_of_week ASC
        ");

        $stmt->execute([$objectId]);

        $schedules = $stmt->fetchAll();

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

        successResponse([
            'object_id' => $objectId,
            'object_name' => $object['name'],
            'object_is_active' =>
                (bool) $object['is_active'],
            'total' => count($schedules),
            'schedules' => $schedules
        ], 'Расписание помещения получено');
    }

    // PUT — изменение расписания

    $data = getJsonInput();

    // Проверяем день недели

    if (!isset($data['day_of_week']) ||
        !is_int($data['day_of_week']) ||
        $data['day_of_week'] < 1 ||
        $data['day_of_week'] > 7) {

        errorResponse(
            'Некорректный день недели',
            400
        );
    }

    // Проверяем рабочее состояние

    if (!isset($data['is_working']) ||
        !is_bool($data['is_working'])) {

        errorResponse(
            'Некорректное состояние рабочего дня',
            400
        );
    }

    // Проверяем время

    foreach (['start_time', 'end_time'] as $field) {

        if (!isset($data[$field]) ||
            !is_string($data[$field]) ||
            !preg_match(
                '/^(?:[01][0-9]|2[0-3]):(?:00|30)(?::00)?$/D',
                $data[$field]
            )) {

            errorResponse(
                'Некорректное время: ' . $field,
                400
            );
        }
    }

    $dayOfWeek = $data['day_of_week'];

    $startTime =
        substr($data['start_time'], 0, 5) . ':00';

    $endTime =
        substr($data['end_time'], 0, 5) . ':00';

    $isWorking = $data['is_working'] ? 1 : 0;

    if ($startTime >= $endTime) {

        errorResponse(
            'Время закрытия должно быть позже открытия',
            400
        );
    }

    // Начинаем транзакцию

    $pdo->beginTransaction();

    // Блокируем запись помещения

    $stmt = $pdo->prepare("
        SELECT id, name
        FROM objects
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->execute([$objectId]);

    $object = $stmt->fetch();

    if (!$object) {

        scheduleError(
            $pdo,
            'Помещение не найдено',
            404
        );
    }

    // Получаем текущее расписание

    $stmt = $pdo->prepare("
        SELECT id
        FROM schedules
        WHERE object_id = ?
        AND day_of_week = ?
        FOR UPDATE
    ");

    $stmt->execute([
        $objectId,
        $dayOfWeek
    ]);

    $schedule = $stmt->fetch();

    if (!$schedule) {

        scheduleError(
            $pdo,
            'Расписание не найдено',
            404
        );
    }

    // Получаем текущее время

    $timezone = new DateTimeZone(
        'Europe/Moscow'
    );

    $now = new DateTimeImmutable(
        'now',
        $timezone
    );

    // Проверяем конфликт с бронированиями

    $stmt = $pdo->prepare("
        SELECT id, booking_number
        FROM bookings
        WHERE object_id = ?
        AND status IN ('pending', 'confirmed')
        AND end_at > ?
        AND WEEKDAY(start_at) + 1 = ?
        AND (
            ? = 0
            OR TIME(start_at) < ?
            OR TIME(end_at) > ?
            OR MOD(
                TIME_TO_SEC(TIME(start_at))
                - TIME_TO_SEC(?),
                1800
            ) <> 0
        )
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->execute([
        $objectId,
        $now->format('Y-m-d H:i:s'),
        $dayOfWeek,
        $isWorking,
        $startTime,
        $endTime,
        $startTime
    ]);

    $conflict = $stmt->fetch();

    if ($conflict) {

        scheduleError(
            $pdo,
            'Расписание конфликтует с бронированием ' .
            $conflict['booking_number'],
            409
        );
    }

    // Обновляем расписание

    $stmt = $pdo->prepare("
        UPDATE schedules
        SET
            start_time = ?,
            end_time = ?,
            is_working = ?
        WHERE object_id = ?
        AND day_of_week = ?
    ");

    $stmt->execute([
        $startTime,
        $endTime,
        $isWorking,
        $objectId,
        $dayOfWeek
    ]);

    // Добавляем запись в журнал действий

    $stmt = $pdo->prepare("
        INSERT INTO action_logs
        (
            user_id,
            action_type,
            entity_type,
            entity_id,
            description,
            result
        )
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $admin['id'],
        'schedule_update',
        'schedule',
        $schedule['id'],
        'Изменено расписание помещения ' .
        $object['name'] . ': ' .
        $days[$dayOfWeek],
        'success'
    ]);

    // Подтверждаем транзакцию

    $pdo->commit();

    successResponse([
        'id' => (int) $schedule['id'],
        'object_id' => $objectId,
        'object_name' => $object['name'],
        'day_of_week' => $dayOfWeek,
        'day_name' => $days[$dayOfWeek],
        'start_time' => $startTime,
        'end_time' => $endTime,
        'is_working' => (bool) $isWorking
    ], 'Расписание успешно изменено');

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {

        $pdo->rollBack();
    }

    error_log($e->getMessage());

    errorResponse(
        'Ошибка управления расписанием',
        500
    );
}
