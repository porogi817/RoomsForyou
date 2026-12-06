
<?php

require_once __DIR__ . '/../../config/auth.php';

// Отмена транзакции при ошибке

function blockError(
    PDO $pdo,
    string $message,
    int $code = 400
): void {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    errorResponse($message, $code);
}

// Запись действия в журнал

function logBlockAction(
    PDO $pdo,
    int $userId,
    string $action,
    int $blockId,
    string $description
): void {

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
        VALUES (?, ?, 'time_block', ?, ?, 'success')
    ");

    $stmt->execute([
        $userId,
        $action,
        $blockId,
        $description
    ]);
}

try {

    // Проверяем права администратора

    $admin = requireAdmin();

    session_write_close();

    $pdo = getDatabase();

    $method = $_SERVER['REQUEST_METHOD'];

    $timezone = new DateTimeZone('Europe/Moscow');

    // Проверяем HTTP-метод

    if (!in_array(
        $method,
        ['GET', 'POST', 'DELETE'],
        true
    )) {

        header('Allow: GET, POST, DELETE');

        errorResponse(
            'Метод запроса не поддерживается',
            405
        );
    }

    // GET — получение блокировок

    if ($method === 'GET') {

        $stmt = $pdo->query("
            SELECT
                b.id,
                b.object_id,
                o.name AS object_name,
                b.start_at,
                b.end_at,
                b.reason,
                b.created_by,
                u.full_name AS admin_name,
                b.created_at

            FROM time_blocks b

            INNER JOIN objects o
                ON b.object_id = o.id

            INNER JOIN users u
                ON b.created_by = u.id

            ORDER BY b.start_at DESC, b.id DESC
        ");

        $blocks = $stmt->fetchAll();

        foreach ($blocks as &$block) {

            $block['id'] =
                (int) $block['id'];

            $block['object_id'] =
                (int) $block['object_id'];

            $block['created_by'] =
                (int) $block['created_by'];
        }

        unset($block);

        successResponse([
            'total' => count($blocks),
            'blocks' => $blocks
        ], 'Список блокировок получен');
    }

    // POST — проверка входных данных

    if ($method === 'POST') {

        $data = getJsonInput();

        if (!isset($data['object_id']) ||
            !is_int($data['object_id']) ||
            $data['object_id'] < 1 ||
            $data['object_id'] > 4294967295) {

            errorResponse(
                'Некорректный ID помещения',
                400
            );
        }

        foreach ([
            'start_at',
            'end_at',
            'reason'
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

        $startAt = $data['start_at'];

        $endAt = $data['end_at'];

        $reason = trim($data['reason']);

        if (mb_strlen($reason) > 255) {

            errorResponse(
                'Причина должна содержать не более 255 символов',
                400
            );
        }

        // Проверяем формат даты и времени

        $format = 'Y-m-d H:i:s';

        foreach ([$startAt, $endAt] as $value) {

            if (!preg_match(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
                $value
            )) {

                errorResponse(
                    'Некорректный формат даты и времени',
                    400
                );
            }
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
                'Окончание блокировки должно быть позже начала',
                400
            );
        }

        // Проверяем соответствие календарю

        foreach ([$start, $end] as $time) {

            if (!in_array(
                $time->format('i'),
                ['00', '30'],
                true
            ) || $time->format('s') !== '00') {

                errorResponse(
                    'Время должно соответствовать шагу 30 минут',
                    400
                );
            }
        }
    }

    // DELETE — получаем ID блокировки

    if ($method === 'DELETE') {

        $blockId = filter_var(
            $_GET['id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($blockId === false) {

            errorResponse(
                'Некорректный ID блокировки',
                400
            );
        }

        $stmt = $pdo->prepare("
            SELECT object_id
            FROM time_blocks
            WHERE id = ?
        ");

        $stmt->execute([$blockId]);

        $block = $stmt->fetch();

        if (!$block) {

            errorResponse(
                'Блокировка не найдена',
                404
            );
        }

        $objectId = (int) $block['object_id'];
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

        blockError(
            $pdo,
            'Помещение не найдено',
            404
        );
    }

    // POST — создание блокировки

    if ($method === 'POST') {

        if ($start < new DateTimeImmutable(
            'now',
            $timezone
        )) {

            blockError(
                $pdo,
                'Нельзя блокировать прошедшее время'
            );
        }

        // Проверяем существующие бронирования

        $stmt = $pdo->prepare("
            SELECT id, booking_number
            FROM bookings
            WHERE object_id = ?
            AND status IN ('pending', 'confirmed')
            AND start_at < ?
            AND end_at > ?
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->execute([
            $objectId,
            $endAt,
            $startAt
        ]);

        $booking = $stmt->fetch();

        if ($booking) {

            blockError(
                $pdo,
                'Время занято бронированием ' .
                $booking['booking_number'],
                409
            );
        }

        // Проверяем существующие блокировки

        $stmt = $pdo->prepare("
            SELECT id
            FROM time_blocks
            WHERE object_id = ?
            AND start_at < ?
            AND end_at > ?
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->execute([
            $objectId,
            $endAt,
            $startAt
        ]);

        if ($stmt->fetch()) {

            blockError(
                $pdo,
                'Выбранное время уже заблокировано',
                409
            );
        }

        // Создаём блокировку

        $stmt = $pdo->prepare("
            INSERT INTO time_blocks
            (
                object_id,
                start_at,
                end_at,
                reason,
                created_by
            )
            VALUES (?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $objectId,
            $startAt,
            $endAt,
            $reason,
            $admin['id']
        ]);

        $blockId = (int) $pdo->lastInsertId();

        // Записываем действие администратора

        logBlockAction(
            $pdo,
            $admin['id'],
            'block_create',
            $blockId,
            'Создана блокировка помещения ' .
            $object['name'] . ': ' .
            $startAt . ' — ' . $endAt
        );

        $pdo->commit();

        successResponse([
            'id' => $blockId,
            'object_id' => $objectId,
            'object_name' => $object['name'],
            'start_at' => $startAt,
            'end_at' => $endAt,
            'reason' => $reason,
            'created_by' => $admin['id']
        ], 'Блокировка успешно создана', 201);
    }

    // DELETE — снятие блокировки

    if ($method === 'DELETE') {

        $stmt = $pdo->prepare("
            SELECT id, start_at, end_at
            FROM time_blocks
            WHERE id = ?
            AND object_id = ?
            FOR UPDATE
        ");

        $stmt->execute([
            $blockId,
            $objectId
        ]);

        $block = $stmt->fetch();

        if (!$block) {

            blockError(
                $pdo,
                'Блокировка не найдена',
                404
            );
        }

        $stmt = $pdo->prepare("
            DELETE FROM time_blocks
            WHERE id = ?
        ");

        $stmt->execute([$blockId]);

        logBlockAction(
            $pdo,
            $admin['id'],
            'block_delete',
            $blockId,
            'Снята блокировка помещения ' .
            $object['name'] . ': ' .
            $block['start_at'] . ' — ' .
            $block['end_at']
        );

        $pdo->commit();

        successResponse([
            'id' => $blockId,
            'object_id' => $objectId,
            'start_at' => $block['start_at'],
            'end_at' => $block['end_at']
        ], 'Блокировка успешно снята');
    }

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {

        $pdo->rollBack();
    }

    error_log($e->getMessage());

    errorResponse(
        'Ошибка управления блокировками',
        500
    );
}
