
<?php

require_once __DIR__ . '/../config/auth.php';

requireMethod('GET');

try {

    // Проверяем авторизацию

    $user = requireAuth();

    session_write_close();

    $pdo = getDatabase();

    // Получаем фильтр по статусу

    $status = $_GET['status'] ?? 'all';

    $allowedStatuses = [
        'all',
        'pending',
        'confirmed',
        'cancelled',
        'completed'
    ];

    if (!in_array($status, $allowedStatuses, true)) {

        errorResponse(
            'Некорректный статус бронирования',
            400
        );
    }

    // Получаем бронирования пользователя

    $sql = "
        SELECT
            b.id,
            b.booking_number,
            b.object_id,
            o.name AS object_name,
            o.image,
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

        WHERE b.user_id = ?
    ";

    $params = [$user['id']];

    // Фильтрация по статусу

    if ($status !== 'all') {

        $sql .= " AND b.status = ?";
        $params[] = $status;
    }

    $sql .= " ORDER BY b.created_at DESC, b.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $bookings = $stmt->fetchAll();

    // Часовой пояс проекта

    $timezone = new DateTimeZone('Europe/Moscow');

    $now = new DateTimeImmutable(
        'now',
        $timezone
    );

    // Преобразуем данные

    foreach ($bookings as &$booking) {

        $booking['id'] =
            (int) $booking['id'];

        $booking['object_id'] =
            (int) $booking['object_id'];

        $booking['tariff_id'] =
            (int) $booking['tariff_id'];

        $booking['duration_minutes'] =
            (int) $booking['duration_minutes'];

        $booking['guest_count'] =
            (int) $booking['guest_count'];

        $booking['hourly_price'] =
            (float) $booking['hourly_price'];

        $booking['total_price'] =
            (float) $booking['total_price'];

        $start = new DateTimeImmutable(
            $booking['start_at'],
            $timezone
        );

        // Определяем возможность отмены

        $booking['can_cancel'] =

            in_array(
                $booking['status'],
                ['pending', 'confirmed'],
                true
            )

            && $start > $now;
    }

    unset($booking);

    // Получаем общую статистику пользователя

    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,

            SUM(
                CASE
                    WHEN status IN ('pending', 'confirmed')
                    AND start_at > ?
                    THEN 1 ELSE 0
                END
            ) AS active,

            SUM(
                CASE
                    WHEN status = 'cancelled'
                    THEN 1 ELSE 0
                END
            ) AS cancelled,

            SUM(
                CASE
                    WHEN status = 'completed'
                    THEN 1 ELSE 0
                END
            ) AS completed

        FROM bookings

        WHERE user_id = ?
    ");

    $stmt->execute([
        $now->format('Y-m-d H:i:s'),
        $user['id']
    ]);

    $statistics = $stmt->fetch();

    // Формируем ответ

    successResponse([

        'user_id' => $user['id'],

        'statistics' => [
            'total' => (int) $statistics['total'],
            'active' => (int) $statistics['active'],
            'cancelled' => (int) $statistics['cancelled'],
            'completed' => (int) $statistics['completed']
        ],

        'total' => count($bookings),

        'bookings' => $bookings

    ], 'История бронирований получена');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения истории бронирований',
        500
    );
}
