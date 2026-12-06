
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/response.php';

requireMethod('GET');

try {

    $pdo = getDatabase();

    // Получаем категории и количество активных помещений

    $stmt = $pdo->query("
        SELECT
            c.id,
            c.name,
            COUNT(o.id) AS object_count

        FROM categories c

        LEFT JOIN objects o
            ON c.id = o.category_id
            AND o.is_active = 1

        GROUP BY c.id, c.name

        ORDER BY c.id ASC
    ");

    $categories = $stmt->fetchAll();

    // Преобразуем числовые значения

    foreach ($categories as &$category) {

        $category['id'] =
            (int) $category['id'];

        $category['object_count'] =
            (int) $category['object_count'];
    }

    unset($category);

    // Возвращаем ответ

    successResponse([
        'total' => count($categories),
        'categories' => $categories
    ], 'Список категорий получен');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения категорий',
        500
    );
}
