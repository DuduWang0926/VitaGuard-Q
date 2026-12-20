<?php
declare(strict_types=1);

final class Database
{
    public static function connect(): PDO
    {
        $host = self::required('DB_HOST');
        $name = self::required('MYSQL_DATABASE');
        $pdo = new PDO(
            "mysql:host=$host;dbname=$name;charset=utf8mb4",
            self::required('MYSQL_USER'),
            self::required('MYSQL_PASSWORD'),
            [
                PDO::ATTR_TIMEOUT => 3,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                Pdo\Mysql::ATTR_MULTI_STATEMENTS => false,
            ]
        );
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    private static function required(string $key): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException("Missing $key");
        }
        return $value;
    }
}
