<?php
/**
 * Структура таблиц в консоль:  php tools/schema.php Музыканты Authentication
 *
 * Зачем: phpMyAdmin обрезает длинные значения в ячейке, а `SHOW CREATE TABLE` — одна длинная строка,
 * и в обрезке теряется как раз то, ради чего её смотрят: имя и состав индекса, ширина колонки, её
 * `NULL` или `NOT NULL`. В терминале обрезки нет — строка ляжет с переносом, но целиком, и копируется
 * тоже целиком (перенос визуальный).
 *
 * Ключ `--out` пишет то же самое **в файл**, а в терминал отдаёт две строки: куда записано и сколько
 * вышло. Он для двух случаев: phpMyAdmin не открывается, а схему надо сохранить целиком и передать;
 * и длинный вывод в терминале на телефоне — копировать его неудобно, а файл лежит целиком и
 * открывается любой программой. Без имён таблиц `--out` пишет все таблицы: файл за тем и берут,
 * чтобы схема в нём была вся. В файл идёт тот же текст, что ушёл бы в терминал, плюс шапка: база,
 * момент, число таблиц. Реквизитов базы в нём нет — только структура, а файл с тем же именем
 * перезаписывается.
 *
 * Что печатает на каждую таблицу:
 *   — сколько в ней строк (у InnoDB это оценка, а не пересчёт);
 *   — определение (`SHOW CREATE TABLE`) ровно так, как его отдаёт MariaDB, без переупаковки;
 *   — колонки по одной: тип, `NULL` или `NOT NULL`, значение по умолчанию (в том виде, как его отдаёт
 *     MariaDB: `NULL` — это умолчание «пусто», `'ОК'` — умолчание со значением), кодировка, `EXTRA`;
 *   — индексы: имя, уникальный или нет, колонки в порядке следования (длина префикса — в скобках).
 *
 * Случаи запуска (PHP консоли хостинга — `/opt/plesk/php/8.2/bin/php`: слова `php` в оболочке нет,
 * и обёртка `tools/schema.sh` берёт этот путь сама):
 *   php tools/schema.php                        — список таблиц базы
 *   php tools/schema.php Музыканты              — определение одной таблицы
 *   php tools/schema.php Музыканты Дни          — нескольких подряд
 *   php tools/schema.php --all                  — определения всех таблиц
 *   php tools/schema.php --out                  — все таблицы в файл (имя подставляется само)
 *   php tools/schema.php --out=/tmp/schema.txt  — то же в названный файл
 *   php tools/schema.php --host=127.0.0.1 ...   — в консоли: соединение по TCP, а не по сокету
 *
 * Базы не меняет: только `SHOW` и `information_schema`, то есть чтение. Пишет ровно одно — файл,
 * названный ключом `--out`. Реквизиты базы берутся из тех же настроек, что у приложения, — пароль
 * в командной строке набирать не нужно и в истории он не останется.
 *
 * Код возврата: 0 — напечатано или записано, 1 — база не далась либо файл не записался,
 * 2 — аргументы не те.
 *
 * Файл лежит внутри веб-корня, поэтому первым делом отказывается работать в браузере — как
 * `tests/run.php` и `tools/password.php`.
 */

declare(strict_types=1);

use App\Infrastructure\Database\Connection;
use App\Support\Config\Config;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Только для консоли: php tools/schema.php\n";

    return;
}

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require APP_ROOT . '/autoload.php';

// Куда идёт вывод: в терминал или в файл (ключ `--out`). Решение принимается до первой строки:
// строка не должна попасть в терминал, если её ждут в файле. Поэтому строки собираются всегда,
// а печатаются — только когда файла нет. Ключ разбирается ниже, отсюда и ссылка, а не значение.
/** @var list<string> $lines */
$lines = [];

/** @var string|null $outPath null — печатать в терминал; строка — путь файла (пустая — подставить имя) */
$outPath = null;

/** Строка вывода; пустое слово печатает пустую строку — для отступов между блоками. */
$say = static function (string $line = '') use (&$lines, &$outPath): void {
    $lines[] = $line;

    if ($outPath === null) {
        echo $line, "\n";
    }
};

/** Добить слово пробелами до ширины: `mb_str_pad` появился только в PHP 8.3, а в консоли 8.2.
 *  Пробел остаётся всегда: длинный тип иначе слипается со следующим словом. */
$pad = static function (string $text, int $width): string {
    return $text . str_repeat(' ', max(1, $width - mb_strlen($text)));
};

$usage = static function (): string {
    return "Как пользоваться:\n"
        . "  php tools/schema.php                       список таблиц базы\n"
        . "  php tools/schema.php Музыканты             определение одной таблицы\n"
        . "  php tools/schema.php Музыканты Дни         нескольких подряд\n"
        . "  php tools/schema.php --all                 определения всех таблиц\n"
        . "  php tools/schema.php --out                 все таблицы в файл (имя подставится само)\n"
        . "  php tools/schema.php --out=/tmp/s.txt      то же в названный файл\n"
        . "  php tools/schema.php --host=127.0.0.1 …    соединение по TCP (в консоли)\n";
};

// ─── Настройки ───────────────────────────────────────────────────────────────────
//
// Каталог config лежит вне веб-корня, и ищем его по РЕАЛЬНОМУ пути — так же, как `tests/run.php`
// и `tools/password.php`: в консоль попадают через симлинк, и на каждом шаге вверх он сбивал бы
// отсчёт. После переезда в корень тот же поиск находит config на уровень выше.
$configDirectories = [];
$base = realpath(__DIR__) ?: __DIR__;

for ($level = 1; $level <= 5; $level++) {
    $directory = dirname($base, $level) . '/config';

    if (is_file($directory . '/config.php')) {
        $configDirectories[] = $directory;
    }
}

if ($configDirectories === []) {
    fwrite(STDERR, 'Каталог config не найден выше: ' . $base . "\n");

    exit(2);
}

try {
    $config = Config::load($configDirectories);
} catch (Throwable $e) {
    fwrite(STDERR, 'Настройки не прочитались: ' . $e->getMessage() . "\n");

    exit(2);
}

date_default_timezone_set((string) $config->get('app.timezone', 'Europe/Moscow'));

// ─── Аргументы ───────────────────────────────────────────────────────────────────
$dbHost = null;
$allGiven = false;

/** @var list<string> $tables */
$tables = [];

/** @var list<string> $arguments */
$arguments = array_slice($argv ?? [], 1);

foreach ($arguments as $argument) {
    if (str_starts_with($argument, '--host=')) {
        $dbHost = substr($argument, strlen('--host='));

        continue;
    }

    // `--out` без значения пишет в файл с подставленным именем, `--out=путь` — в названный.
    // Пустая строка здесь и значит «имя подставить самим»: имя собирается из имени базы и даты,
    // а имя базы станет известно только после соединения.
    if ($argument === '--out') {
        $outPath = '';

        continue;
    }

    if (str_starts_with($argument, '--out=')) {
        $outPath = substr($argument, strlen('--out='));

        continue;
    }

    if ($argument === '--all') {
        $allGiven = true;

        continue;
    }

    if (str_starts_with($argument, '-')) {
        fwrite(STDERR, 'Неизвестный ключ: ' . $argument . "\n\n" . $usage());

        exit(2);
    }

    // Имя таблицы подставляется в запрос прямо: `SHOW` подстановки не принимает (как и в §11,
    // пункт 33). Значит, проверка имени — здесь: буквы, цифры и подчёркивание, и не с цифры.
    if (preg_match('/^[A-Za-zА-Яа-яЁё_][A-Za-zА-Яа-яЁё0-9_]*$/u', $argument) !== 1) {
        fwrite(STDERR, 'Так имя таблицы не выглядит: ' . $argument . "\n\n" . $usage());

        exit(2);
    }

    $tables[] = $argument;
}

if ($allGiven && $tables !== []) {
    fwrite(STDERR, "Либо --all, либо имена таблиц, а не вместе.\n\n" . $usage());

    exit(2);
}

// `--out` без имён таблиц пишет все: файл берут, чтобы сохранить схему целиком, а не строку
// из списка. Названы имена — пишутся они, и `--all` для этого не нужен.
$all = $allGiven || ($outPath !== null && $tables === []);

// ─── База ────────────────────────────────────────────────────────────────────────
//
// Сокет из config/local.php в консоли не работает: это разница сред запуска, а не настройка
// приложения, поэтому хост переопределяется ключом (как в `tests/run.php`).
$db = (array) $config->get('db', []);

if ($dbHost !== null) {
    $db['host'] = $dbHost;
}

try {
    $pdo = Connection::create($db);
} catch (Throwable $e) {
    fwrite(STDERR, 'База не отвечает: ' . $e->getMessage() . "\n");

    if ($dbHost === null) {
        fwrite(STDERR, "В консоли помогает --host=127.0.0.1 (соединение по TCP).\n");
    }

    exit(1);
}

/** @var Closure(PDO, string): list<array<string, mixed>> $rows */
$rows = static function (PDO $pdo, string $sql): array {
    $statement = $pdo->query($sql);

    if ($statement === false) {
        return [];
    }

    /** @var list<array<string, mixed>> $fetched */
    $fetched = $statement->fetchAll(PDO::FETCH_ASSOC);

    return $fetched;
};

/** @var Closure(PDO, string): string $quoted */
$quoted = static function (PDO $pdo, string $value): string {
    $escaped = $pdo->quote($value);

    return $escaped === false ? "''" : $escaped;
};

$databaseStatement = $pdo->query('SELECT DATABASE()');
$database = $databaseStatement === false ? '' : (string) $databaseStatement->fetchColumn();

if ($database === '') {
    fwrite(STDERR, "Имя базы не задано в настройках — непонятно, чью структуру показывать.\n");

    exit(1);
}

$say('База: ' . $database);

// Имя файла по умолчанию: рядом с инструментом, из имени базы и даты. Имя выходит ASCII — годится
// и для адреса страницы, и для любой файловой системы. Свой путь называется ключом `--out=…`.
if ($outPath === '') {
    $safeName = (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', $database);

    $outPath = dirname(__DIR__) . '/schema-' . $safeName . '-' . date('Y-m-d') . '.txt';
}

// Список таблиц берётся из `information_schema`, а не из `SHOW TABLES`: у `SHOW` колонка названа
// по имени базы, и доставать её пришлось бы по номеру, а не по имени.
$listingSql = 'SELECT TABLE_NAME, TABLE_ROWS, ENGINE FROM information_schema.TABLES'
    . ' WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME';

if ($tables === [] && !$all) {
    $listing = $rows($pdo, $listingSql);

    if ($listing === []) {
        $say('Таблиц в базе нет.');

        exit(0);
    }

    $say('Таблиц: ' . count($listing));
    $say('');

    foreach ($listing as $row) {
        $name = (string) ($row['TABLE_NAME'] ?? '');
        $count = $row['TABLE_ROWS'] ?? null;
        $engine = (string) ($row['ENGINE'] ?? '');

        $say('  ' . $pad($name, 24)
            . ($count === null ? 'строк: неизвестно' : 'строк примерно: ' . (string) $count)
            . ($engine === '' ? '' : ', ' . $engine));
    }

    $say('');
    $say('Определение любой из них:  php tools/schema.php <имя таблицы>');

    exit(0);
}

$targets = $tables;

if ($all) {
    $targets = [];

    foreach ($rows($pdo, 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME') as $row) {
        $targets[] = (string) ($row['TABLE_NAME'] ?? '');
    }

    if ($targets === []) {
        // В файл писать нечего, а собранные для файла строки в терминал не идут — поэтому это
        // слово печатается прямо, а не через `$say`.
        echo ($outPath === null ? "Таблиц в базе нет.\n" : "Таблиц в базе нет — файл не создан.\n");

        exit(0);
    }
}

// ─── Определения ─────────────────────────────────────────────────────────────────
$writtenTables = 0;
$writtenRows = 0;

foreach ($targets as $table) {
    $say('');
    $say('══════ ' . $table . ' ══════');

    try {
        $definition = $rows($pdo, 'SHOW CREATE TABLE `' . $table . '`');
    } catch (Throwable $e) {
        $say('  Определение не прочиталось: ' . $e->getMessage());

        continue;
    }

    // Значение берётся по номеру, а не по имени колонки: `SHOW CREATE TABLE` называет её
    // «Create Table», и зависеть от написания имени здесь незачем.
    $first = $definition[0] ?? [];
    $values = array_values($first);
    $ddl = (string) ($values[1] ?? '');

    if ($ddl === '') {
        $say('  Такой таблицы нет (или её не видно этой учётной записи).');

        continue;
    }

    try {
        $counted = $rows($pdo, 'SELECT COUNT(*) AS Строк FROM `' . $table . '`');
        $count = $counted[0]['Строк'] ?? null;
    } catch (Throwable $e) {
        $count = null;
    }

    // Итог для шапки файла: она пишется один раз в конце, и по ней должно быть видно, всё ли попало.
    // Число строк здесь точное — это `COUNT(*)`, а не оценка из списка таблиц.
    $writtenTables++;
    $writtenRows += is_numeric($count) ? (int) $count : 0;

    $say('');
    $say('Строк: ' . ($count === null ? 'не сосчиталось' : (string) $count));

    $say('');
    $say('Определение:');
    $say($ddl);

    $say('');
    $say('Колонки:');

    $columnsSql = 'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA'
        . ' FROM information_schema.COLUMNS'
        . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $quoted($pdo, $table)
        . ' ORDER BY ORDINAL_POSITION';

    foreach ($rows($pdo, $columnsSql) as $column) {
        $name = (string) ($column['COLUMN_NAME'] ?? '');
        $type = (string) ($column['COLUMN_TYPE'] ?? '');
        $null = ($column['IS_NULLABLE'] ?? '') === 'YES' ? 'NULL' : 'NOT NULL';
        $default = $column['COLUMN_DEFAULT'] ?? null;
        $collation = (string) ($column['COLLATION_NAME'] ?? '');
        $extra = (string) ($column['EXTRA'] ?? '');

        $say('  ' . $pad($name, 18) . $pad($type, 16) . $pad($null, 9)
            . 'по умолчанию: ' . ($default === null ? '—' : (string) $default)
            . ($collation === '' ? '' : ', ' . $collation)
            . ($extra === '' ? '' : ', ' . $extra));
    }

    $say('');
    $say('Индексы:');

    $indexesSql = 'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART'
        . ' FROM information_schema.STATISTICS'
        . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $quoted($pdo, $table)
        . ' ORDER BY INDEX_NAME, SEQ_IN_INDEX';

    /** @var array<string, array{unique: bool, columns: list<string>}> $indexes */
    $indexes = [];

    foreach ($rows($pdo, $indexesSql) as $index) {
        $indexName = (string) ($index['INDEX_NAME'] ?? '');
        $columnName = (string) ($index['COLUMN_NAME'] ?? '');
        $part = $index['SUB_PART'] ?? null;

        if ($part !== null) {
            $columnName .= '(' . (string) $part . ')';
        }

        $indexes[$indexName] ??= [
            'unique' => (string) ($index['NON_UNIQUE'] ?? '1') === '0',
            'columns' => [],
        ];
        $indexes[$indexName]['columns'][] = $columnName;
    }

    if ($indexes === []) {
        $say('  ни одного: ни первичного ключа, ни ключа поиска');
    }

    foreach ($indexes as $indexName => $index) {
        $say('  ' . $pad($indexName, 26) . $pad($index['unique'] ? 'уникальный' : 'не уникальный', 15)
            . implode(' + ', $index['columns']));
    }
}

if ($outPath === null) {
    $say('');
    $say('Переносы в терминале — визуальные: определение копируется целой строкой, обрезки в ней нет.');

    exit(0);
}

// ─── Файл ────────────────────────────────────────────────────────────────────────
//
// Пишется тот же текст, что ушёл бы в терминал, плюс шапка: файл переживёт запуск, и по нему должно
// быть видно, откуда он и когда снят. Две итоговые строки печатаются прямо, а не через `$say`:
// собранные строки уходят в файл, и в терминал им уже не надо.
$text = 'Структура базы ' . $database . ' (' . date('Y-m-d H:i:s') . '), таблиц: ' . $writtenTables
    . ', строк в них: ' . $writtenRows . ". Чтение: без данных, без изменений.\n\n"
    . implode("\n", $lines) . "\n";

$directory = dirname($outPath);

if (!is_dir($directory) || !is_writable($directory)) {
    fwrite(STDERR, 'Файл не записался: каталога нет или он закрыт на запись — ' . $directory . "\n");
    fwrite(STDERR, "Свой путь задаётся ключом --out=…\n");

    exit(1);
}

$written = file_put_contents($outPath, $text);

if ($written === false) {
    fwrite(STDERR, 'Файл не записался: ' . $outPath . "\n");

    exit(1);
}

echo 'Записано: ', $outPath, "\n";
echo 'Таблиц: ', $writtenTables, ', строк в них: ', $writtenRows, ', знаков: ', $written, "\n";
