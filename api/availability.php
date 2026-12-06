
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/response.php';

requireMethod('GET');

// Часовой пояс проекта

$timezone = new DateTimeZone('Europe/Moscow');

// Проверка ID помещения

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

// Проверка даты

$date = $_GET['date'] ?? '';

if (!is_string($date) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {

    errorResponse(
        'Укажите дату в формате YYYY-MM-DD',
        400
    );
}

$dateObject = DateTimeImmutable::createFromFormat(
    '!Y-m-d',
    $date,
    $timezone
);

if (!$dateObject ||
    $dateObject->format('Y-m-d') !== $date ||
    (int) $dateObject->format('Y') < 1000 ||
    $date === '9999-12-31') {

    errorResponse('Некорректная дата', 400);
}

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

    // Определяем день недели

    $dayOfWeek = (int) $dateObject->format('N');

    // Получаем рабочее расписание

    $stmt = $pdo->prepare(
        "SELECT start_time, end_time, is_working
         FROM schedules
         WHERE object_id = ?
         AND day_of_week = ?"
    );

    $stmt->execute([
        $objectId,
        $dayOfWeek
    ]);

    $schedule = $stmt->fetch();

    // Проверяем, является ли день рабочим

    if (!$schedule || !$schedule['is_working']) {

        successResponse([
            'object_id' => (int) $object['id'],
            'object_name' => $object['name'],
            'date' => $date,
            'is_working' => false,
            'slot_duration' => 30,
            'total_slots' => 0,
            'available_slots' => 0,
            'unavailable_slots' => 0,
            'slots' => []
        ], 'Помещение в этот день не работает');
    }

    // Границы выбранного дня

    $dayStart = $dateObject->format(
        'Y-m-d H:i:s'
    );

    $dayEnd = $dateObject
        ->modify('+1 day')
        ->format('Y-m-d H:i:s');

    // Получаем блокировки помещения

    $stmt = $pdo->prepare(
        "SELECT start_at, end_at
         FROM time_blocks
         WHERE object_id = ?
         AND start_at < ?
         AND end_at > ?"
    );

    $stmt->execute([
        $objectId,
        $dayEnd,
        $dayStart
    ]);

    $blocks = $stmt->fetchAll();

    // Получаем активные бронирования

    $stmt = $pdo->prepare(
        "SELECT start_at, end_at
         FROM bookings
         WHERE object_id = ?
         AND status IN ('pending', 'confirmed')
         AND start_at < ?
         AND end_at > ?"
    );

    $stmt->execute([
        $objectId,
        $dayEnd,
        $dayStart
    ]);

    $bookings = $stmt->fetchAll();

    // Определяем начало и конец рабочего дня

    $workStart = new DateTimeImmutable(
        $date . ' ' . $schedule['start_time'],
        $timezone
    );

    $workEnd = new DateTimeImmutable(
        $date . ' ' . $schedule['end_time'],
        $timezone
    );

    $now = new DateTimeImmutable(
        'now',
        $timezone
    );

    $slots = [];
    $availableCount = 0;

    $current = $workStart;

    // Формируем интервалы по 30 минут

    while ($current < $workEnd) {

        $slotEnd = $current->modify('+30 minutes');

        if ($slotEnd > $workEnd) {
            break;
        }

        $start = $current->format('Y-m-d H:i:s');
        $end = $slotEnd->format('Y-m-d H:i:s');

        $status = 'available';

        // Проверяем прошедшее время

        if ($current < $now) {
            $status = 'past';
        }

        // Проверяем пересечение с блокировками

        if ($status === 'available') {

            foreach ($blocks as $block) {

                if ($block['start_at'] < $end &&
                    $block['end_at'] > $start) {

                    $status = 'blocked';
                    break;
                }
            }
        }

        // Проверяем пересечение с бронированиями

        if ($status === 'available') {

            foreach ($bookings as $booking) {

                if ($booking['start_at'] < $end &&
                    $booking['end_at'] > $start) {

                    $status = 'booked';
                    break;
                }
            }
        }

        // Подсчитываем свободные интервалы

        if ($status === 'available') {
            $availableCount++;
        }

        // Добавляем интервал в массив

        $slots[] = [
            'start_time' => $current->format('H:i'),
            'end_time' => $slotEnd->format('H:i'),
            'start_at' => $start,
            'end_at' => $end,
            'status' => $status,
            'is_available' => $status === 'available'
        ];

        $current = $slotEnd;
    }

    // Возвращаем результат

    successResponse([
        'object_id' => (int) $object['id'],
        'object_name' => $object['name'],
        'date' => $date,
        'is_working' => true,
        'work_start' => $schedule['start_time'],
        'work_end' => $schedule['end_time'],
        'slot_duration' => 30,
        'total_slots' => count($slots),
        'available_slots' => $availableCount,
        'unavailable_slots' =>
            count($slots) - $availableCount,
        'slots' => $slots
    ], 'Доступность помещения получена');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения доступности помещения',
        500
    );
}
