<?php

require_once __DIR__ . '/../config/database.php';

try {
    $pdo = getDatabase();

    echo "Database connection successful!" . PHP_EOL;

    $stmt = $pdo->query("SHOW TABLES");
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

    echo "Total tables: " . count($tables) . PHP_EOL;
    echo PHP_EOL;

    foreach ($tables as $table) {
        echo $table . PHP_EOL;
    }

} catch (PDOException $e) {
    echo "Database connection error:" . PHP_EOL;
    echo $e->getMessage() . PHP_EOL;
    exit(1);
}