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
     * Значения приходят из config.php и local.php: ключа «password» может не быть,
     * типы не гарантированы — поэтому проверяем на месте, а не обещаем в типе.
     *
     * Второй аргумент — счётчик запросов (architecture.md §16, «Показ запросов внизу страницы»).
     * Со включённым счётчиком соединение открывается классом TimedPdo: то же PDO, но каждый
     * запрос получает секундомер, а время уходит в подвал страницы. Аргумент необязательный
     * нарочно: знать о диагностике должны только те, кто её показывает, — точка входа и страница
     * проверок (консольному прогону подвал не нужен). Счётчик с обоими выключенными ключами
     * (SqlLog::on) равносилен его отсутствию: соединение остаётся обычным PDO.
     *
     * @param array<string, mixed> $db
     */
    public static function create(array $db, ?SqlLog $log = null): PDO
    {
        $host = (string) ($db['host'] ?? '');
        $name = (string) ($db['name'] ?? '');
        $user = (string) ($db['user'] ?? '');
        $password = (string) ($db['password'] ?? '');

        foreach (['host' => $host, 'name' => $name, 'user' => $user] as $key => $value) {
            if ($value === '') {
                throw new RuntimeException('Не задан параметр соединения: ' . $key);
            }
        }

        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $name);

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];

        if ($log !== null && $log->on()) {
            $timed = new TimedPdo($dsn, $user, $password, $options);
            $timed->useLog($log);
            $pdo = $timed;
        } else {
            // Диагностика выключена — и в соединении её нет: обычное PDO, без секундомера
            // и без подмены класса запроса. Плата за выключенный подвал — ноль.
            $pdo = new PDO($dsn, $user, $password, $options);
        }

        // Настройка sql_mode идёт через то же соединение и в подвал тоже попадает: она и правда
        // выполняется в базе, и скрыть её значило бы показать не всё время страницы.
        $pdo->exec("SET SESSION sql_mode = '" . self::SESSION_SQL_MODE . "'");

        return $pdo;
    }
}
