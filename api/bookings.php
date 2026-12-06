
<?php

require_once __DIR__ . '/../config/auth.php';

requireMethod('POST');

// Часовой пояс проекта

$timezone = new DateTimeZone('Europe/Moscow');

// Отмена транзакции при ошибке

function bookingError(
    PDO $pdo,
    string $message,
    int $code = 400
): void {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    errorResponse($message, $code);
}

try {

    // Проверяем авторизацию

    $user = requireAuth();

    session_write_close();

    $data = getJsonInput();

    // Проверяем числовые поля

    foreach (['object_id', 'tariff_id', 'guest_count'] as $field) {

        if (!isset($data[$field]) ||
            !is_int($data[$field]) ||
            $data[$field] < 1 ||
            $data[$field] > 4294967295) {

            errorResponse(
                'Некорректное поле: ' . $field,
                400
            );
        }
    }

    // Проверяем текстовые поля

    foreach ([
        'start_at',
        'end_at',
        'contact_name',
        'contact_email',
        'contact_phone'
    ] as $field) {

        if (!isset($data[$field]) ||
            !is_string($data[$field]) ||
            trim($data[$field]) === '') {

            errorResponse(
                'Некорректное поле: ' . $field,
                400
            );
        }
    }

    $objectId = $data['object_id'];
    $tariffId = $data['tariff_id'];
    $guestCount = $data['guest_count'];

    $startAt = $data['start_at'];
    $endAt = $data['end_at'];

    $contactName = trim($data['contact_name']);
    $contactEmail = trim($data['contact_email']);
    $contactPhone = trim($data['contact_phone']);

    $comment = $data['comment'] ?? '';

    // Проверка контактных данных

    if (mb_strlen($contactName) < 2 ||
        mb_strlen($contactName) > 150) {

        errorResponse('Некорректное имя', 400);
    }

    if (!filter_var(
        $contactEmail,
        FILTER_VALIDATE_EMAIL
    ) || strlen($contactEmail) > 255) {

        errorResponse('Некорректный email', 400);
    }

    if (!preg_match(
        '/^\+?[0-9\s()-]{7,30}$/',
        $contactPhone
    ) ||
        strlen(preg_replace('/\D/', '', $contactPhone)) < 7 ||
        strlen(preg_replace('/\D/', '', $contactPhone)) > 15) {

        errorResponse('Некорректный телефон', 400);
    }

    if (!is_string($comment) ||
        mb_strlen($comment) > 500) {

        errorResponse(
            'Комментарий должен содержать не более 500 символов',
            400
        );
    }

    // Проверяем дату и время

    $format = 'Y-m-d H:i:s';

    if (!preg_match(
        '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
        $startAt
    ) || !preg_match(
        '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
        $endAt
    )) {
        errorResponse('Некорректный формат даты и времени', 400);
    }

    $start = DateTimeImmutable::createFromFormat(
        '!' . $format,
        $startAt,
        $timezone
    );

    $end = DateTimeImmutable::createFromFormat(
        '!' . $format,
        $endAt,
        $timezone
    );

    if (!$start || !$end ||
        $start->format($format) !== $startAt ||
        $end->format($format) !== $endAt ||
        (int) $start->format('Y') < 1000) {

        errorResponse(
            'Некорректная дата или время',
            400
        );
    }

    if ($start >= $end) {

        errorResponse(
            'Время окончания должно быть позже начала',
            400
        );
    }

    if ($start->format('Y-m-d') !==
        $end->format('Y-m-d')) {

        errorResponse(
            'Бронирование должно быть в пределах одного дня',
            400
        );
    }

    // Рассчитываем продолжительность

    $durationSeconds =
        $end->getTimestamp() -
        $start->getTimestamp();

    if ($durationSeconds % 1800 !== 0) {

        errorResponse(
            'Продолжительность должна быть кратна 30 минутам',
            400
        );
    }

    $duration = intdiv($durationSeconds, 60);

    $pdo = getDatabase();

    // Начинаем транзакцию

    $pdo->beginTransaction();

    // Блокируем запись помещения

    $stmt = $pdo->prepare(
        "SELECT id, name, capacity, is_active
         FROM objects
         WHERE id = ?
         FOR UPDATE"
    );

    $stmt->execute([$objectId]);

    $object = $stmt->fetch();

    if (!$object || !$object['is_active']) {

        bookingError(
            $pdo,
            'Помещение не найдено',
            404
        );
    }

    // Проверяем, не прошло ли выбранное время

    if ($start < new DateTimeImmutable('now', $timezone)) {

        bookingError(
            $pdo,
            'Нельзя бронировать прошедшее время'
        );
    }

    // Проверяем вместимость

    if ($guestCount > (int) $object['capacity']) {

        bookingError(
            $pdo,
            'Превышена вместимость помещения'
        );
    }

    // Получаем тариф

    $stmt = $pdo->prepare(
        "SELECT id, price_per_hour, min_duration
         FROM tariffs
         WHERE id = ?
         AND object_id = ?
         AND is_active = 1
         FOR UPDATE"
    );

    $stmt->execute([
        $tariffId,
        $objectId
    ]);

    $tariff = $stmt->fetch();

    if (!$tariff) {

        bookingError(
            $pdo,
            'Тариф не найден или недоступен',
            404
        );
    }

    // Проверяем минимальную длительность

    if ($duration < (int) $tariff['min_duration']) {

        bookingError(
            $pdo,
            'Минимальное время аренды: ' .
            $tariff['min_duration'] . ' минут'
        );
    }

    // Получаем рабочее расписание

    $dayOfWeek = (int) $start->format('N');

    $stmt = $pdo->prepare(
        "SELECT start_time, end_time, is_working
         FROM schedules
         WHERE object_id = ?
         AND day_of_week = ?
         FOR UPDATE"
    );

    $stmt->execute([
        $objectId,
        $dayOfWeek
    ]);

    $schedule = $stmt->fetch();

    if (!$schedule || !$schedule['is_working']) {

        bookingError(
            $pdo,
            'Помещение в этот день не работает',
            409
        );
    }

    $date = $start->format('Y-m-d');

    $workStart = new DateTimeImmutable(
        $date . ' ' . $schedule['start_time'],
        $timezone
    );

    $workEnd = new DateTimeImmutable(
        $date . ' ' . $schedule['end_time'],
        $timezone
    );

    // Проверяем рабочее время

    if ($start < $workStart || $end > $workEnd) {

        bookingError(
            $pdo,
            'Выбранное время находится вне рабочего расписания'
        );
    }

    // Проверяем соответствие интервалам календаря

    if (($start->getTimestamp() -
        $workStart->getTimestamp()) % 1800 !== 0) {

        bookingError(
            $pdo,
            'Выберите корректный 30-минутный интервал'
        );
    }

    // Проверяем блокировки

    $stmt = $pdo->prepare(
        "SELECT id
         FROM time_blocks
         WHERE object_id = ?
         AND start_at < ?
         AND end_at > ?
         LIMIT 1
         FOR UPDATE"
    );

    $stmt->execute([
        $objectId,
        $endAt,
        $startAt
    ]);

    if ($stmt->fetch()) {

        bookingError(
            $pdo,
            'Выбранное время заблокировано',
            409
        );
    }

    // Проверяем пересечение с бронированиями

    $stmt = $pdo->prepare(
        "SELECT id
         FROM bookings
         WHERE object_id = ?
         AND status IN ('pending', 'confirmed')
         AND start_at < ?
         AND end_at > ?
         LIMIT 1
         FOR UPDATE"
    );

    $stmt->execute([
        $objectId,
        $endAt,
        $startAt
    ]);

    if ($stmt->fetch()) {

        bookingError(
            $pdo,
            'Выбранное время уже забронировано',
            409
        );
    }

    // Рассчитываем стоимость в копейках

    $hourlyPrice = (float) $tariff['price_per_hour'];

    $hourlyKopecks = (int) round($hourlyPrice * 100);

    $totalKopecks = intdiv(
        $hourlyKopecks * $duration + 30,
        60
    );

    $totalPrice = $totalKopecks / 100;

    // Формируем уникальный номер

    $bookingNumber =
        'RF-' . strtoupper(bin2hex(random_bytes(6)));

    // Создаём бронирование

    $stmt = $pdo->prepare(
        "INSERT INTO bookings (
            booking_number,
            user_id,
            object_id,
            tariff_id,
            start_at,
            end_at,
            guest_count,
            contact_name,
            contact_email,
            contact_phone,
            hourly_price,
            total_price,
            status,
            comment
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, ?
        )"
    );

    $stmt->execute([
        $bookingNumber,
        $user['id'],
        $objectId,
        $tariffId,
        $startAt,
        $endAt,
        $guestCount,
        $contactName,
        $contactEmail,
        $contactPhone,
        $hourlyPrice,
        $totalPrice,
        'confirmed',
        $comment
    ]);

    $bookingId = (int) $pdo->lastInsertId();

    // Сохраняем историю статуса

    $stmt = $pdo->prepare(
        "INSERT INTO booking_status_history (
            booking_id,
            old_status,
            new_status,
            changed_by,
            comment
        ) VALUES (?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $bookingId,
        null,
        'confirmed',
        $user['id'],
        'Создание и подтверждение бронирования'
    ]);

    // Записываем действие в журнал

    $stmt = $pdo->prepare(
        "INSERT INTO action_logs (
            user_id,
            action_type,
            entity_type,
            entity_id,
            description,
            result
        ) VALUES (?, ?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $user['id'],
        'booking_create',
        'booking',
        $bookingId,
        'Создано бронирование ' . $bookingNumber,
        'success'
    ]);

    // Подтверждаем транзакцию

    $pdo->commit();

    // Возвращаем ответ

    successResponse([
        'id' => $bookingId,
        'booking_number' => $bookingNumber,
        'object_id' => $objectId,
        'object_name' => $object['name'],
        'tariff_id' => $tariffId,
        'start_at' => $startAt,
        'end_at' => $endAt,
        'duration_minutes' => $duration,
        'guest_count' => $guestCount,
        'hourly_price' => $hourlyPrice,
        'total_price' => $totalPrice,
        'status' => 'confirmed'
    ], 'Бронирование успешно создано', 201);

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {

        $pdo->rollBack();
    }

    error_log($e->getMessage());

    errorResponse(
        'Ошибка создания бронирования',
        500
    );
}
