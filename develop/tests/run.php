<?php
/**
 * Прогон проверок из консоли:  php tests/run.php
 *
 * Нужен там, где SSH есть, а Composer и PHPUnit запустить нечем: тот же набор случаев
 * и тот же класс проверок (tests/Checks/PointsChecks.php), что и на странице /_tests,
 * только отчёт — текстом в консоль.
 *
 * Сторонних библиотек не требует: autoload.php и каталог config выше веб-корня.
 * Код возврата: 0 — непройденных нет, 1 — есть, 2 — не найдены настройки.
 *
 * Разметки здесь нет намеренно: страница /_tests и эта команда показывают одно и то же,
 * и расхождение между ними означало бы, что проверки зависят от способа запуска.
 */

declare(strict_types=1);

use App\Infrastructure\Database\Connection;
use App\Support\Config\Config;
use App\Tests\Checks\CalendarChecks;
use App\Tests\Checks\DayChecks;
use App\Tests\Checks\DayScreenChecks;
use App\Tests\Checks\GroupChecks;
use App\Tests\Checks\HealthChecks;
use App\Tests\Checks\MetaChecks;
use App\Tests\Checks\PeriodChecks;
use App\Tests\Checks\PointsChecks;
use App\Tests\Checks\SettingsChecks;
use App\Tests\Checks\SqlLogChecks;
use App\Tests\Checks\StatsChecks;
use App\Tests\Checks\StatisticsChecks;
use App\Tests\Checks\SumScreenChecks;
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

foreach (array_slice($argv ?? [], 1) as $argument) {
    if (str_starts_with($argument, '--host=')) {
        $dbHostOverride = substr($argument, strlen('--host='));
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

// Порядок — от простого к сложному: группы и границы учёта (без них не выбрать данные для
// остальных проверок), формула, календарь и состояния дня, день, сумма за период, статистика,
// настройки. Календарь идёт после границ учёта: он сверяет свои состояния с экраном дня,
// а для этого нужны группы, у которых эти границы посчитаны. Экраны идут последними:
// экран дня читает настройки (порог «нет данных», первый день недели), а экран суммы —
// после него, потому что оба показывают один и тот же период одними и теми же данными.
GroupChecks::run($runner, $pdo);
MetaChecks::run($runner, $pdo);
CalendarChecks::run($runner, $pdo);
PointsChecks::run($runner, $pdo);
DayChecks::run($runner, $pdo);
PeriodChecks::run($runner, $pdo);
StatsChecks::run($runner, $pdo);
SettingsChecks::run($runner, $pdo, $config);
DayScreenChecks::run($runner, $pdo, $config);
SumScreenChecks::run($runner, $pdo);
StatisticsChecks::run($runner, $pdo);

// Главная — после экранов: она печатает ссылки на сумму и статистику, и проверяются эти ссылки
// тем же слоем, которым их открывает страница.
HealthChecks::run($runner, $pdo);

// Счётчик запросов — последним: он проверяет и каркас страницы, и само соединение, то есть то,
// на чём стоят все предыдущие проверки. Соединение он открывает своё и с теми же параметрами,
// что прогон: у страницы и у команды они разные (см. --host выше), и проверка не должна
// зависеть от того, откуда её запустили.
SqlLogChecks::run($runner, $pdo, $db);

echo "Проверки СУЗМ\n";
echo 'PHP:  ' . PHP_VERSION . ' (' . PHP_SAPI . ")\n";
echo 'Настройки: ' . $configDirectories[0] . "\n";
echo $pdo !== null
    ? 'База: ' . $dbName . ', ' . $dbVersion . ', хост ' . $db['host'] . "\n"
    : "База: нет соединения — " . $dbError . "\n";
echo str_repeat('-', 72) . "\n";

foreach ($runner->grouped() as $group) {
    echo "\n" . $group['group'] . "\n";

    foreach ($group['rows'] as $row) {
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

echo "\n" . str_repeat('-', 72) . "\n";
echo 'Пройдено: ' . $summary['passed']
    . ', не пройдено: ' . $summary['failed']
    . ', пропущено: ' . $summary['skipped']
    . ', всего: ' . $summary['total'] . "\n";

exit($summary['failed'] > 0 ? 1 : 0);
