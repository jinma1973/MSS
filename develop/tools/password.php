<?php
/**
 * Выдача пароля из консоли:  php tools/password.php 'Иванов' 'Иван' 'альт'
 *
 * Инструмент временный: он нужен, пока админу нечем выдать пароль со страницы, и удаляется вместе
 * с административными экранами (`sql-layer/11`, пункт 6). Он заменяет собой два v2-шных: `set_pwd.php`
 * (там был зашит один музыкант) и `setallpwds.php`, который печатал открытые пароли списком.
 * Здесь пароль печатается **один раз и одному человеку**: в базе остаётся только bcrypt. Ключ поиска
 * не печатается вообще — для пароля из шести знаков он перебирается, и его место только в запросе (§10).
 *
 * Три случая:
 *   php tools/password.php                          — кто войти не может (пустой пароль) и как выдать
 *   php tools/password.php 'Иванов' 'Иван' 'альт'   — выдать пароль этому человеку (или заменить)
 *   php tools/password.php --host=127.0.0.1 ...     — в консоли: соединение по TCP, а не по сокету
 *
 * Три слова — это первичный ключ `Музыканты` (`Фамилия`, `Имя`, `Инструмент`), и инструмент должен
 * совпадать с базой точно: угадывать, о ком речь, здесь нельзя (решение 59). Ключ поиска считается
 * до записи, и если он уже занят, выдаётся другой пароль (решение 64): два музыканта с одним паролем
 * лишили бы вход всякого смысла. Секрета нет — пароль всё равно выдаётся, только ключа у строки
 * не появится, и вход найдёт человека перебором (решения 58 и 65).
 *
 * Код возврата: 0 — сделано, 1 — база или запись не дались, 2 — аргументы не те.
 *
 * Разметки и помощников шаблонов тут нет: это консоль. Файл лежит внутри веб-корня, поэтому первым
 * делом отказывается работать в браузере — как `tests/run.php`.
 */

declare(strict_types=1);

use App\Domain\Auth\User;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\UserRepository;
use App\Support\Config\Config;
use App\Support\Security\PasswordHash;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Только для консоли: php tools/password.php\n";

    return;
}

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

require APP_ROOT . '/autoload.php';

$say = static function (string $line): void {
    echo $line, "\n";
};

$usage = static function (): string {
    return "Как пользоваться:\n"
        . "  php tools/password.php                          кто войти не может\n"
        . "  php tools/password.php 'Иванов' 'Иван' 'альт'   выдать пароль этому человеку\n"
        . "  php tools/password.php --host=127.0.0.1 ...     соединение по TCP (в консоли)\n";
};

// Строка человека — «Фамилия Имя, инструмент»: инструмент входит в первичный ключ, поэтому видно и его.
$person = static fn (User $user): string => trim($user->surname() . ' ' . $user->name()) . ', ' . $user->group();

// Готовое слово для строки запуска: в кавычках и с закрытым одиночным — инструмент может быть из двух слов.
$quoted = static fn (string $word): string => "'" . str_replace("'", "'\\''", $word) . "'";

// ─── Настройки ───────────────────────────────────────────────────────────────────
//
// Каталог config лежит вне веб-корня, и ищем его по РЕАЛЬНОМУ пути — так же, как `tests/run.php`:
// в консоль попадают через симлинк, и на каждом шаге вверх он сбивал бы отсчёт. Тот же поиск
// годится и после переезда в корень, где config окажется на уровень выше.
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
//
// Незнакомый ключ — ошибка запуска, а не молчаливый пропуск: опечатка не должна выглядеть как
// «пароль выдан» (то же правило, что у `--only=` в `tests/run.php`).
$dbHost = null;

/** @var list<string> $words */
$words = [];

/** @var list<string> $arguments */
$arguments = array_slice($argv ?? [], 1);

foreach ($arguments as $argument) {
    if (str_starts_with($argument, '--host=')) {
        $dbHost = substr($argument, strlen('--host='));

        continue;
    }

    if (str_starts_with($argument, '-')) {
        fwrite(STDERR, 'Неизвестный ключ: ' . $argument . "\n\n" . $usage());

        exit(2);
    }

    $words[] = $argument;
}

if ($words !== [] && count($words) !== 3) {
    fwrite(STDERR, "Нужны либо три слова (Фамилия Имя Инструмент), либо ни одного.\n\n" . $usage());

    exit(2);
}

// ─── База ────────────────────────────────────────────────────────────────────────
//
// Сокет из config/local.php в консоли не работает — это не настройка приложения, а разница
// сред запуска, поэтому хост переопределяется ключом (как в `tests/run.php`).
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

$secret = (string) $config->get('auth.lookup_secret', '');
$repository = new UserRepository($pdo, $secret, (int) $config->get('auth.password_cost', 10));

if ($secret === '') {
    $say('Секрет не задан (config/local.php, auth.lookup_secret): ключ поиска у строки не появится,');
    $say('и вход будет находить этого человека перебором (решения 58 и 65).');
    $say('');
}

// ─── Кто без пароля ──────────────────────────────────────────────────────────────
//
// Первое, что нужно админу: те, кому войти нечем. Паролей здесь нет и быть не может — только имена
// и готовая строка запуска для каждого: пароль выдаётся по одному человеку за раз.
$waiting = $repository->withoutPassword();

if ($words === []) {
    if ($waiting === []) {
        $say('Без пароля никого нет: войти могут все.');

        exit(0);
    }

    $say('Без пароля — войти не могут (' . count($waiting) . '):');
    $say('');

    foreach ($waiting as $user) {
        $say('  ' . $person($user));
        $say('    php tools/password.php ' . $quoted($user->surname()) . ' '
            . $quoted($user->name()) . ' ' . $quoted($user->group()));
    }

    $say('');
    $say('Пароль печатается один раз и одному человеку: запишите его и отдайте.');

    exit(0);
}

// ─── Выдача ──────────────────────────────────────────────────────────────────────
$surname = $words[0] ?? '';
$name = $words[1] ?? '';
$instrument = $words[2] ?? '';

$user = $repository->byName($surname, $name, $instrument);

if ($user === null) {
    fwrite(STDERR, 'Такого музыканта нет: ' . $surname . ' ' . $name . ', ' . $instrument . "\n");
    fwrite(STDERR, "Фамилия, имя и инструмент — это первичный ключ `Музыканты`: инструмент должен\n");
    fwrite(STDERR, "совпадать с базой точно. Кто без пароля — видно без аргументов: php tools/password.php\n");

    exit(2);
}

// Ключ занят другим музыкантом — берём другой пароль (решение 64). «Повезло/не повезло» здесь
// быть не должно: пароль придумывает инструмент, а не человек, и переспросить некого.
$password = null;

try {
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $candidate = PasswordHash::issue();

        if ($repository->refresh($user, $candidate)) {
            $password = $candidate;
            break;
        }
    }
} catch (Throwable $e) {
    // Пароль не напечатан: запись не прошла, и показывать нечего.
    fwrite(STDERR, 'Запись не прошла: ' . $e->getMessage() . "\n");

    exit(1);
}

if ($password === null) {
    fwrite(STDERR, "Пароль не записался: ключ поиска занят (решение 64). Попробуйте ещё раз.\n");

    exit(1);
}

$say($person($user) . ':  ' . $password);
$say('');
$say('Пароль виден один раз: в базе лежит только bcrypt. Запишите его и отдайте человеку.');
