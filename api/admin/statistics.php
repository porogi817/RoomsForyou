
<?php

require_once __DIR__ . '/../../config/auth.php';

requireMethod('GET');

// Проверка даты

function validateStatisticsDate(
    $value,
    DateTimeZone $timezone
): DateTimeImmutable {

    if (!is_string($value) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {

        errorResponse(
            'Укажите дату в формате YYYY-MM-DD',
            400
        );
    }

    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $value,
        $timezone
    );

    if (!$date ||
        $date->format('Y-m-d') !== $value ||
        (int) $date->format('Y') < 1000 ||
        $value === '9999-12-31') {

        errorResponse(
            'Некорректная дата',
            400
        );
    }

    return $date;
}

try {

    // Проверяем права администратора

    $admin = requireAdmin();

    session_write_close();

    $pdo = getDatabase();

    $timezone = new DateTimeZone('Europe/Moscow');

    $now = new DateTimeImmutable(
        'now',
        $timezone
    );

    // Определяем период статистики

    $dateFrom = $_GET['date_from'] ??
        $now->format('Y-m-01');

    $dateTo = $_GET['date_to'] ??
        $now->format('Y-m-t');

    $from = validateStatisticsDate(
        $dateFrom,
        $timezone
    );

    $to = validateStatisticsDate(
        $dateTo,
        $timezone
    );

    if ($from > $to) {

        errorResponse(
            'Дата окончания раньше даты начала',
            400
        );
    }

    if ($from->diff($to)->days > 365) {

        errorResponse(
            'Период не должен превышать 366 дней',
            400
        );
    }

    $periodStart = $from->format(
        'Y-m-d H:i:s'
    );

    $periodEnd = $to
        ->modify('+1 day')
        ->format('Y-m-d H:i:s');

    $periodParams = [
        $periodStart,
        $periodEnd
    ];

    // Статистика пользователей

    $stmt = $pdo->query("
        SELECT
            COUNT(*) AS total,

            SUM(
                CASE WHEN u.is_active = 1
                THEN 1 ELSE 0 END
            ) AS active,

            SUM(
                CASE WHEN u.is_active = 0
                THEN 1 ELSE 0 END
            ) AS blocked,

            SUM(
                CASE WHEN r.name = 'admin'
                THEN 1 ELSE 0 END
            ) AS admins

        FROM users u

        INNER JOIN roles r
            ON u.role_id = r.id
    ");

    $users = $stmt->fetch();

    // Статистика помещений

    $stmt = $pdo->query("
        SELECT
            COUNT(*) AS total,

            SUM(
                CASE WHEN is_active = 1
                THEN 1 ELSE 0 END
            ) AS active,

            SUM(
                CASE WHEN is_active = 0
                THEN 1 ELSE 0 END
            ) AS inactive

        FROM objects
    ");

    $objects = $stmt->fetch();

    // Статистика бронирований

    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,

            SUM(
                CASE WHEN status = 'pending'
                THEN 1 ELSE 0 END
            ) AS pending,

            SUM(
                CASE WHEN status = 'confirmed'
                THEN 1 ELSE 0 END
            ) AS confirmed,

            SUM(
                CASE WHEN status = 'cancelled'
                THEN 1 ELSE 0 END
            ) AS cancelled,

            SUM(
                CASE WHEN status = 'completed'
                THEN 1 ELSE 0 END
            ) AS completed,

            COALESCE(SUM(
                CASE WHEN status = 'confirmed'
                THEN total_price ELSE 0 END
            ), 0) AS confirmed_amount,

            COALESCE(SUM(
                CASE WHEN status = 'completed'
                THEN total_price ELSE 0 END
            ), 0) AS completed_amount

        FROM bookings

        WHERE start_at >= ?
        AND start_at < ?
    ");

    $stmt->execute($periodParams);

    $bookings = $stmt->fetch();

    // Популярность помещений

    $stmt = $pdo->prepare("
        SELECT
            o.id AS object_id,
            o.name AS object_name,

            COUNT(b.id) AS booking_count,

            COALESCE(
                SUM(b.total_price),
                0
            ) AS total_amount

        FROM objects o

        LEFT JOIN bookings b
            ON b.object_id = o.id
            AND b.status IN (
                'confirmed',
                'completed'
            )
            AND b.start_at >= ?
            AND b.start_at < ?

        GROUP BY o.id, o.name

        ORDER BY booking_count DESC, o.id ASC
    ");

    $stmt->execute($periodParams);

    $popularObjects = $stmt->fetchAll();

    foreach ($popularObjects as &$object) {

        $object['object_id'] =
            (int) $object['object_id'];

        $object['booking_count'] =
            (int) $object['booking_count'];

        $object['total_amount'] =
            (float) $object['total_amount'];
    }

    unset($object);

    // Количество бронирований по дням

    $stmt = $pdo->prepare("
        SELECT
            DATE(start_at) AS date,

            COUNT(*) AS booking_count,

            COALESCE(SUM(
                CASE
                    WHEN status IN (
                        'confirmed',
                        'completed'
                    )
                    THEN total_price
                    ELSE 0
                END
            ), 0) AS total_amount

        FROM bookings

        WHERE start_at >= ?
        AND start_at < ?

        GROUP BY DATE(start_at)

        ORDER BY date ASC
    ");

    $stmt->execute($periodParams);

    $dailyStatistics = $stmt->fetchAll();

    // Формируем статистику для каждого дня

    $dailyMap = [];

    foreach ($dailyStatistics as $day) {

        $dailyMap[$day['date']] = [
            'date' => $day['date'],
            'booking_count' =>
                (int) $day['booking_count'],
            'total_amount' =>
                (float) $day['total_amount']
        ];
    }

    $daily = [];

    for (
        $day = $from;
        $day <= $to;
        $day = $day->modify('+1 day')
    ) {

        $key = $day->format('Y-m-d');

        $daily[] = $dailyMap[$key] ?? [
            'date' => $key,
            'booking_count' => 0,
            'total_amount' => 0
        ];
    }

    // Формируем итоговый ответ

    successResponse([

        'period' => [
            'date_from' => $dateFrom,
            'date_to' => $dateTo
        ],

        'users' => [
            'total' => (int) $users['total'],
            'active' => (int) $users['active'],
            'blocked' => (int) $users['blocked'],
            'admins' => (int) $users['admins']
        ],

        'objects' => [
            'total' => (int) $objects['total'],
            'active' => (int) $objects['active'],
            'inactive' => (int) $objects['inactive']
        ],

        'bookings' => [
            'total' => (int) $bookings['total'],
            'pending' => (int) $bookings['pending'],
            'confirmed' => (int) $bookings['confirmed'],
            'cancelled' => (int) $bookings['cancelled'],
            'completed' => (int) $bookings['completed']
        ],

        'finance' => [
            'confirmed_amount' =>
                (float) $bookings['confirmed_amount'],

            'completed_amount' =>
                (float) $bookings['completed_amount'],

            'total_amount' => round(
                (float) $bookings['confirmed_amount'] +
                (float) $bookings['completed_amount'],
                2
            ),

            'currency' => 'RUB'
        ],

        'popular_objects' => $popularObjects,

        'daily_statistics' => $daily

    ], 'Статистика успешно получена');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения статистики',
        500
    );
}
