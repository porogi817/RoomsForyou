
<?php

require_once __DIR__ . '/../config/auth.php';

requireMethod('GET');

try {

    // Проверяем авторизацию

    $user = requireAuth();

    session_write_close();

    // Проверяем ID бронирования

    $bookingId = filter_var(
        $_GET['id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($bookingId === false) {

        errorResponse(
            'Укажите корректный ID бронирования',
            400
        );
    }

    $pdo = getDatabase();

    // Получаем информацию о бронировании

    $stmt = $pdo->prepare("
        SELECT
            b.id,
            b.booking_number,
            b.user_id,
            b.object_id,
            o.name AS object_name,
            o.image,
            o.capacity,
            o.area,
            c.name AS category,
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

        INNER JOIN objects o
            ON b.object_id = o.id

        INNER JOIN categories c
            ON o.category_id = c.id

        INNER JOIN tariffs t
            ON b.tariff_id = t.id

        WHERE b.id = ?
        AND b.user_id = ?
    ");

    $stmt->execute([
        $bookingId,
        $user['id']
    ]);

    $booking = $stmt->fetch();

    // Проверяем существование бронирования

    if (!$booking) {

        errorResponse(
            'Бронирование не найдено',
            404
        );
    }

    // Преобразуем числовые данные

    $integerFields = [
        'id',
        'user_id',
        'object_id',
        'tariff_id',
        'capacity',
        'duration_minutes',
        'guest_count'
    ];

    foreach ($integerFields as $field) {

        $booking[$field] =
            (int) $booking[$field];
    }

    $booking['area'] =
        (float) $booking['area'];

    $booking['hourly_price'] =
        (float) $booking['hourly_price'];

    $booking['total_price'] =
        (float) $booking['total_price'];

    // Проверяем возможность отмены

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

    $booking['can_cancel'] =
        in_array(
            $booking['status'],
            ['pending', 'confirmed'],
            true
        )
        && $start > $now;

    // Получаем историю изменения статусов

    $stmt = $pdo->prepare("
        SELECT
            h.id,
            h.old_status,
            h.new_status,

            CASE
                WHEN h.changed_by IS NULL
                    THEN 'Система'
                WHEN h.changed_by = b.user_id
                    THEN 'Пользователь'
                ELSE 'Администратор'
            END AS changed_by_name,

            h.comment,
            h.created_at

        FROM booking_status_history h

        INNER JOIN bookings b
            ON h.booking_id = b.id

        WHERE h.booking_id = ?

        ORDER BY h.created_at ASC, h.id ASC
    ");

    $stmt->execute([$bookingId]);

    $history = $stmt->fetchAll();

    foreach ($history as &$item) {

        $item['id'] = (int) $item['id'];
    }

    unset($item);

    // Формируем итоговый ответ

    successResponse([
        'booking' => $booking,
        'history' => $history
    ], 'Детали бронирования получены');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения деталей бронирования',
        500
    );
}
