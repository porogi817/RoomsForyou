
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/response.php';

requireMethod('GET');

// Проверка идентификатора помещения

$objectId = filter_var(
    $_GET['object_id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($objectId === false) {
    errorResponse(
        'Укажите корректный ID помещения',
        400
    );
}

// Получение и проверка даты

$date = $_GET['date'] ?? '';

if (!is_string($date) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
    errorResponse(
        'Укажите дату в формате YYYY-MM-DD',
        400
    );
}

$dateObject = DateTimeImmutable::createFromFormat(
    '!Y-m-d',
    $date
);

if (!$dateObject ||
    $dateObject->format('Y-m-d') !== $date ||
    (int) $dateObject->format('Y') < 1000 ||
    $date === '9999-12-31') {

    errorResponse('Некорректная дата', 400);
}

try {

    $pdo = getDatabase();

    // Проверяем существование помещения

    $stmt = $pdo->prepare(
        "SELECT id, name
         FROM objects
         WHERE id = ?
         AND is_active = 1"
    );

    $stmt->execute([$objectId]);

    $object = $stmt->fetch();

    if (!$object) {
        errorResponse(
            'Помещение не найдено',
            404
        );
    }

    // Определяем границы выбранного дня

    $dayStart = $dateObject->format(
        'Y-m-d H:i:s'
    );

    $dayEnd = $dateObject
        ->modify('+1 day')
        ->format('Y-m-d H:i:s');

    // Получаем заблокированные интервалы

    $stmt = $pdo->prepare(
        "SELECT
            id,
            start_at,
            end_at
        FROM time_blocks
        WHERE object_id = ?
        AND start_at < ?
        AND end_at > ?
        ORDER BY start_at ASC"
    );

    $stmt->execute([
        $objectId,
        $dayEnd,
        $dayStart
    ]);

    $blocks = $stmt->fetchAll();

    foreach ($blocks as &$block) {

        $block['id'] = (int) $block['id'];
    }

    unset($block);

    // Формируем ответ

    successResponse([
        'object_id' => (int) $object['id'],
        'object_name' => $object['name'],
        'date' => $date,
        'total' => count($blocks),
        'blocks' => $blocks
    ], 'Список блокировок получен');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения блокировок',
        500
    );
}
