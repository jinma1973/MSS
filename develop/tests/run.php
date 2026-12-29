<?php
/**
 * Прогон проверок из консоли:  php tests/run.php
 *
 * Нужен там, где SSH есть, а Composer и PHPUnit запустить нечем: тот же набор случаев
 * и тот же класс проверок (tests/Checks/PointsChecks.php), что и на странице /_tests,
 * только отчёт — текстом в консоль.
 *
 * Сторонних библиотек не требует: autoload.php и каталог config выше веб-корня.
 * Код возврата: 0 — непройденных нет, 1 — есть, 2 — не найдены настройки или в отборе
 * чужое название случая.
 *
 * Разметки здесь нет намеренно: страница /_tests и эта команда прогоняют один и тот же набор,
 * и расхождение между ними означало бы, что проверки зависят от способа запуска. Отчёт при этом
 * разный, и это тоже нарочно: страница печатает всё, а команда умеет печатать только непройденное
 * (`--errors`) или всё (`--full`). Полный отчёт на весь набор в окно терминала не помещается
 * и обрезается на середине, а обрезанный отчёт хуже короткого: ошибку в нём как
 * раз и не видно. Набор случаев отчёт не меняет — см. пояснение перед печатью.
 */

declare(strict_types=1);

use App\Infrastructure\Database\Connection;
use App\Support\Config\Config;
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

if (PHP_SAPI !== 'cli') {
    // Файл лежит внутри веб-корня: без этой проверки его можно было бы открыть браузером.
    http_response_code(403);
    echo "Только для консоли: php tests/run.php\n";

    return;
}

// Точка входа объявляет APP_ROOT до подключения помощников: от него считается путь к статике
// (asset). Прогон собирает настоящий каркас страницы, поэтому и окружение объявляет такое же.
if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require dirname(__DIR__) . '/autoload.php';

// Помощники шаблонов (e, url, asset) подключает точка входа — в вебе это index.php.
// Проверка экрана дня собирает разметку настоящими шаблонами, поэтому без них прогон
// падал бы на «undefined function url()». Файл защищён проверками function_exists,
// так что повторное подключение ему не вредит.
require dirname(__DIR__) . '/src/Support/View/helpers.php';

// Каталог config лежит рядом с www/, но в консоль мы попадаем через симлинк
// (/orchestra.host.ru -> zenon.migration/orchestra.host.ru/www), поэтому поднимаемся
// вверх по РЕАЛЬНОМУ пути, а не по тому, каким нас вызвали: иначе симлинк на каждом
// шаге вверх сбивает отсчёт, и config остаётся в стороне. Заодно годится после
// переезда в корень, где tests/ окажется выше.
$configDirectories = [];
$base = realpath(__DIR__) ?: __DIR__;

for ($level = 1; $level <= 5; $level++) {
    $directory = dirname($base, $level) . '/config';

    if (is_file($directory . '/config.php')) {
        $configDirectories[] = $directory;
    }
}

if ($configDirectories === []) {
    fwrite(STDERR, "Каталог config не найден выше: " . $base . "\n");

    exit(2);
}

try {
    $config = Config::load($configDirectories);
} catch (Throwable $e) {
    fwrite(STDERR, "Настройки не найдены: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Искал: " . implode(', ', $configDirectories) . "\n");

    exit(2);
}

date_default_timezone_set((string) $config->get('app.timezone', 'Europe/Moscow'));

// В консольном chroot сокета MariaDB нет, хотя порт 3306 открыт, поэтому хост можно
// переопределить аргументом:  php tests/run.php --host=127.0.0.1
// Веб-страница /_tests при этом остаётся на сокете из config/local.php: параметр
// существует ровно из-за разницы между средами запуска, а не как настройка приложения.
$db = (array) $config->get('db', []);
$dbHostOverride = null;

/**
 * Отбор случаев: null — весь набор.
 *
 * @var list<string>|null $onlyCases
 */
$onlyCases = null;

// Отчёт: --errors — только непройденное и пропущенное, --full — всё (это же умолчание).
// Флаг отчёта не меняет ни набора случаев, ни их порядка: меняется только печать, поэтому
// шаг закрывается по короткому отчёту так же, как по полному.
$errorsOnly = false;

foreach (array_slice($argv ?? [], 1) as $argument) {
    if (str_starts_with($argument, '--host=')) {
        $dbHostOverride = substr($argument, strlen('--host='));
    }

    // Следующий флаг сильнее предыдущего: --full после --errors возвращает полный отчёт.
    // Так довод из progon.sh (он подставляет --errors первым) отменяется доводом человека.
    if ($argument === '--errors') {
        $errorsOnly = true;
    }

    if ($argument === '--full') {
        $errorsOnly = false;
    }

    // Отбор промежуточной проверки: --only=DayEditChecks или через запятую. По умолчанию
    // (и всегда перед выкладкой) идёт весь набор: см. пояснение у вызова случаев ниже.
    if (str_starts_with($argument, '--only=')) {
        $onlyCases = array_values(array_filter(
            array_map('trim', explode(',', substr($argument, strlen('--only=')))),
            static fn (string $name): bool => $name !== ''
        ));
    }
}

if ($dbHostOverride !== null) {
    $db['host'] = $dbHostOverride;
}

$pdo = null;
$dbError = '';
$dbName = '';
$dbVersion = '';

try {
    $pdo = Connection::create($db);
    $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $dbVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
} catch (Throwable $e) {
    // Без базы проверки формулы на PHP всё равно выполняются: это не ошибка запуска.
    $pdo = null;
    $dbError = $e->getMessage();

    if ($dbHostOverride === null) {
        $dbError .= '; в консоли помогает --host=127.0.0.1 (соединение по TCP)';
    }
}

$runner = new CheckRunner();

// Предупреждение PHP — находка прогона (решение 137), и счёт заводится до первого случая:
// считать нужно и то, что случаи говорят мимо своих сверок. Заводится один раз на прогон.
$runner->watchPhp();

// ─── Какие случаи идут в этот прогон ────────────────────────────────────────────
//
// По умолчанию — все, и это правило: набор случаев один и тот же у страницы /_tests и у консоли
// (см. выше), и расхождение между ними означало бы, что проверки зависят от способа запуска.
// Но во время работы бывает нужно быстро проверить только что написанное:
//
//     php tests/run.php --host=127.0.0.1 --only=DayEditChecks
//
// Тогда идут только названные случаи (классы из tests/Checks), порядок между ними остаётся тем
// же — он значим (см. ниже). Это послабление для промежуточной проверки, а не способ закрыть
// шаг: перед выкладкой набор прогоняется целиком, иначе непройденное просто не станет видно.
// Названия, которого в наборе нет, — ошибка запуска, а не молчаливый пропуск: опечатка не
// должна выглядеть как «всё чисто».
$knownCases = [];
$wanted = static function (string $name) use ($onlyCases, &$knownCases): bool {
    $knownCases[] = $name;

    return $onlyCases === null || in_array($name, $onlyCases, true);
};

// Порядок — от простого к сложному: правила прогона и меню каркаса (ни то, ни другое не читает
// ни базы, ни настроек), группы и границы учёта (без них не выбрать данные для
// остальных проверок), формула, календарь и состояния дня, день, сумма за период, статистика,
// настройки. Календарь идёт после границ учёта: он сверяет свои состояния с экраном дня,
// а для этого нужны группы, у которых эти границы посчитаны. Экраны идут последними:
// экран дня читает настройки (порог «нет данных», первый день недели), а экран суммы —
// после него, потому что оба показывают один и тот же период одними и теми же данными.
//
// Меню каркаса идёт самым первым: оно не читает ни базы, ни настроек, а разметка каркаса — общая
// для всех страниц, поэтому случай меню не зависит ни от чего, что готовят соседи по прогону.
if ($wanted('MenuChecks')) {
    MenuChecks::run($runner);
}

// Правила самого прогона — сразу за каркасом: случаю нужны только файлы, ни базы, ни настроек,
// а сторожит он то, на чём стоят все остальные случаи (решение 137).
if ($wanted('RunChecks')) {
    RunChecks::run($runner);
}

if ($wanted('GroupChecks')) {
    GroupChecks::run($runner, $pdo);
}

if ($wanted('MetaChecks')) {
    MetaChecks::run($runner, $pdo);
}

if ($wanted('CalendarChecks')) {
    CalendarChecks::run($runner, $pdo);
}

if ($wanted('PointsChecks')) {
    PointsChecks::run($runner, $pdo);
}

if ($wanted('DayChecks')) {
    DayChecks::run($runner, $pdo);
}

if ($wanted('PeriodChecks')) {
    PeriodChecks::run($runner, $pdo);
}

if ($wanted('StatsChecks')) {
    StatsChecks::run($runner, $pdo);
}

if ($wanted('SettingsChecks')) {
    SettingsChecks::run($runner, $pdo, $config);
}

if ($wanted('DayScreenChecks')) {
    DayScreenChecks::run($runner, $pdo, $config);
}

// Форма правки — после экрана дня: она читает те же строки, но с сырой оплатой, и проверяется
// тем же слоем, которым её открывает страница правки.
if ($wanted('DayEditChecks')) {
    DayEditChecks::run($runner, $pdo);
}

// Запись дня — после формы правки: она проверяет то самое, что форма присылает, и пишет день
// по-настоящему — в копию базы, за 1899 год, убирая за собой в любом случае. Идёт до экранов
// суммы и статистики: они считают по настоящим дням, и чужих строк им видеть не надо.
if ($wanted('DaySaveChecks')) {
    DaySaveChecks::run($runner, $pdo);
}

if ($wanted('SumScreenChecks')) {
    SumScreenChecks::run($runner, $pdo);
}

if ($wanted('StatisticsChecks')) {
    StatisticsChecks::run($runner, $pdo);
}

// Диагностика — после экранов: она показывает устройство системы и разбирает базу теми же
// запросами, какими это делает страница. Настройки ей нужны затем же, зачем экрану дня: она
// читает срок бездействия сессии и проверяет, что реквизитов базы на странице нет.
if ($wanted('HealthChecks')) {
    HealthChecks::run($runner, $pdo, $config);
}

// Вход, права и сессия — после экранов: случаи заводят выдуманных музыкантов в копии базы
// и убирают за собой, а экраны считают музыкантов и дни, и чужих строк им видеть не надо.
if ($wanted('AuthChecks')) {
    AuthChecks::run($runner, $pdo);
}

// Экран «Музыканты группы» — после входа: он открывается правом «Администрирование», а случаи
// заводят своих выдуманных людей и убирают их за собой. Идёт до счётчика запросов: тот замыкает
// набор, потому что проверяет то, на чём стоят все предыдущие проверки.
if ($wanted('UserAdminChecks')) {
    UserAdminChecks::run($runner, $pdo);
}

// Экран «Группы» — после музыкантов: он заводит свою группу для проверки записи и убирает её
// за собой в любом случае, а чужие группы не трогает вовсе. Идёт до счётчика запросов: тот
// замыкает набор, потому что проверяет то, на чём стоят все предыдущие проверки.
if ($wanted('GroupAdminChecks')) {
    GroupAdminChecks::run($runner, $pdo);
}

// Норма оплаты своей группы — после групп: экран новый, и он пишет в ту же таблицу, что список
// групп, но другую колонку и другим правом. Случаи заводят свою группу и убирают её за собой
// в любом случае, а норм настоящих групп не трогают вовсе. Идёт до счётчика запросов: тот
// замыкает набор, потому что проверяет то, на чём стоят все предыдущие проверки.
if ($wanted('GroupNormChecks')) {
    GroupNormChecks::run($runner, $pdo);
}

// Переключатель техобслуживания — последним из экранов настроек: он трогает не группу, а всю
// базу (§9), и потому идёт после всего, что на состояние базы смотрит: закрытая база закрыта
// и входу, и каждой странице. Случай возвращает переключатель в `finally`, поэтому соседям
// по прогону он достаётся таким, каким был, — но читать его до этой уборки нельзя.
if ($wanted('MaintenanceChecks')) {
    MaintenanceChecks::run($runner, $pdo);
}

// Экран «Параметры» — после техобслуживания и перед счётчиком запросов: он меняет настройки,
// от которых зависят другие страницы (шаг минут, знаки, сдвиг дня), и потому идёт последним
// из тех, кто на эти настройки смотрит. Свои строки он возвращает в `finally` (решение 70),
// поэтому соседям по прогону настройки достаются такими, какими были.
if ($wanted('ParamsChecks')) {
    ParamsChecks::run($runner, $pdo, $config);
}

// Счётчик запросов — последним: он проверяет и каркас страницы, и само соединение, то есть то,
// на чём стоят все предыдущие проверки. Соединение он открывает своё и с теми же параметрами,
// что прогон: у страницы и у команды они разные (см. --host выше), и проверка не должна
// зависеть от того, откуда её запустили.
if ($wanted('SqlLogChecks')) {
    SqlLogChecks::run($runner, $pdo, $db);
}

// Отбор с чужим названием — ошибка запуска (см. выше). Перечень известных печатается рядом
// с ошибкой: так опечатка видна сразу, а не выясняется «проверок не было, значит всё хорошо».
if ($onlyCases !== null) {
    $missing = array_values(array_diff($onlyCases, $knownCases));

    if ($missing !== []) {
        fwrite(STDERR, 'Неизвестные случаи: ' . implode(', ', $missing) . "\n");
        fwrite(STDERR, 'Известные случаи: ' . implode(', ', $knownCases) . "\n");

        exit(2);
    }
}

echo "Проверки СУЗМ\n";
echo 'PHP:  ' . PHP_VERSION . ' (' . PHP_SAPI . ")\n";
echo 'Настройки: ' . $configDirectories[0] . "\n";
echo $pdo !== null
    ? 'База: ' . $dbName . ', ' . $dbVersion . ', хост ' . $db['host'] . "\n"
    : "База: нет соединения — " . $dbError . "\n";

// Отбор виден в самом отчёте: иначе «пройдено: 12» читалось бы как весь набор (архитектура §12).
if ($onlyCases !== null) {
    echo 'Случаи: только ' . implode(', ', $onlyCases) . " — не весь набор\n";
}

if ($errorsOnly) {
    echo "Отчёт: только непройденное и пропущенное (полный — довод --full)\n";
}

echo str_repeat('-', 72) . "\n";

// Печатается всё — или, при --errors, только то, у чего ok = false: и непройденные случаи,
// и пропущенные (пропуск — это не «да», и прятать его нельзя). Название раздела печатается
// только тогда, когда под ним что-то есть: пустой заголовок — это строка, которую человек
// читает, а пользы в ней нет.
foreach ($runner->grouped() as $group) {
    $named = false;

    foreach ($group['rows'] as $row) {
        if ($errorsOnly && $row['ok']) {
            continue;
        }

        if (!$named) {
            echo "\n" . $group['group'] . "\n";
            $named = true;
        }

        if ($row['skipped']) {
            echo '[--] ' . $row['name'] . "\n";
            echo '     ' . $row['actual'] . "\n";
            continue;
        }

        echo ($row['ok'] ? '[ok] ' : '[!!] ') . $row['name'] . "\n";

        if (!$row['ok']) {
            if ($row['expected'] !== '') {
                echo '     ожидалось: ' . $row['expected'] . "\n";
            }
            echo '     получено:  ' . $row['actual'] . "\n";
        }
    }
}

$summary = $runner->summary();

// «Ошибок нет» видно словом, а не только числом: в коротком отчёте человек иначе не понимает,
// почему под чертой ничего не напечатано.
if ($errorsOnly && $summary['failed'] === 0) {
    echo "\nНепройденных нет.\n";
}

echo "\n" . str_repeat('-', 72) . "\n";
echo 'Пройдено: ' . $summary['passed']
    . ', не пройдено: ' . $summary['failed']
    . ', пропущено: ' . $summary['skipped']
    . ', всего: ' . $summary['total'] . "\n";

exit($summary['failed'] > 0 ? 1 : 0);
