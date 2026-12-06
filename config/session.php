
<?php

function startSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_name('ROOMSFORYOU_SESSION');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS'])
                    && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax'
    ]);

    if (!session_start()) {
        throw new RuntimeException(
            'Не удалось создать сессию'
        );
    }
}
