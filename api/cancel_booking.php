
<?php

require_once __DIR__ . '/../config/auth.php';

requireMethod('POST');

// Функция отмены транзакции при ошибке

function cancelError(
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

    // Проверяем ID бронирования

    if (!isset($data['booking_id']) ||
        !is_int($data['booking_id']) ||
        $data['booking_id'] < 1 ||
        $data['booking_id'] > 4294967295) {

        errorResponse(
            'Некорректный ID бронирования',
            400
        );
    }

    $bookingId = $data['booking_id'];

    $pdo = getDatabase();

    // Определяем помещение и владельца бронирования

    $stmt = $pdo->prepare(
        "SELECT object_id
         FROM bookings
         WHERE id = ?
         AND user_id = ?"
    );

    $stmt->execute([
        $bookingId,
        $user['id']
    ]);

    $bookingObject = $stmt->fetch();

    if (!$bookingObject) {

        errorResponse(
            'Бронирование не найдено',
            404
        );
    }

    // Начинаем транзакцию

    $pdo->beginTransaction();

    // Блокируем запись помещения

    $stmt = $pdo->prepare(
        "SELECT id
         FROM objects
         WHERE id = ?
         FOR UPDATE"
    );

    $stmt->execute([
        $bookingObject['object_id']
    ]);

    if (!$stmt->fetch()) {

        cancelError(
            $pdo,
            'Помещение не найдено',
            404
        );
    }

    // Получаем актуальные данные бронирования

    $stmt = $pdo->prepare(
        "SELECT
            id,
            booking_number,
            object_id,
            start_at,
            end_at,
            status
         FROM bookings
         WHERE id = ?
         AND user_id = ?
         AND object_id = ?
         FOR UPDATE"
    );

    $stmt->execute([
        $bookingId,
        $user['id'],
        $bookingObject['object_id']
    ]);

    $booking = $stmt->fetch();

    if (!$booking) {

        cancelError(
            $pdo,
            'Бронирование не найдено',
            404
        );
    }

    // Проверяем текущий статус

    if ($booking['status'] === 'cancelled') {

        cancelError(
            $pdo,
            'Бронирование уже отменено',
            409
        );
    }

    if (!in_array(
        $booking['status'],
        ['pending', 'confirmed'],
        true
    )) {

        cancelError(
            $pdo,
            'Данное бронирование нельзя отменить',
            409
        );
    }

    // Проверяем время начала аренды

    $timezone = new DateTimeZone(
        'Europe/Moscow'
    );

    $now = new DateTimeImmutable(
        'now',
        $timezone
    );

    $start = new DateTimeImmutable(
        $booking['start_at'],
        $timezone
    );

    if ($start <= $now) {

        cancelError(
            $pdo,
            'Нельзя отменить начавшееся бронирование',
            409
        );
    }

    // Сохраняем предыдущий статус

    $oldStatus = $booking['status'];

    // Изменяем статус бронирования

    $stmt = $pdo->prepare(
        "UPDATE bookings
         SET status = 'cancelled'
         WHERE id = ?"
    );

    $stmt->execute([$bookingId]);

    // Добавляем запись в историю статусов

    $stmt = $pdo->prepare(
        "INSERT INTO booking_status_history
        (
            booking_id,
            old_status,
            new_status,
            changed_by,
            comment
        )
        VALUES (?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $bookingId,
        $oldStatus,
        'cancelled',
        $user['id'],
        'Бронирование отменено пользователем'
    ]);

    // Добавляем запись в журнал действий

    $stmt = $pdo->prepare(
        "INSERT INTO action_logs
        (
            user_id,
            action_type,
            entity_type,
            entity_id,
            description,
            result
        )
        VALUES (?, ?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $user['id'],
        'booking_cancel',
        'booking',
        $bookingId,
        'Отменено бронирование ' .
        $booking['booking_number'],
        'success'
    ]);

    // Подтверждаем транзакцию

    $pdo->commit();

    // Возвращаем успешный ответ

    successResponse([
        'id' => $bookingId,
        'booking_number' => $booking['booking_number'],
        'object_id' => (int) $booking['object_id'],
        'start_at' => $booking['start_at'],
        'end_at' => $booking['end_at'],
        'old_status' => $oldStatus,
        'status' => 'cancelled',
        'can_cancel' => false
    ], 'Бронирование успешно отменено');

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {

        $pdo->rollBack();
    }

    error_log($e->getMessage());

    errorResponse(
        'Ошибка отмены бронирования',
        500
    );
}
