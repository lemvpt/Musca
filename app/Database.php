<?php
declare(strict_types=1);

namespace Musca;

use PDO;
use RuntimeException;

final class Database
{
    private static ?PDO $pdo = null;
    private static string $driver = 'sqlite';

    public static function connect(array $config): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $dbConfig = $config['db'] ?? [];
        self::$driver = $dbConfig['driver'] ?? 'sqlite';

        if (self::$driver === 'sqlite') {
            $path = $dbConfig['sqlite_path'] ?? (rtrim((string)($config['data_dir'] ?? (__DIR__ . '/../data')), '/') . '/musca.sqlite');
            $dir = dirname($path);
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new RuntimeException('Unable to create data directory.');
            }
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA foreign_keys = ON;');
            $pdo->exec('PRAGMA busy_timeout = 5000;');
        } elseif (self::$driver === 'mysql') {
            $m = $dbConfig['mysql'] ?? [];
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $m['host'] ?? '127.0.0.1',
                (int)($m['port'] ?? 3306),
                $m['database'] ?? 'musca',
                $m['charset'] ?? 'utf8mb4'
            );
            $pdo = new PDO($dsn, $m['username'] ?? '', $m['password'] ?? '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } else {
            throw new RuntimeException('Unsupported database driver: ' . self::$driver);
        }

        self::$pdo = $pdo;
        Schema::ensure($pdo, self::$driver);

        return self::$pdo;
    }

    public static function driver(): string
    {
        return self::$driver;
    }
}
