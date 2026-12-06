
<?php

require_once __DIR__ . '/../config/auth.php';

requireMethod('POST');

try {

    $user = requireAuth();

    $pdo = getDatabase();

    // Записываем выход в журнал действий

    $stmt = $pdo->prepare(
        "INSERT INTO action_logs
        (user_id, action_type, entity_type,
         entity_id, description, result)
        VALUES (?, ?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $user['id'],
        'logout',
        'user',
        $user['id'],
        'Выход пользователя из аккаунта',
        'success'
    ]);

    // Очищаем данные сессии

    $_SESSION = [];

    // Удаляем cookie сессии

    if (ini_get('session.use_cookies')) {

        $params = session_get_cookie_params();

        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite']
        ]);
    }

    // Удаляем сессию на сервере

    session_destroy();

    successResponse(
        null,
        'Вы успешно вышли из аккаунта'
    );

} catch (Throwable $e) {

    error_log($e->getMessage());

    errorResponse(
        'Ошибка при выходе из аккаунта',
        500
    );
}
