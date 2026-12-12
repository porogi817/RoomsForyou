<?php

function getDatabase(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    // Значения по умолчанию для локального XAMPP.
    // Для отдельной тестовой БД задайте ROOMSFORYOU_DB_NAME.
    $host = getenv('ROOMSFORYOU_DB_HOST') ?: '127.0.0.1';
    $port = getenv('ROOMSFORYOU_DB_PORT') ?: '3306';
    $dbname = getenv('ROOMSFORYOU_DB_NAME') ?: 'roomsforyou';
    $username = getenv('ROOMSFORYOU_DB_USER') ?: 'root';
    $password = getenv('ROOMSFORYOU_DB_PASSWORD');
    $password = $password === false ? '' : $password;
    $charset = 'utf8mb4';

    $dsn = "mysql:host=$host;port=$port;dbname=$dbname;charset=$charset";
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ];

    $connection = new PDO($dsn, $username, $password, $options);
    // Время создания записей согласовано с календарём Europe/Moscow.
    $connection->exec("SET time_zone = '+03:00'");
    $pdo = $connection;

    return $pdo;
}
