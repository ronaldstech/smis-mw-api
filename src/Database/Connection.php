<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;

final class Connection
{
    public static function get(): PDO
    {
        $config = require __DIR__ . '/../../config/config.php';
        $database = $config['database'];
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $database['host'], $database['name']);

        return new PDO($dsn, $database['user'], $database['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
