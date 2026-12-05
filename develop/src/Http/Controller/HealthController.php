<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\SqlLog;
use App\Support\Config\Config;
use App\Support\View\View;
use Throwable;

/**
 * Первая страница каркаса: настройки найдены, БД отвечает, шлюз и маршрутизация
 * работают. Удаляется, когда появятся настоящие экраны.
 */
final class HealthController
{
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
            'title' => 'Каркас работает',
            'config' => $this->config,
            'db' => $this->probeDatabase(),
        ]);
    }

    /**
     * @return array{ok: bool, error: string, version: string, tables: int, sql_mode: string, counts: array<string, int>}
     */
    private function probeDatabase(): array
    {
        $result = [
            'ok' => false,
            'error' => '',
            'version' => '',
            'tables' => 0,
            'sql_mode' => '',
            'counts' => [],
        ];

        try {
            // Соединение со счётчиком запросов (§16): запросы этой страницы — в том числе
            // те, что делают проверки, — попадают в её же подвал.
            $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);

            $result['version'] = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $result['sql_mode'] = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
            $result['tables'] = (int) $pdo->query(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
            )->fetchColumn();

            foreach (['Музыканты', 'Занятость', 'Дни', 'Группы'] as $table) {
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
}
