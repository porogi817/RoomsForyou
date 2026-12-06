
<?php

require_once __DIR__ . '/../../config/auth.php';

// Отмена транзакции при ошибке

function tariffError(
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

function logTariffAction(
    PDO $pdo,
    int $userId,
    string $action,
    int $tariffId,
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
        VALUES (?, ?, 'tariff', ?, ?, 'success')
    ");

    $stmt->execute([
        $userId,
        $action,
        $tariffId,
        $description
    ]);
}

try {

    // Проверяем права администратора

    $admin = requireAdmin();

    session_write_close();

    $pdo = getDatabase();

    $method = $_SERVER['REQUEST_METHOD'];

    // GET — получение всех тарифов

    if ($method === 'GET') {

        $stmt = $pdo->query("
            SELECT
                t.id,
                t.object_id,
                o.name AS object_name,
                t.name,
                t.price_per_hour,
                t.min_duration,
                t.is_active,
                o.is_active AS object_is_active

            FROM tariffs t

            INNER JOIN objects o
                ON t.object_id = o.id

            ORDER BY t.object_id, t.id
        ");

        $tariffs = $stmt->fetchAll();

        foreach ($tariffs as &$tariff) {

            $tariff['id'] =
                (int) $tariff['id'];

            $tariff['object_id'] =
                (int) $tariff['object_id'];

            $tariff['price_per_hour'] =
                (float) $tariff['price_per_hour'];

            $tariff['min_duration'] =
                (int) $tariff['min_duration'];

            $tariff['is_active'] =
                (bool) $tariff['is_active'];

            $tariff['object_is_active'] =
                (bool) $tariff['object_is_active'];
        }

        unset($tariff);

        successResponse([
            'total' => count($tariffs),
            'tariffs' => $tariffs
        ], 'Список тарифов получен');
    }

    // Проверяем HTTP-метод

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

    $id = null;

    // Получаем ID существующего тарифа

    if ($method === 'PUT' || $method === 'DELETE') {

        $id = filter_var(
            $_GET['id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($id === false) {

            errorResponse(
                'Некорректный ID тарифа',
                400
            );
        }

        $stmt = $pdo->prepare("
            SELECT object_id
            FROM tariffs
            WHERE id = ?
        ");

        $stmt->execute([$id]);

        $tariff = $stmt->fetch();

        if (!$tariff) {

            errorResponse(
                'Тариф не найден',
                404
            );
        }

        $objectId = (int) $tariff['object_id'];
    }

    // Проверяем данные при добавлении и изменении

    if ($method === 'POST' || $method === 'PUT') {

        $data = getJsonInput();

        if ($method === 'POST') {

            if (!isset($data['object_id']) ||
                !is_int($data['object_id']) ||
                $data['object_id'] < 1 ||
                $data['object_id'] > 4294967295) {

                errorResponse(
                    'Некорректный ID помещения',
                    400
                );
            }

            $objectId = $data['object_id'];
        }

        // Запрещаем перенос существующего тарифа

        if ($method === 'PUT' &&
            array_key_exists('object_id', $data) &&
            $data['object_id'] !== $objectId) {

            errorResponse(
                'Нельзя изменить помещение существующего тарифа',
                400
            );
        }

        // Проверяем название

        if (!isset($data['name']) ||
            !is_string($data['name']) ||
            trim($data['name']) === '' ||
            mb_strlen(trim($data['name'])) > 100) {

            errorResponse(
                'Некорректное название тарифа',
                400
            );
        }

        // Проверяем стоимость

        if (!isset($data['price_per_hour']) ||
            (!is_int($data['price_per_hour']) &&
             !is_float($data['price_per_hour'])) ||
            !is_finite((float) $data['price_per_hour']) ||
            $data['price_per_hour'] < 0.01 ||
            $data['price_per_hour'] > 99999999.99) {

            errorResponse(
                'Некорректная стоимость аренды',
                400
            );
        }

        // Проверяем минимальную продолжительность

        if (!isset($data['min_duration']) ||
            !is_int($data['min_duration']) ||
            $data['min_duration'] < 30 ||
            $data['min_duration'] > 1410 ||
            $data['min_duration'] % 30 !== 0) {

            errorResponse(
                'Продолжительность должна быть кратна 30 минутам',
                400
            );
        }

        // Проверяем состояние тарифа

        if (!isset($data['is_active']) ||
            !is_bool($data['is_active'])) {

            errorResponse(
                'Некорректное состояние тарифа',
                400
            );
        }

        $name = trim($data['name']);

        $price = number_format(
            $data['price_per_hour'],
            2,
            '.',
            ''
        );

        $minDuration = $data['min_duration'];

        $isActive = $data['is_active'] ? 1 : 0;
    }

    // Начинаем транзакцию

    $pdo->beginTransaction();

    // Блокируем запись помещения

    $stmt = $pdo->prepare("
        SELECT id
        FROM objects
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->execute([$objectId]);

    if (!$stmt->fetch()) {

        tariffError(
            $pdo,
            'Помещение не найдено',
            404
        );
    }

    // POST — добавление тарифа

    if ($method === 'POST') {

        $stmt = $pdo->prepare("
            INSERT INTO tariffs
            (
                object_id,
                name,
                price_per_hour,
                min_duration,
                is_active
            )
            VALUES (?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $objectId,
            $name,
            $price,
            $minDuration,
            $isActive
        ]);

        $id = (int) $pdo->lastInsertId();

        logTariffAction(
            $pdo,
            $admin['id'],
            'tariff_create',
            $id,
            'Добавлен тариф ' . $name
        );

        $pdo->commit();

        successResponse([
            'id' => $id,
            'object_id' => $objectId,
            'name' => $name,
            'price_per_hour' => (float) $price,
            'min_duration' => $minDuration,
            'is_active' => (bool) $isActive
        ], 'Тариф успешно добавлен', 201);
    }

    // Блокируем существующий тариф

    $stmt = $pdo->prepare("
        SELECT id, name, is_active
        FROM tariffs
        WHERE id = ?
        AND object_id = ?
        FOR UPDATE
    ");

    $stmt->execute([
        $id,
        $objectId
    ]);

    $tariff = $stmt->fetch();

    if (!$tariff) {

        tariffError(
            $pdo,
            'Тариф не найден',
            404
        );
    }

    // PUT — редактирование тарифа

    if ($method === 'PUT') {

        $stmt = $pdo->prepare("
            UPDATE tariffs
            SET
                name = ?,
                price_per_hour = ?,
                min_duration = ?,
                is_active = ?
            WHERE id = ?
        ");

        $stmt->execute([
            $name,
            $price,
            $minDuration,
            $isActive,
            $id
        ]);

        logTariffAction(
            $pdo,
            $admin['id'],
            'tariff_update',
            $id,
            'Изменён тариф ' . $name
        );

        $pdo->commit();

        successResponse([
            'id' => $id,
            'object_id' => $objectId,
            'name' => $name,
            'price_per_hour' => (float) $price,
            'min_duration' => $minDuration,
            'is_active' => (bool) $isActive
        ], 'Тариф успешно изменён');
    }

    // DELETE — деактивация тарифа

    if ($method === 'DELETE') {

        if (!(bool) $tariff['is_active']) {

            $pdo->commit();

            successResponse([
                'id' => $id,
                'is_active' => false
            ], 'Тариф уже деактивирован');
        }

        $stmt = $pdo->prepare("
            UPDATE tariffs
            SET is_active = 0
            WHERE id = ?
        ");

        $stmt->execute([$id]);

        logTariffAction(
            $pdo,
            $admin['id'],
            'tariff_delete',
            $id,
            'Деактивирован тариф ' . $tariff['name']
        );

        $pdo->commit();

        successResponse([
            'id' => $id,
            'is_active' => false
        ], 'Тариф успешно деактивирован');
    }

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {

        $pdo->rollBack();
    }

    if ($e instanceof PDOException &&
        ($e->errorInfo[1] ?? null) == 1062) {

        errorResponse(
            'Тариф с таким названием уже существует у помещения',
            409
        );
    }

    error_log($e->getMessage());

    errorResponse(
        'Ошибка управления тарифами',
        500
    );
}
