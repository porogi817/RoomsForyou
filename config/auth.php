
<?php

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/response.php';
require_once __DIR__ . '/session.php';

// Получение текущего пользователя

function requireAuth(): array
{
    startSession();

    if (empty($_SESSION['user_id'])) {
        errorResponse(
            'Необходима авторизация',
            401
        );
    }

    $pdo = getDatabase();

    $stmt = $pdo->prepare(
        "SELECT
            users.id,
            users.full_name,
            users.email,
            users.phone,
            users.is_active,
            users.created_at,
            roles.name AS role
        FROM users
        INNER JOIN roles
            ON users.role_id = roles.id
        WHERE users.id = ?"
    );

    $stmt->execute([
        $_SESSION['user_id']
    ]);

    $user = $stmt->fetch();

    if (!$user) {

        $_SESSION = [];
        session_destroy();

        errorResponse(
            'Пользователь не найден',
            401
        );
    }

    if (!(bool) $user['is_active']) {

        $_SESSION = [];
        session_destroy();

        errorResponse(
            'Ваш аккаунт заблокирован',
            403
        );
    }

    $_SESSION['role'] = $user['role'];

    $user['id'] = (int) $user['id'];
    $user['is_active'] = (bool) $user['is_active'];

    return $user;
}

// Проверка прав администратора

function requireAdmin(): array
{
    $user = requireAuth();

    if ($user['role'] !== 'admin') {
        errorResponse(
            'Недостаточно прав доступа',
            403
        );
    }

    return $user;
}
