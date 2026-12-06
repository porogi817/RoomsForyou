
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/response.php';
require_once __DIR__ . '/../config/session.php';

requireMethod('POST');

$data = getJsonInput();

// Проверка входных данных

if (!isset($data['email'], $data['password']) ||
    !is_string($data['email']) ||
    !is_string($data['password'])) {

    errorResponse(
        'Введите email и пароль',
        400
    );
}

$email = strtolower(trim($data['email']));
$password = $data['password'];

if (!filter_var($email, FILTER_VALIDATE_EMAIL) ||
    strlen($email) > 255) {
    errorResponse('Некорректный email', 400);
}

if (empty($password) ||
    strlen($password) > 72 ||
    strpos($password, "\0") !== false) {
    errorResponse('Некорректный пароль', 400);
}

try {

    $pdo = getDatabase();

    // Поиск пользователя и его роли

    $stmt = $pdo->prepare(
        "SELECT
            users.id,
            users.full_name,
            users.email,
            users.phone,
            users.password_hash,
            users.is_active,
            roles.name AS role
        FROM users
        INNER JOIN roles
            ON users.role_id = roles.id
        WHERE users.email = ?"
    );

    $stmt->execute([$email]);

    $user = $stmt->fetch();

    // Проверка пароля

    if (!$user || !password_verify(
        $password,
        $user['password_hash']
    )) {
        errorResponse(
            'Неверный email или пароль',
            401
        );
    }

    // Проверка активности аккаунта

    if (!(bool) $user['is_active']) {
        errorResponse(
            'Ваш аккаунт заблокирован',
            403
        );
    }

    // Запись авторизации в журнал

    $stmt = $pdo->prepare(
        "INSERT INTO action_logs
        (user_id, action_type, entity_type,
         entity_id, description, result)
        VALUES (?, ?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $user['id'],
        'login',
        'user',
        $user['id'],
        'Успешная авторизация пользователя',
        'success'
    ]);

    // Создание сессии

    startSession();

    if (!session_regenerate_id(true)) {
        throw new RuntimeException(
            'Не удалось обновить сессию'
        );
    }

    $_SESSION = [];

    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['role'] = $user['role'];

    // Успешный ответ

    successResponse([
        'id' => (int) $user['id'],
        'full_name' => $user['full_name'],
        'email' => $user['email'],
        'phone' => $user['phone'],
        'role' => $user['role']
    ], 'Авторизация прошла успешно');

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка при авторизации',
        500
    );
}
