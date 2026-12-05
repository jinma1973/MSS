<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\SqlLog;
use App\Support\View\Format;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Проверки диагностического подвала: §16, «Показ запросов внизу страницы».
 *
 * Подвал отвечает на вопрос «почему страница долго открывается», и проверять в нём нужно три
 * вещи: что счётчик считает верно, что он показывает ровно то, что разрешено двумя ключами, и что
 * выключенный счётчик не стоит ничего. Отсюда четыре раздела.
 *
 *   - «выключатели» — что именно включает каждый из двух ключей и что они независимы;
 *   - «счёт» — что записи идут в порядке выполнения и что сумма — это сумма записей, а не
 *     отдельно посчитанное число (второго итога быть не должно);
 *   - «разметка» — что подвал собран настоящим каркасом: итоговой строки нет при выключенном
 *     итоге, списка нет при выключенном списке, текст запроса экранирован (в тексте запроса
 *     бывают угловые скобки, и попадать в разметку они не должны);
 *   - «соединение» — что через настоящее соединение счётчик видит и простой запрос, и
 *     подготовленный, и что без счётчика (или с выключенным) соединение остаётся обычным PDO.
 *
 * Правила записаны здесь заново — своими словами и своим счётом: проверка, которая зовёт
 * Format::milliseconds и сравнивает ответ с ним же, осталась бы зелёной при любой ошибке
 * в самой функции. По той же причине подвал собирается разметкой, а не сборкой строки в проверке:
 * потерянный <?= ... ?> видно только в настоящем шаблоне.
 *
 * Случаи на соединении открывают своё соединение — с теми же параметрами, что прогон в целом
 * (они приходят аргументом): у страницы и у консоли база одна и та же, но хост разный, и проверка
 * не должна зависеть от того, откуда её запустили. Без соединения с базой эти случаи честно
 * пропускаются: остальное от базы не зависит.
 */
final class SqlLogChecks
{
    /**
     * @param array<string, mixed> $db параметры соединения того самого прогона, что вызвал проверки
     */
    public static function run(CheckRunner $runner, ?PDO $pdo, array $db = []): void
    {
        self::switches($runner);
        self::counting($runner);
        self::markup($runner);
        self::connection($runner, $pdo, $db);
    }

    // ─── Выключатели ─────────────────────────────────────────────────────────────

    private static function switches(CheckRunner $runner): void
    {
        $runner->group('Подвал: выключатели');

        $off = new SqlLog();
        $runner->assertSame(false, $off->on(), 'оба ключа выключены: счётчик выключен');
        $runner->assertSame(false, $off->showTotal(), 'оба ключа выключены: итог не показывается');
        $runner->assertSame(false, $off->showQueries(), 'оба ключа выключены: запросы не показываются');

        $totalOnly = new SqlLog(true, false);
        $runner->assertSame(true, $totalOnly->on(), 'включён только итог: счётчик работает');
        $runner->assertSame(true, $totalOnly->showTotal(), 'включён только итог: итог показывается');
        $runner->assertSame(false, $totalOnly->showQueries(), 'включён только итог: запросы не показываются');

        $queriesOnly = new SqlLog(false, true);
        $runner->assertSame(true, $queriesOnly->on(), 'включён только список: счётчик работает');
        $runner->assertSame(false, $queriesOnly->showTotal(), 'включён только список: итога нет');
        $runner->assertSame(true, $queriesOnly->showQueries(), 'включён только список: запросы показываются');
    }

    // ─── Счёт ────────────────────────────────────────────────────────────────────

    private static function counting(CheckRunner $runner): void
    {
        $runner->group('Подвал: счёт');

        $log = new SqlLog(true, true);
        $runner->assertSame(0, $log->count(), 'пустой счётчик: запросов ноль');
        $runner->assertSame(0.0, $log->totalMs(), 'пустой счётчик: время ноль');

        $log->add('SELECT 1', 0.5);
        $log->add('SELECT 2', 1.25);

        $entries = $log->entries();
        $runner->assertSame(2, $log->count(), 'две записи: запросов два');
        $runner->assertSame('SELECT 1', $entries[0]['sql'], 'записи идут в порядке выполнения');
        $runner->assertSame('SELECT 2', $entries[1]['sql'], 'вторая запись — второй запрос');
        $runner->assertSame(0.5, $entries[0]['ms'], 'время запроса сохраняется как есть');
        $runner->assertEqualsWithDelta(1.75, $log->totalMs(), 0.000001, 'итог — сумма времён записей');

        // Миллисекунды на экране: три знака и запятая — как у баллов и часов.
        $runner->assertSame('0,500', Format::milliseconds(0.5), 'миллисекунды: три знака после запятой');
        $runner->assertSame('0,000', Format::milliseconds(0.0), 'миллисекунды: ноль печатается числом');
        $runner->assertSame('12,346', Format::milliseconds(12.3456), 'миллисекунды: тысячные округляются');
        $runner->assertSame('1234,500', Format::milliseconds(1234.5), 'миллисекунды: разделитель разрядов не печатается');
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): string => Format::milliseconds(-0.001),
            'миллисекунды: отрицательное время — исключение'
        );
    }

    // ─── Разметка ────────────────────────────────────────────────────────────────

    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Подвал: разметка');

        $off = self::footer(new SqlLog());
        $runner->assertTrue(
            !str_contains($off, 'sql_log'),
            'выключенный счётчик: подвала в разметке нет'
        );
        $runner->assertTrue(
            !str_contains($off, 'Запросов к базе'),
            'выключенный счётчик: итоговой строки нет'
        );

        $totalOnly = new SqlLog(true, false);
        $totalOnly->add('SELECT 1', 0.5);
        $totalOnly->add('SELECT 2', 1.25);
        $totalOnlyMarkup = self::footer($totalOnly);
        $runner->assertTrue(
            str_contains($totalOnlyMarkup, '<p class="sql_log_total">Запросов к базе: 2, время: 1,750 мс</p>'),
            'включён итог: строка «Запросов к базе: 2, время: 1,750 мс»'
        );
        $runner->assertTrue(
            !str_contains($totalOnlyMarkup, '<ol class="sql_log_list">'),
            'включён только итог: списка запросов нет'
        );
        $runner->assertTrue(
            !str_contains($totalOnlyMarkup, 'SELECT 1'),
            'включён только итог: текстов запросов нет'
        );

        $queriesOnly = new SqlLog(false, true);
        $queriesOnly->add("SELECT 1\n   FROM `Дни`", 0.5);
        $queriesOnly->add('SELECT имя FROM `Музыканты` WHERE баллы < 2', 12.3456);
        $queriesOnlyMarkup = self::footer($queriesOnly);
        $runner->assertTrue(
            !str_contains($queriesOnlyMarkup, 'sql_log_total'),
            'включён только список: итоговой строки нет'
        );
        $runner->assertTrue(
            str_contains($queriesOnlyMarkup, '<pre>SELECT 1 FROM `Дни`</pre>'),
            'включён список: текст запроса показан как он есть'
        );
        $runner->assertTrue(
            str_contains($queriesOnlyMarkup, '<span class="sql_log_ms">0,500 мс</span>'),
            'включён список: время запроса показано рядом с ним'
        );
        $runner->assertTrue(
            str_contains($queriesOnlyMarkup, '<span class="sql_log_ms">12,346 мс</span>'),
            'включён список: у второго запроса своё время'
        );
        $runner->assertTrue(
            str_contains($queriesOnlyMarkup, 'баллы &lt; 2'),
            'включён список: угловые скобки из текста запроса экранированы'
        );
    }

    // ─── Соединение ──────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $db
     */
    private static function connection(CheckRunner $runner, ?PDO $pdo, array $db): void
    {
        $runner->group('Подвал: соединение');

        if ($pdo === null || $db === []) {
            $runner->skip('соединение со счётчиком считает запросы', 'нет соединения с базой');
            $runner->skip('выключенный счётчик соединение не подменяет', 'нет соединения с базой');

            return;
        }

        $log = new SqlLog(true, true);

        try {
            $timed = Connection::create($db, $log);
        } catch (Throwable $e) {
            $runner->fail('соединение со счётчиком считает запросы', 'сбой соединения: ' . $e->getMessage());
            $runner->fail('выключенный счётчик соединение не подменяет', 'сбой соединения: ' . $e->getMessage());

            return;
        }

        // Настройка sql_mode выполняется при открытии соединения и в счётчике уже есть:
        // она и правда идёт в базу, и скрывать её значило бы показывать не всё время страницы.
        $afterConnect = $log->count();
        $runner->assertTrue($afterConnect >= 1, 'открытие соединения: настройка sql_mode отмечена');

        try {
            $statement = $timed->query('SELECT 1');

            if ($statement instanceof PDOStatement) {
                $statement->fetchColumn();
            }

            $runner->assertSame($afterConnect + 1, $log->count(), 'простой запрос отмечен в счётчике');

            $prepared = $timed->prepare('SELECT ? AS n');
            $prepared->execute([7]);

            $runner->assertSame($afterConnect + 2, $log->count(), 'подготовленный запрос отмечен в счётчике');
            $runner->assertTrue($log->totalMs() > 0, 'время запросов больше нуля');

            $entries = $log->entries();
            $runner->assertSame(
                'SELECT ? AS n',
                $entries[$log->count() - 1]['sql'],
                'записан текст запроса, как он ушёл в базу — со знаком «?»'
            );
        } catch (Throwable $e) {
            $runner->fail('соединение со счётчиком считает запросы', 'сбой запроса: ' . $e->getMessage());
        }

        // Выключенный счётчик — это отсутствие счётчика: ни подкласса соединения, ни секундомера.
        try {
            $plain = Connection::create($db);
            $runner->assertSame(PDO::class, $plain::class, 'без счётчика соединение обычное');

            $wrapped = Connection::create($db, new SqlLog());
            $runner->assertSame(
                PDO::class,
                $wrapped::class,
                'счётчик с выключенными ключами: соединение тоже обычное'
            );
        } catch (Throwable $e) {
            $runner->fail('выключенный счётчик соединение не подменяет', 'сбой соединения: ' . $e->getMessage());
        }
    }

    // ─── Служебное ───────────────────────────────────────────────────────────────

    /** Каркас страницы с подвалом: разметка собирается настоящим шаблоном с настоящими данными. */
    private static function footer(SqlLog $log): string
    {
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', [
            'appName' => 'Система учёта занятости музыкантов',
            'sessionIdle' => 1800,
            'sqlLog' => $log,
        ]);

        return self::flatten($view->renderPartial('layout.php', ['content' => '<p>Экран</p>']));
    }

    /** Переводы строк и отступы в готовой разметке — не часть проверяемого текста. */
    private static function flatten(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $html));
    }
}
