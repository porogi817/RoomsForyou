
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/response.php';

requireMethod('GET');

$objectId = null;

// Проверка идентификатора помещения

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
}

try {

    $pdo = getDatabase();

    // Проверяем существование помещения

    if ($objectId !== null) {

        $stmt = $pdo->prepare(
            "SELECT id FROM objects
             WHERE id = ? AND is_active = 1"
        );

        $stmt->execute([$objectId]);

        if (!$stmt->fetch()) {
            errorResponse(
                'Помещение не найдено',
                404
            );
        }
    }

    // Получаем тарифы

    $sql = "
        SELECT
            t.id,
            t.object_id,
            o.name AS object_name,
            t.name,
            t.price_per_hour,
            t.min_duration
        FROM tariffs t

        INNER JOIN objects o
            ON t.object_id = o.id

        WHERE t.is_active = 1
        AND o.is_active = 1
    ";

    $params = [];

    // Фильтрация по помещению

    if ($objectId !== null) {

        $sql .= " AND t.object_id = ?";

        $params[] = $objectId;
    }

    $sql .= " ORDER BY t.object_id, t.id";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $tariffs = $stmt->fetchAll();

    // Преобразование данных

    foreach ($tariffs as &$tariff) {

        $tariff['id'] =
            (int) $tariff['id'];

        $tariff['object_id'] =
            (int) $tariff['object_id'];

        $tariff['price_per_hour'] =
            (float) $tariff['price_per_hour'];

        $tariff['min_duration'] =
            (int) $tariff['min_duration'];

        $tariff['price_per_30_minutes'] =
            round($tariff['price_per_hour'] / 2, 2);
    }

    unset($tariff);

    successResponse([
        'total' => count($tariffs),
        'tariffs' => $tariffs
    ], 'Список тарифов получен');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения тарифов',
        500
    );
}
