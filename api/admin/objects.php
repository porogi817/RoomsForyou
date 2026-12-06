
<?php

require_once __DIR__ . '/../../config/auth.php';

// Запись действий администратора

function logObjectAction(
    PDO $pdo,
    int $userId,
    string $action,
    int $objectId,
    string $description
): void {

    $stmt = $pdo->prepare("
        INSERT INTO action_logs
        (user_id, action_type, entity_type,
         entity_id, description, result)
        VALUES (?, ?, 'object', ?, ?, 'success')
    ");

    $stmt->execute([
        $userId,
        $action,
        $objectId,
        $description
    ]);
}

// Обработка ошибки внутри транзакции

function objectError(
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

    // GET — получение всех помещений

    if ($method === 'GET') {

        $stmt = $pdo->query("
            SELECT
                o.*,
                c.name AS category,
                t.price_per_hour,
                t.min_duration
            FROM objects o

            INNER JOIN categories c
                ON o.category_id = c.id

            LEFT JOIN tariffs t
                ON o.id = t.object_id
                AND t.name = 'Стандартный'
                AND t.is_active = 1

            ORDER BY o.id ASC
        ");

        $objects = $stmt->fetchAll();

        foreach ($objects as &$object) {

            $object['id'] =
                (int) $object['id'];

            $object['category_id'] =
                (int) $object['category_id'];

            $object['capacity'] =
                (int) $object['capacity'];

            $object['area'] =
                (float) $object['area'];

            $object['is_active'] =
                (bool) $object['is_active'];

            $object['price_per_hour'] =
                $object['price_per_hour'] !== null
                ? (float) $object['price_per_hour']
                : null;

            $object['min_duration'] =
                $object['min_duration'] !== null
                ? (int) $object['min_duration']
                : null;
        }

        unset($object);

        successResponse([
            'total' => count($objects),
            'objects' => $objects
        ], 'Список помещений получен');
    }

    // Проверяем допустимый HTTP-метод

    if (!in_array(
        $method,
        ['POST', 'PUT', 'DELETE'],
        true
    )) {

        header('Allow: GET, POST, PUT, DELETE');

        errorResponse(
            'Метод запроса не поддерживается',
            405
        );
    }

    // Получаем ID редактируемого помещения

    $id = null;

    if ($method === 'PUT' || $method === 'DELETE') {

        $id = filter_var(
            $_GET['id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($id === false) {

            errorResponse(
                'Некорректный ID помещения',
                400
            );
        }
    }

    // POST и PUT — проверка входных данных

    if ($method === 'POST' || $method === 'PUT') {

        $data = getJsonInput();

        foreach ([
            'name',
            'description',
            'image'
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

        foreach ([
            'category_id',
            'capacity'
        ] as $field) {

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

        if (!isset($data['area']) ||
            (!is_int($data['area']) &&
             !is_float($data['area'])) ||
            !is_finite((float) $data['area']) ||
            $data['area'] < 0.01 ||
            $data['area'] > 999999.99) {

            errorResponse(
                'Некорректная площадь помещения',
                400
            );
        }

        if (!isset($data['is_active']) ||
            !is_bool($data['is_active'])) {

            errorResponse(
                'Некорректное состояние помещения',
                400
            );
        }

        $name = trim($data['name']);
        $description = trim($data['description']);
        $categoryId = $data['category_id'];
        $capacity = $data['capacity'];
        $area = round($data['area'], 2);
        $image = trim($data['image']);

        $equipment = $data['equipment'] ?? '';
        $rules = $data['rules'] ?? '';

        $isActive = $data['is_active'] ? 1 : 0;

        if (mb_strlen($name) > 150 ||
            mb_strlen($description) > 5000) {

            errorResponse(
                'Превышена допустимая длина текста',
                400
            );
        }

        if (!is_string($equipment) ||
            !is_string($rules) ||
            mb_strlen($equipment) > 5000 ||
            mb_strlen($rules) > 5000) {

            errorResponse(
                'Некорректное оборудование или правила',
                400
            );
        }

        // Разрешаем только локальные пути фотографий

        if (strlen($image) > 255 ||
            !preg_match(
                '~^images/[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp)$~iD',
                $image
            )) {

            errorResponse(
                'Некорректный путь к фотографии',
                400
            );
        }

        // Проверяем существование категории

        $stmt = $pdo->prepare("
            SELECT id FROM categories
            WHERE id = ?
        ");

        $stmt->execute([$categoryId]);

        if (!$stmt->fetch()) {

            errorResponse(
                'Категория не найдена',
                404
            );
        }
    }

    $pdo->beginTransaction();

    // POST — добавление помещения

    if ($method === 'POST') {

        $stmt = $pdo->prepare("
            INSERT INTO objects
            (
                category_id,
                name,
                description,
                capacity,
                area,
                image,
                equipment,
                rules,
                is_active
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $categoryId,
            $name,
            $description,
            $capacity,
            $area,
            $image,
            $equipment,
            $rules,
            $isActive
        ]);

        $id = (int) $pdo->lastInsertId();

        // Создаём начальное расписание

        $stmt = $pdo->prepare("
            INSERT INTO schedules
            (
                object_id,
                day_of_week,
                start_time,
                end_time,
                is_working
            )
            VALUES (?, ?, '09:00:00', '21:00:00', 1)
        ");

        for ($day = 1; $day <= 7; $day++) {

            $stmt->execute([$id, $day]);
        }

        logObjectAction(
            $pdo,
            $admin['id'],
            'object_create',
            $id,
            'Добавлено помещение ' . $name
        );

        $pdo->commit();

        successResponse([
            'id' => $id,
            'name' => $name
        ], 'Помещение успешно добавлено', 201);
    }

    // Блокируем запись существующего помещения

    $stmt = $pdo->prepare("
        SELECT id, name, is_active
        FROM objects
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->execute([$id]);

    $object = $stmt->fetch();

    if (!$object) {

        objectError(
            $pdo,
            'Помещение не найдено',
            404
        );
    }

    $timezone = new DateTimeZone('Europe/Moscow');

    $now = new DateTimeImmutable(
        'now',
        $timezone
    );

    $nowString = $now->format('Y-m-d H:i:s');

    // PUT — редактирование помещения

    if ($method === 'PUT') {

        // Проверяем существующие бронирования

        $stmt = $pdo->prepare("
            SELECT id
            FROM bookings
            WHERE object_id = ?
            AND status IN ('pending', 'confirmed')
            AND end_at > ?
            AND (? = 0 OR guest_count > ?)
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->execute([
            $id,
            $nowString,
            $isActive,
            $capacity
        ]);

        if ($stmt->fetch()) {

            objectError(
                $pdo,
                'Изменение конфликтует с активными бронированиями',
                409
            );
        }

        $stmt = $pdo->prepare("
            UPDATE objects
            SET
                category_id = ?,
                name = ?,
                description = ?,
                capacity = ?,
                area = ?,
                image = ?,
                equipment = ?,
                rules = ?,
                is_active = ?
            WHERE id = ?
        ");

        $stmt->execute([
            $categoryId,
            $name,
            $description,
            $capacity,
            $area,
            $image,
            $equipment,
            $rules,
            $isActive,
            $id
        ]);

        logObjectAction(
            $pdo,
            $admin['id'],
            'object_update',
            $id,
            'Изменено помещение ' . $name
        );

        $pdo->commit();

        successResponse([
            'id' => $id,
            'name' => $name
        ], 'Помещение успешно изменено');
    }

    // DELETE — деактивация помещения

    if ($method === 'DELETE') {

        if (!(bool) $object['is_active']) {

            $pdo->commit();

            successResponse([
                'id' => $id,
                'is_active' => false
            ], 'Помещение уже деактивировано');
        }

        // Проверяем активные бронирования

        $stmt = $pdo->prepare("
            SELECT id
            FROM bookings
            WHERE object_id = ?
            AND status IN ('pending', 'confirmed')
            AND end_at > ?
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->execute([
            $id,
            $nowString
        ]);

        if ($stmt->fetch()) {

            objectError(
                $pdo,
                'У помещения есть активные бронирования',
                409
            );
        }

        $stmt = $pdo->prepare("
            UPDATE objects
            SET is_active = 0
            WHERE id = ?
        ");

        $stmt->execute([$id]);

        logObjectAction(
            $pdo,
            $admin['id'],
            'object_delete',
            $id,
            'Деактивировано помещение ' .
            $object['name']
        );

        $pdo->commit();

        successResponse([
            'id' => $id,
            'is_active' => false
        ], 'Помещение успешно деактивировано');
    }

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {

        $pdo->rollBack();
    }

    if ($e instanceof PDOException &&
        ($e->errorInfo[1] ?? null) == 1062) {

        errorResponse(
            'Помещение с таким названием уже существует',
            409
        );
    }

    error_log($e->getMessage());

    errorResponse(
        'Ошибка управления помещениями',
        500
    );
}
