
<?php

require_once __DIR__ . '/../../config/auth.php';

requireMethod('GET');

try {

    // Проверяем права администратора

    $admin = requireAdmin();

    session_write_close();

    $pdo = getDatabase();

    // Основной SQL-запрос

    $sql = "
        SELECT
            l.id,
            l.user_id,
            u.full_name AS user_name,
            u.email AS user_email,
            l.action_type,
            l.entity_type,
            l.entity_id,
            l.description,
            l.result,
            l.created_at

        FROM action_logs l

        LEFT JOIN users u
            ON l.user_id = u.id

        WHERE 1 = 1
    ";

    $params = [];

    // Фильтрация по типу действия

    if (isset($_GET['action_type'])) {

        $actionType = $_GET['action_type'];

        if (!is_string($actionType) ||
            !preg_match(
                '/^[a-z_]{1,100}$/D',
                $actionType
            )) {

            errorResponse(
                'Некорректный тип действия',
                400
            );
        }

        $sql .= " AND l.action_type = ?";

        $params[] = $actionType;
    }

    // Фильтрация по типу объекта

    if (isset($_GET['entity_type'])) {

        $entityType = $_GET['entity_type'];

        if (!is_string($entityType) ||
            !preg_match(
                '/^[a-z_]{1,100}$/D',
                $entityType
            )) {

            errorResponse(
                'Некорректный тип объекта',
                400
            );
        }

        $sql .= " AND l.entity_type = ?";

        $params[] = $entityType;
    }

    // Фильтрация по пользователю

    if (isset($_GET['user_id'])) {

        $userId = filter_var(
            $_GET['user_id'],
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($userId === false) {

            errorResponse(
                'Некорректный ID пользователя',
                400
            );
        }

        $sql .= " AND l.user_id = ?";

        $params[] = $userId;
    }

    // Фильтрация по результату действия

    if (isset($_GET['result'])) {

        $result = $_GET['result'];

        if (!in_array(
            $result,
            ['success', 'error'],
            true
        )) {

            errorResponse(
                'Некорректный результат действия',
                400
            );
        }

        $sql .= " AND l.result = ?";

        $params[] = $result;
    }

    // Фильтрация по дате

    if (isset($_GET['date'])) {

        $date = $_GET['date'];

        if (!is_string($date) ||
            !preg_match(
                '/^\d{4}-\d{2}-\d{2}$/D',
                $date
            )) {

            errorResponse(
                'Некорректный формат даты',
                400
            );
        }

        $dateObject =
            DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $date,
                new DateTimeZone('Europe/Moscow')
            );

        if (!$dateObject ||
            $dateObject->format('Y-m-d') !== $date ||
            (int) $dateObject->format('Y') < 1000 ||
            $date === '9999-12-31') {

            errorResponse(
                'Некорректная дата',
                400
            );
        }

        $sql .= "
            AND l.created_at >= ?
            AND l.created_at < ?
        ";

        $params[] = $dateObject->format(
            'Y-m-d H:i:s'
        );

        $params[] = $dateObject
            ->modify('+1 day')
            ->format('Y-m-d H:i:s');
    }

    // Поиск по описанию, имени и email

    $search = $_GET['search'] ?? '';

    if (!is_string($search) ||
        mb_strlen($search) > 255) {

        errorResponse(
            'Некорректный поисковый запрос',
            400
        );
    }

    $search = trim($search);

    if ($search !== '') {

        $sql .= "
            AND (
                LOCATE(?, l.description) > 0
                OR LOCATE(?, u.full_name) > 0
                OR LOCATE(?, u.email) > 0
            )
        ";

        $params[] = $search;
        $params[] = $search;
        $params[] = $search;
    }

    // Настройка постраничной загрузки

    $page = filter_var(
        $_GET['page'] ?? 1,
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1,
                'max_range' => 1000000
            ]
        ]
    );

    $limit = filter_var(
        $_GET['limit'] ?? 50,
        FILTER_VALIDATE_INT,
        [
            'options' => [
                'min_range' => 1,
                'max_range' => 100
            ]
        ]
    );

    if ($page === false || $limit === false) {

        errorResponse(
            'Некорректные параметры страницы',
            400
        );
    }

    $offset = ($page - 1) * $limit;

    // Подсчитываем количество записей

    $countSql = "
        SELECT COUNT(*)
        FROM ($sql) AS filtered_logs
    ";

    $stmt = $pdo->prepare($countSql);

    $stmt->execute($params);

    $total = (int) $stmt->fetchColumn();

    // Сортируем и ограничиваем результат

    $sql .= "
        ORDER BY l.created_at DESC, l.id DESC
        LIMIT ? OFFSET ?
    ";

    $stmt = $pdo->prepare($sql);

    $index = 1;

    foreach ($params as $param) {

        $stmt->bindValue(
            $index++,
            $param,
            is_int($param)
                ? PDO::PARAM_INT
                : PDO::PARAM_STR
        );
    }

    $stmt->bindValue(
        $index++,
        $limit,
        PDO::PARAM_INT
    );

    $stmt->bindValue(
        $index,
        $offset,
        PDO::PARAM_INT
    );

    $stmt->execute();

    $logs = $stmt->fetchAll();

    // Преобразуем числовые значения

    foreach ($logs as &$log) {

        $log['id'] =
            (int) $log['id'];

        $log['user_id'] =
            $log['user_id'] !== null
            ? (int) $log['user_id']
            : null;

        $log['entity_id'] =
            $log['entity_id'] !== null
            ? (int) $log['entity_id']
            : null;
    }

    unset($log);

    // Формируем ответ

    successResponse([

        'total' => $total,

        'page' => $page,

        'limit' => $limit,

        'total_pages' => (int) ceil(
            $total / $limit
        ),

        'logs' => $logs

    ], 'Журнал действий получен');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка получения журнала действий',
        500
    );
}
