<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;
use RuntimeException;

/**
 * Соединение с MariaDB по сокету.
 *
 * Порт не указывается: host=localhost означает сокет, а pdo_mysql.default_socket
 * на этом хостинге задан. Порт 64000 из старой конфигурации игнорируется.
 *
 * sql_mode выставляется в пределах сессии и не задевает старые страницы,
 * которые работают в нестрогом режиме.
 */
final class Connection
{
    private const SESSION_SQL_MODE = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    /**
     * @param array{host: string, name: string, user: string, password: string} $db
     */
    public static function create(array $db): PDO
    {
        foreach (['host', 'name', 'user'] as $key) {
            if (!isset($db[$key]) || (string) $db[$key] === '') {
                throw new RuntimeException('Не задан параметр соединения: ' . $key);
            }
        }

        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=utf8mb4',
            $db['host'],
            $db['name']
        );

        $pdo = new PDO($dsn, (string) $db['user'], (string) ($db['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);

        $pdo->exec("SET SESSION sql_mode = '" . self::SESSION_SQL_MODE . "'");

        return $pdo;
    }
}
