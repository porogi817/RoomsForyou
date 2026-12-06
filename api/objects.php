
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/response.php';

requireMethod('GET');

// Проверка идентификаторов

$id = null;
$categoryId = null;

if (isset($_GET['id'])) {

    $id = filter_var(
        $_GET['id'],
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false) {
        errorResponse('Некорректный ID помещения', 400);
    }
}

if (isset($_GET['category_id'])) {

    $categoryId = filter_var(
        $_GET['category_id'],
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($categoryId === false) {
        errorResponse('Некорректный ID категории', 400);
    }
}

try {

    $pdo = getDatabase();

    // Основной SQL-запрос

    $sql = "
        SELECT
            o.id,
            o.name,
            o.description,
            o.category_id,
            c.name AS category,
            o.capacity,
            o.area,
            o.image,
            o.equipment,
            o.rules,
            t.id AS tariff_id,
            t.price_per_hour,
            t.min_duration
        FROM objects o

        INNER JOIN categories c
            ON o.category_id = c.id

        LEFT JOIN tariffs t
            ON o.id = t.object_id
            AND t.is_active = 1
            AND t.name = 'Стандартный'

        WHERE o.is_active = 1
    ";

    $params = [];

    // Получение конкретного помещения

    if ($id !== null) {
        $sql .= " AND o.id = ?";
        $params[] = $id;
    }

    // Фильтрация по категории

    if ($categoryId !== null) {
        $sql .= " AND o.category_id = ?";
        $params[] = $categoryId;
    }

    $sql .= " ORDER BY o.id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $objects = $stmt->fetchAll();

    // Преобразование типов данных

    foreach ($objects as &$object) {

        $object['id'] = (int) $object['id'];

        $object['category_id'] =
            (int) $object['category_id'];

        $object['capacity'] =
            (int) $object['capacity'];

        $object['area'] =
            (float) $object['area'];

        $object['tariff_id'] =
            $object['tariff_id'] !== null
            ? (int) $object['tariff_id']
            : null;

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

    // Ответ для одного помещения

    if ($id !== null) {

        if (empty($objects)) {
            errorResponse('Помещение не найдено', 404);
        }

        successResponse(
            $objects[0],
            'Данные помещения получены'
        );
    }

    // Ответ со списком помещений

    successResponse([
        'total' => count($objects),
        'objects' => $objects
    ], 'Список помещений получен');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения помещений',
        500
    );
}
