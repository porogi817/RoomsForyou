
<?php

require_once __DIR__ . '/../../config/auth.php';

// Отмена транзакции при ошибке

function userError(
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

    // Проверяем HTTP-метод

    if (!in_array($method, ['GET', 'PUT'], true)) {

        header('Allow: GET, PUT');

        errorResponse(
            'Метод запроса не поддерживается',
            405
        );
    }

    // GET — получение пользователей

    if ($method === 'GET') {

        $sql = "
            SELECT
                u.id,
                u.full_name,
                u.email,
                u.phone,
                r.name AS role,
                u.is_active,
                u.created_at,

                (
                    SELECT COUNT(*)
                    FROM bookings b
                    WHERE b.user_id = u.id
                ) AS booking_count

            FROM users u

            INNER JOIN roles r
                ON u.role_id = r.id

            WHERE 1 = 1
        ";

        $params = [];

        // Поиск по имени, email или телефону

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
                    LOCATE(?, u.full_name) > 0
                    OR LOCATE(?, u.email) > 0
                    OR LOCATE(?, u.phone) > 0
                )
            ";

            $params[] = $search;
            $params[] = $search;
            $params[] = $search;
        }

        // Фильтрация по роли

        $role = $_GET['role'] ?? 'all';

        if (!in_array(
            $role,
            ['all', 'user', 'admin'],
            true
        )) {

            errorResponse(
                'Некорректная роль',
                400
            );
        }

        if ($role !== 'all') {

            $sql .= " AND r.name = ?";

            $params[] = $role;
        }

        // Фильтрация по состоянию аккаунта

        $status = $_GET['status'] ?? 'all';

        if (!in_array(
            $status,
            ['all', 'active', 'blocked'],
            true
        )) {

            errorResponse(
                'Некорректный статус пользователя',
                400
            );
        }

        if ($status !== 'all') {

            $sql .= " AND u.is_active = ?";

            $params[] =
                $status === 'active' ? 1 : 0;
        }

        $sql .= "
            ORDER BY u.created_at DESC, u.id DESC
        ";

        $stmt = $pdo->prepare($sql);

        $stmt->execute($params);

        $users = $stmt->fetchAll();

        // Преобразуем данные

        foreach ($users as &$user) {

            $user['id'] =
                (int) $user['id'];

            $user['is_active'] =
                (bool) $user['is_active'];

            $user['booking_count'] =
                (int) $user['booking_count'];

            $user['can_block'] =
                $user['role'] !== 'admin'
                && $user['id'] !== $admin['id'];
        }

        unset($user);

        // Получаем общую статистику

        $stmt = $pdo->query("
            SELECT
                COUNT(*) AS total,

                SUM(
                    CASE
                        WHEN is_active = 1
                        THEN 1 ELSE 0
                    END
                ) AS active,

                SUM(
                    CASE
                        WHEN is_active = 0
                        THEN 1 ELSE 0
                    END
                ) AS blocked

            FROM users
        ");

        $statistics = $stmt->fetch();

        successResponse([
            'statistics' => [
                'total' => (int) $statistics['total'],
                'active' => (int) $statistics['active'],
                'blocked' => (int) $statistics['blocked']
            ],
            'total' => count($users),
            'users' => $users
        ], 'Список пользователей получен');
    }

    // PUT — изменение состояния аккаунта

    $userId = filter_var(
        $_GET['id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($userId === false) {

        errorResponse(
            'Некорректный ID пользователя',
            400
        );
    }

    $data = getJsonInput();

    // Проверяем новое состояние

    if (!isset($data['is_active']) ||
        !is_bool($data['is_active'])) {

        errorResponse(
            'Некорректное состояние аккаунта',
            400
        );
    }

    $isActive = $data['is_active'];

    // Запрещаем изменение собственного аккаунта

    if ($userId === $admin['id']) {

        errorResponse(
            'Нельзя изменить состояние собственного аккаунта',
            409
        );
    }

    // Начинаем транзакцию

    $pdo->beginTransaction();

    // Получаем и блокируем запись пользователя

    $stmt = $pdo->prepare("
        SELECT
            u.id,
            u.full_name,
            u.is_active,
            r.name AS role

        FROM users u

        INNER JOIN roles r
            ON u.role_id = r.id

        WHERE u.id = ?

        FOR UPDATE
    ");

    $stmt->execute([$userId]);

    $user = $stmt->fetch();

    if (!$user) {

        userError(
            $pdo,
            'Пользователь не найден',
            404
        );
    }

    // Запрещаем блокировку администраторов

    if ($user['role'] === 'admin') {

        userError(
            $pdo,
            'Нельзя изменить состояние администратора',
            409
        );
    }

    // Проверяем текущее состояние

    if ((bool) $user['is_active'] === $isActive) {

        $pdo->commit();

        successResponse([
            'id' => $userId,
            'is_active' => $isActive
        ], 'Состояние аккаунта уже установлено');
    }

    // Изменяем состояние пользователя

    $stmt = $pdo->prepare("
        UPDATE users
        SET is_active = ?
        WHERE id = ?
    ");

    $stmt->execute([
        $isActive ? 1 : 0,
        $userId
    ]);

    // Формируем действие для журнала

    $action = $isActive
        ? 'user_unblock'
        : 'user_block';

    $description = $isActive
        ? 'Разблокирован пользователь '
        : 'Заблокирован пользователь ';

    // Записываем действие администратора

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
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $admin['id'],
        $action,
        'user',
        $userId,
        $description . $user['full_name'],
        'success'
    ]);

    // Подтверждаем транзакцию

    $pdo->commit();

    successResponse([
        'id' => $userId,
        'full_name' => $user['full_name'],
        'is_active' => $isActive
    ], $isActive
        ? 'Пользователь успешно разблокирован'
        : 'Пользователь успешно заблокирован'
    );

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {

        $pdo->rollBack();
    }

    error_log($e->getMessage());

    errorResponse(
        'Ошибка управления пользователями',
        500
    );
}
