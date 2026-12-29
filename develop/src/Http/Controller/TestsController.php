<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\SqlLog;
use App\Support\Config\Config;
use App\Support\View\View;
use App\Tests\Checks\AuthChecks;
use App\Tests\Checks\CalendarChecks;
use App\Tests\Checks\DayChecks;
use App\Tests\Checks\DayEditChecks;
use App\Tests\Checks\DaySaveChecks;
use App\Tests\Checks\DayScreenChecks;
use App\Tests\Checks\GroupAdminChecks;
use App\Tests\Checks\GroupChecks;
use App\Tests\Checks\GroupNormChecks;
use App\Tests\Checks\HealthChecks;
use App\Tests\Checks\MaintenanceChecks;
use App\Tests\Checks\MenuChecks;
use App\Tests\Checks\MetaChecks;
use App\Tests\Checks\ParamsChecks;
use App\Tests\Checks\PeriodChecks;
use App\Tests\Checks\PointsChecks;
use App\Tests\Checks\RunChecks;
use App\Tests\Checks\SettingsChecks;
use App\Tests\Checks\SqlLogChecks;
use App\Tests\Checks\StatsChecks;
use App\Tests\Checks\StatisticsChecks;
use App\Tests\Checks\SumScreenChecks;
use App\Tests\Checks\UserAdminChecks;
use App\Tests\Support\CheckRunner;
use Throwable;

/**
 * Страница проверок: /_tests (architecture.md §5).
 *
 * PHPUnit на хостинге запустить нечем: Composer недоступен, vendor/ туда не выгрузить
 * (architecture.md §1). Поэтому проверки выполняются здесь — теми же классами, что
 * понадобились бы и PHPUnit (tests/Checks), и с тем же набором случаев (architecture.md §12:
 * «PHPUnit, запуск по /develop/_tests»).
 *
 * Доступ закрыт шлюзом разработки. Право «Техобслуживание» появится, когда будет система прав:
 * тогда эта страница станет первой, где оно понадобится.
 */
final class TestsController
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
        $pdo = null;
        $error = '';
        $version = '';
        // Параметры соединения нужны ещё и проверке счётчика: она открывает своё соединение
        // с теми же настройками (tests/Checks/SqlLogChecks), и оно должно получиться таким же.
        $db = (array) $this->config->get('db', []);

        try {
            // Соединение со счётчиком запросов (§16): запросы этой страницы, вместе с запросами
            // самих проверок, попадают в её же подвал.
            $pdo = Connection::create($db, $this->sqlLog);
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        } catch (Throwable $e) {
            // Отсутствие базы — не ошибка страницы: проверки на PHP выполнимы и без неё.
            $pdo = null;
            $error = $e->getMessage();
        }

        $runner = new CheckRunner();

        // Предупреждение PHP — находка прогона (решение 137), и счёт заводится до первого случая:
        // считать нужно и то, что случаи говорят мимо своих сверок.
        $runner->watchPhp();

        // Тот же порядок и те же случаи, что в консоли (tests/run.php): расхождение между
        // страницей и командой означало бы, что проверки зависят от способа запуска.
        // Меню каркаса — первым: оно не читает ни базы, ни настроек.
        MenuChecks::run($runner);
        // Правила самого прогона — сразу за каркасом: случаю нужны только файлы, ни базы,
        // ни настроек, а сторожит он то, на чём стоят все остальные случаи (решение 137).
        RunChecks::run($runner);
        GroupChecks::run($runner, $pdo);
        MetaChecks::run($runner, $pdo);
        CalendarChecks::run($runner, $pdo);
        PointsChecks::run($runner, $pdo);
        DayChecks::run($runner, $pdo);
        PeriodChecks::run($runner, $pdo);
        StatsChecks::run($runner, $pdo);
        SettingsChecks::run($runner, $pdo, $this->config);
        DayScreenChecks::run($runner, $pdo, $this->config);
        // Форма правки — после экрана дня: она читает те же строки, но с сырой оплатой,
        // и проверяется тем же слоем, которым её открывает страница правки.
        DayEditChecks::run($runner, $pdo);
        // Запись дня — после формы правки: она проверяет то самое, что форма присылает, и пишет
        // день по-настоящему — в копию базы, за 1899 год, убирая за собой в любом случае. Идёт
        // до экранов суммы и статистики: они считают по настоящим дням, и чужих строк им не надо.
        DaySaveChecks::run($runner, $pdo);
        SumScreenChecks::run($runner, $pdo);
        StatisticsChecks::run($runner, $pdo);
        // Диагностика — после экранов: она показывает устройство системы, и проверяется тем же
        // разбором базы, каким пользуется сама.
        HealthChecks::run($runner, $pdo, $this->config);
        // Вход, права и сессия — после экранов: случаи заводят выдуманных музыкантов в копии базы
        // и убирают за собой, а экраны считают музыкантов и дни, и чужих строк им видеть не надо.
        AuthChecks::run($runner, $pdo);
        // Экран «Управление группой» — после входа: он открывается правом «Администрирование»,
        // а случаи заводят своих выдуманных людей и убирают их за собой.
        UserAdminChecks::run($runner, $pdo);
        // Экран «Группы» — после музыкантов: он заводит свою группу для проверки записи
        // и убирает её за собой в любом случае, а чужие группы не трогает вовсе.
        GroupAdminChecks::run($runner, $pdo);
        // Норма оплаты своей группы — после групп: экран новый, и он пишет в ту же таблицу,
        // что список групп, но другую колонку и другим правом. Случаи заводят свою группу
        // и убирают её за собой в любом случае, а норм настоящих групп не трогают вовсе.
        GroupNormChecks::run($runner, $pdo);
        // Переключатель техобслуживания — последним из экранов настроек: он трогает не группу,
        // а всю базу (§9), и потому идёт после всего, что на состояние базы смотрит: закрытая база
        // закрыта и входу, и каждой странице. Случай возвращает переключатель в `finally`, поэтому
        // соседям по прогону он достаётся таким, каким был, — но читать его до этой уборки нельзя.
        MaintenanceChecks::run($runner, $pdo);
        // Экран «Параметры» — после техобслуживания и перед счётчиком запросов: он меняет
        // настройки, от которых зависят другие страницы (шаг минут, знаки, сдвиг дня),
        // и потому идёт последним из тех, кто на эти настройки смотрит. Свои строки он
        // возвращает в `finally`.
        ParamsChecks::run($runner, $pdo, $this->config);
        // Счётчик запросов — последним: он проверяет и каркас, и само соединение, то есть то,
        // на чём стоят все предыдущие проверки.
        SqlLogChecks::run($runner, $pdo, $db);

        $this->view->render('tests.php', [
            'title' => 'Проверки',
            'groups' => $runner->grouped(),
            'summary' => $runner->summary(),
            'environment' => [
                'php' => PHP_VERSION,
                'dbName' => (string) $this->config->get('db.name', ''),
                'dbOk' => $pdo !== null,
                'dbError' => $error,
                'dbVersion' => $version,
            ],
        ]);
    }
}
