<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\SqlLog;
use App\Support\Config\Config;
use App\Support\View\View;
use PDO;
use Throwable;

/**
 * Диагностика каркаса: /_health (architecture.md §16).
 *
 * Раньше эта страница стояла на главной и печатала заодно список групп со ссылками на сумму
 * и статистику — временную замену страницы групп v2 (`instruments.php`). Список ушёл туда, где
 * его правят, — на `/settings/groups` (§5), а главная занялась своим делом: переходом на учёт
 * своей группы. Здесь остаётся то, за чем на эту страницу приходят: живо ли приложение, отвечает
 * ли база, каковы её настройки.
 *
 * Право — «Техобслуживание» (решение 74, §13, п. 30): страница показывает устройство системы —
 * версию PHP, базовый путь, каталог настроек, sql_mode сессии, число таблиц и строк в них, — и это
 * дело того, кто отвечает за всю систему, а не каждой группы. В v2 такой страницы не было вовсе:
 * проверять было нечего, приложение стояло одним куском.
 */
final class HealthController
{
    /**
     * Таблицы, по которым видно, что база на месте: люди, их занятость, дни работы и группы.
     *
     * Список открыт наружу нарочно: по нему же сверяется проверка страницы, и второй его копии
     * в проверке быть не должно — иначе «страница считает одно, а проверка другое» стало бы
     * возможным и незаметным (tests/Checks/HealthChecks.php).
     */
    public const COUNTED = ['Музыканты', 'Занятость', 'Дни', 'Группы'];

    public function __construct(
        private readonly Config $config,
        private readonly View $view,
        private readonly SqlLog $sqlLog,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function index(array $params = []): void
    {
        $this->view->render('health.php', [
            'title' => 'Диагностика',
            'config' => $this->config,
            'db' => $this->probeDatabase(),
        ]);
    }

    /**
     * Соединение — со счётчиком запросов (§16): запросы этой страницы попадают в её же подвал.
     *
     * @return array{ok: bool, error: string, version: string, tables: int, sql_mode: string,
     *               counts: array<string, int>}
     */
    private function probeDatabase(): array
    {
        try {
            $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        } catch (Throwable $e) {
            return self::unavailable($e->getMessage());
        }

        return self::inspect($pdo);
    }

    /**
     * Что удалось узнать о базе через готовое соединение.
     *
     * Отделено от соединения нарочно: тем же разбором пользуется проверка страницы — она открывает
     * соединение сама и смотрит на базу теми же запросами, а не вторым похожим набором. Иначе
     * страница и проверка расходились бы, и обе оставались бы правы по-своему.
     *
     * Ничего не бросается наружу: пустая база, закрытая база и база без прав — для этой страницы
     * одно и то же — «признака успеха нет», — а слова о беде печатает шаблон. Причину при этом
     * видно: она уезжает в `error`, и человек её читает.
     *
     * @return array{ok: bool, error: string, version: string, tables: int, sql_mode: string,
     *               counts: array<string, int>}
     */
    public static function inspect(PDO $pdo): array
    {
        $result = self::unavailable('');

        try {
            $result['version'] = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $result['sql_mode'] = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
            $result['tables'] = (int) $pdo->query(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
            )->fetchColumn();

            foreach (self::COUNTED as $table) {
                $result['counts'][$table] = (int) $pdo->query(
                    'SELECT COUNT(*) FROM `' . $table . '`'
                )->fetchColumn();
            }

            // Признак успеха — только после всех запросов: иначе сбой на счётчиках
            // выглядел бы как исправное соединение.
            $result['ok'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Ничего не известно — и, если сказано, почему.
     *
     * @return array{ok: bool, error: string, version: string, tables: int, sql_mode: string,
     *               counts: array<string, int>}
     */
    private static function unavailable(string $error): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'version' => '',
            'tables' => 0,
            'sql_mode' => '',
            'counts' => [],
        ];
    }
}
