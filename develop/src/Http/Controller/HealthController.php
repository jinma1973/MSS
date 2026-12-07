<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\SqlLog;
use App\Infrastructure\Database\StatsRepository;
use App\Support\Config\Config;
use App\Support\View\View;
use Throwable;

/**
 * Первая страница каркаса: настройки найдены, БД отвечает, шлюз и маршрутизация
 * работают. Удаляется, когда появятся настоящие экраны.
 *
 * Кроме состояния каркаса на ней напечатан список групп со ссылками на сумму и статистику
 * за весь учётный период. Это временная замена страницы групп из v2 (`instruments.php`) —
 * там список вёл на сумму и назывался так же («Группа скрипок»). Нужен он затем, чтобы сверить
 * новый расчёт со старой системой глазами, группой за группой. Вместе со страницей список
 * исчезнет: настоящее его место — `/settings/groups` (architecture.md §5).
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
        $db = $this->probeDatabase();

        $this->view->render('health.php', [
            'title' => 'Каркас работает',
            'config' => $this->config,
            'db' => $db,
            // Список групп — из того же соединения, что и всё остальное на этой странице:
            // второго соединения ради ссылок не открываем.
            'groups' => $db['groups'],
        ]);
    }

    /**
     * @return array{ok: bool, error: string, version: string, tables: int, sql_mode: string,
     *               counts: array<string, int>,
     *               groups: list<array{Название: string, Сумма: string, Статистика: string}>}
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
            'groups' => [],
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

            // Список групп читается тоже до признака успеха: не прочитался он — страница
            // должна сказать, что базы нет, а не показать пустой список групп.
            foreach (self::groupLinks((new GroupRepository($pdo))->all(), date('Y-m-d')) as $link) {
                $result['groups'][] = $link;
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
     * Список групп со ссылками на сумму и статистику за весь учётный период.
     *
     * Адрес собирается здесь, а не в шаблоне: так же устроены экраны дня, суммы и статистики,
     * и по той же причине — адрес это правило, а не разметка.
     *
     * Параметров в адресах нет намеренно:
     *
     *   - у суммы отсутствующий период и означает весь учётный период группы: начало и конец
     *     берутся из границ учёта (PeriodRange), а у группы без дней подставляется сегодняшний
     *     день. Так же вела себя и v2 — ссылка из instruments.php шла на show_sum.php
     *     без дат;
     *   - статистика открывается третьим уровнем (StatsRepository::LEVEL_YEARS) — «весь учётный
     *     период». Дата в адресе обязательна, и в неё подставляется сегодняшняя: на третьем
     *     уровне она в расчёт не входит, а «сегодня» — единственный день, который известен без
     *     чтения границ учёта каждой группы.
     *
     * Латиница кодируется: имя группы может быть кириллицей или с пробелом, и некодированное
     * имя в адресе поехало бы по строкам.
     *
     * Функция открыта для проверок: адрес — это правило, и проверять его надо без базы и без
     * разметки, на выдуманных группах.
     *
     * @param list<array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}> $groups
     * @param string $today сегодняшняя дата, ГГГГ-ММ-ДД — дата в адресе статистики
     *
     * @return list<array{Название: string, Сумма: string, Статистика: string}>
     */
    public static function groupLinks(array $groups, string $today): array
    {
        $links = [];

        foreach ($groups as $group) {
            $latin = rawurlencode((string) $group['Instrument']);

            $links[] = [
                // Подпись — «Ирм», как в v2: список читался «Группа скрипок».
                'Название' => (string) $group['Ирм'],
                'Сумма' => url('/sum/' . $latin),
                'Статистика' => url('/statistics/' . $latin . '/' . $today
                    . '?level=' . StatsRepository::LEVEL_YEARS),
            ];
        }

        return $links;
    }
}
