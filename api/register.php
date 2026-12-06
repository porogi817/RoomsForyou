
<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/response.php';

requireMethod('POST');

$data = getJsonInput();

// Проверка типов входных данных

foreach (['full_name', 'email', 'phone', 'password'] as $field) {
    if (!isset($data[$field]) || !is_string($data[$field])) {
        errorResponse('Некорректное поле: ' . $field, 400);
    }
}

// Получение данных пользователя

$fullName = trim($data['full_name']);
$email = strtolower(trim($data['email']));
$phone = trim($data['phone']);
$password = $data['password'];

// Проверка имени

if (mb_strlen($fullName) < 2 ||
    mb_strlen($fullName) > 150) {
    errorResponse(
        'Имя должно содержать от 2 до 150 символов',
        400
    );
}

// Проверка электронной почты

if (!filter_var($email, FILTER_VALIDATE_EMAIL) ||
    strlen($email) > 255) {
    errorResponse(
        'Введите корректный email',
        400
    );
}

// Проверка номера телефона

if (!preg_match('/^\+?[0-9\s()-]{7,30}$/', $phone) ||
    strlen(preg_replace('/\D/', '', $phone)) < 7 ||
    strlen(preg_replace('/\D/', '', $phone)) > 15) {
    errorResponse(
        'Введите корректный номер телефона',
        400
    );
}

// Проверка пароля

if (mb_strlen($password) < 8 ||
    strlen($password) > 72 ||
    strpos($password, "\0") !== false) {
    errorResponse(
        'Пароль должен содержать минимум 8 символов и не более 72 байт',
        400
    );
}

try {

    $pdo = getDatabase();

    // Проверяем существование пользователя

    $stmt = $pdo->prepare(
        "SELECT id FROM users WHERE email = ?"
    );

    $stmt->execute([$email]);

    if ($stmt->fetch()) {
        errorResponse(
            'Пользователь с таким email уже существует',
            409
        );
    }

    // Получаем идентификатор роли user

    $stmt = $pdo->prepare(
        "SELECT id FROM roles WHERE name = ?"
    );

    $stmt->execute(['user']);

    $role = $stmt->fetch();

    if (!$role) {
        errorResponse(
            'Роль пользователя не найдена',
            500
        );
    }

    // Хешируем пароль

    $passwordHash = password_hash(
        $password,
        PASSWORD_DEFAULT
    );

    // Начинаем транзакцию

    $pdo->beginTransaction();

    // Добавляем пользователя

    $stmt = $pdo->prepare(
        "INSERT INTO users
        (role_id, full_name, email, phone, password_hash)
        VALUES (?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $role['id'],
        $fullName,
        $email,
        $phone,
        $passwordHash
    ]);

    $userId = (int) $pdo->lastInsertId();

    // Записываем действие в журнал

    $stmt = $pdo->prepare(
        "INSERT INTO action_logs
        (user_id, action_type, entity_type,
         entity_id, description, result)
        VALUES (?, ?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $userId,
        'register',
        'user',
        $userId,
        'Регистрация нового пользователя',
        'success'
    ]);

    $pdo->commit();

    // Возвращаем успешный ответ

    successResponse([
        'id' => $userId,
        'full_name' => $fullName,
        'email' => $email,
        'phone' => $phone,
        'role' => 'user'
    ], 'Регистрация прошла успешно', 201);

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if ($e instanceof PDOException &&
        ($e->errorInfo[1] ?? null) == 1062) {
        errorResponse(
            'Пользователь с таким email уже существует',
            409
        );
    }

    error_log($e->getMessage());

    errorResponse(
        'Ошибка при регистрации пользователя',
        500
    );
}
