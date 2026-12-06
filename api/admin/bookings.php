
<?php

require_once __DIR__ . '/../../config/auth.php';

// Отмена транзакции при ошибке

function adminBookingError(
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

    // Проверяем права администратора

    $admin = requireAdmin();

    session_write_close();

    $pdo = getDatabase();

    $method = $_SERVER['REQUEST_METHOD'];

    $timezone = new DateTimeZone('Europe/Moscow');

    $statuses = [
        'pending',
        'confirmed',
        'cancelled',
        'completed'
    ];

    if (!in_array($method, ['GET', 'PUT'], true)) {

        header('Allow: GET, PUT');

        errorResponse(
            'Метод запроса не поддерживается',
            405
        );
    }

    // GET — получение всех бронирований

    if ($method === 'GET') {

        $sql = "
            SELECT
                b.id,
                b.booking_number,
                b.user_id,
                u.full_name AS user_name,
                u.email AS user_email,
                b.object_id,
                o.name AS object_name,
                b.tariff_id,
                t.name AS tariff_name,
                b.start_at,
                b.end_at,

                TIMESTAMPDIFF(
                    MINUTE,
                    b.start_at,
                    b.end_at
                ) AS duration_minutes,

                b.guest_count,
                b.contact_name,
                b.contact_email,
                b.contact_phone,
                b.hourly_price,
                b.total_price,
                b.status,
                b.comment,
                b.created_at

            FROM bookings b

            INNER JOIN users u
                ON b.user_id = u.id

            INNER JOIN objects o
                ON b.object_id = o.id

            INNER JOIN tariffs t
                ON b.tariff_id = t.id

            WHERE 1 = 1
        ";

        $params = [];

        // Фильтр по статусу

        $status = $_GET['status'] ?? 'all';

        if ($status !== 'all') {

            if (!in_array($status, $statuses, true)) {

                errorResponse(
                    'Некорректный статус',
                    400
                );
            }

            $sql .= " AND b.status = ?";

            $params[] = $status;
        }

        // Фильтр по помещению

        if (isset($_GET['object_id'])) {

            $objectId = filter_var(
                $_GET['object_id'],
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            if ($objectId === false) {

                errorResponse(
                    'Некорректный ID помещения',
                    400
                );
            }

            $sql .= " AND b.object_id = ?";

            $params[] = $objectId;
        }

        // Фильтр по дате

        if (isset($_GET['date'])) {

            $date = $_GET['date'];

            if (!is_string($date) ||
                !preg_match(
                    '/^\d{4}-\d{2}-\d{2}$/D',
                    $date
                )) {

                errorResponse(
                    'Некорректный формат даты',
                    400
                );
            }

            $dateObject =
                DateTimeImmutable::createFromFormat(
                    '!Y-m-d',
                    $date,
                    $timezone
                );

            if (!$dateObject ||
                $dateObject->format('Y-m-d') !== $date ||
                (int) $dateObject->format('Y') < 1000 ||
                $date === '9999-12-31') {

                errorResponse(
                    'Некорректная дата',
                    400
                );
            }

            $sql .= "
                AND b.start_at >= ?
                AND b.start_at < ?
            ";

            $params[] = $dateObject->format(
                'Y-m-d H:i:s'
            );

            $params[] = $dateObject
                ->modify('+1 day')
                ->format('Y-m-d H:i:s');
        }

        $sql .= "
            ORDER BY b.created_at DESC, b.id DESC
        ";

        $stmt = $pdo->prepare($sql);

        $stmt->execute($params);

        $bookings = $stmt->fetchAll();

        // Преобразуем числовые данные

        foreach ($bookings as &$booking) {

            foreach ([
                'id',
                'user_id',
                'object_id',
                'tariff_id',
                'duration_minutes',
                'guest_count'
            ] as $field) {

                $booking[$field] =
                    (int) $booking[$field];
            }

            $booking['hourly_price'] =
                (float) $booking['hourly_price'];

            $booking['total_price'] =
                (float) $booking['total_price'];
        }

        unset($booking);

        successResponse([
            'total' => count($bookings),
            'bookings' => $bookings
        ], 'Список бронирований получен');
    }

    // PUT — изменение статуса бронирования

    $bookingId = filter_var(
        $_GET['id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($bookingId === false) {

        errorResponse(
            'Некорректный ID бронирования',
            400
        );
    }

    $data = getJsonInput();

    $newStatus = $data['status'] ?? '';

    $comment = $data['comment'] ?? '';

    if (!in_array(
        $newStatus,
        ['confirmed', 'cancelled', 'completed'],
        true
    )) {

        errorResponse(
            'Недопустимый новый статус',
            400
        );
    }

    if (!is_string($comment) ||
        mb_strlen($comment) > 255) {

        errorResponse(
            'Некорректный комментарий',
            400
        );
    }

    // Определяем помещение бронирования

    $stmt = $pdo->prepare("
        SELECT object_id
        FROM bookings
        WHERE id = ?
    ");

    $stmt->execute([$bookingId]);

    $bookingObject = $stmt->fetch();

    if (!$bookingObject) {

        errorResponse(
            'Бронирование не найдено',
            404
        );
    }

    $objectId = (int) $bookingObject['object_id'];

    // Начинаем транзакцию

    $pdo->beginTransaction();

    // Блокируем запись помещения

    $stmt = $pdo->prepare("
        SELECT id, is_active
        FROM objects
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->execute([$objectId]);

    $object = $stmt->fetch();

    if (!$object) {

        adminBookingError(
            $pdo,
            'Помещение не найдено',
            404
        );
    }

    // Получаем актуальное бронирование

    $stmt = $pdo->prepare("
        SELECT
            id,
            booking_number,
            object_id,
            start_at,
            end_at,
            status
        FROM bookings
        WHERE id = ?
        AND object_id = ?
        FOR UPDATE
    ");

    $stmt->execute([
        $bookingId,
        $objectId
    ]);

    $booking = $stmt->fetch();

    if (!$booking) {

        adminBookingError(
            $pdo,
            'Бронирование не найдено',
            404
        );
    }

    $oldStatus = $booking['status'];

    // Проверяем допустимость перехода

    $allowedTransitions = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['cancelled', 'completed'],
        'cancelled' => [],
        'completed' => []
    ];

    if (!in_array(
        $newStatus,
        $allowedTransitions[$oldStatus] ?? [],
        true
    )) {

        adminBookingError(
            $pdo,
            'Недопустимое изменение статуса',
            409
        );
    }

    // Проверяем время бронирования

    $now = new DateTimeImmutable(
        'now',
        $timezone
    );

    $start = new DateTimeImmutable(
        $booking['start_at'],
        $timezone
    );

    $end = new DateTimeImmutable(
        $booking['end_at'],
        $timezone
    );

    // Подтверждение бронирования

    if ($newStatus === 'confirmed') {

        if ($start <= $now ||
            !(bool) $object['is_active']) {

            adminBookingError(
                $pdo,
                'Невозможно подтвердить бронирование',
                409
            );
        }
    }

    // Отмена бронирования

    if ($newStatus === 'cancelled' &&
        $end <= $now) {

        adminBookingError(
            $pdo,
            'Нельзя отменить закончившееся бронирование',
            409
        );
    }

    // Завершение бронирования

    if ($newStatus === 'completed' &&
        $end > $now) {

        adminBookingError(
            $pdo,
            'Время аренды ещё не закончилось',
            409
        );
    }

    // Изменяем статус

    $stmt = $pdo->prepare("
        UPDATE bookings
        SET status = ?
        WHERE id = ?
    ");

    $stmt->execute([
        $newStatus,
        $bookingId
    ]);

    // Формируем комментарий

    if (trim($comment) === '') {

        $comment =
            'Статус изменён администратором';
    }

    // Сохраняем историю статусов

    $stmt = $pdo->prepare("
        INSERT INTO booking_status_history
        (
            booking_id,
            old_status,
            new_status,
            changed_by,
            comment
        )
        VALUES (?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $bookingId,
        $oldStatus,
        $newStatus,
        $admin['id'],
        $comment
    ]);

    // Записываем действие в журнал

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
        'booking_status_update',
        'booking',
        $bookingId,
        'Изменён статус бронирования ' .
        $booking['booking_number'] . ': ' .
        $oldStatus . ' -> ' . $newStatus,
        'success'
    ]);

    // Подтверждаем транзакцию

    $pdo->commit();

    successResponse([
        'id' => $bookingId,
        'booking_number' => $booking['booking_number'],
        'object_id' => $objectId,
        'old_status' => $oldStatus,
        'status' => $newStatus,
        'comment' => $comment
    ], 'Статус бронирования успешно изменён');

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {

        $pdo->rollBack();
    }

    error_log($e->getMessage());

    errorResponse(
        'Ошибка управления бронированиями',
        500
    );
}
