<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Points\PointsFormula;
use App\Infrastructure\Database\DayRepository;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Проверки чтения дня: шаг 2 плана (sql-layer/11), записка §2 и §4.
 *
 * Смысл здесь другой, чем у PointsChecks. Там формула сверялась сама с собой на выдуманных
 * строках — и это правильно, потому что формула от данных не зависит. День же от данных
 * зависит целиком: репозиторий склеивает три таблицы, считает среднее по дню и различает
 * просмотр и правку. Ошибка в этой склейке на выдуманных строках не видна, а на живых днях
 * копии — видна сразу. Поэтому проверяем DayRepository только на настоящих днях `vh42745_1`.
 *
 * Что именно сверяется — на каждом дне, построчно:
 *
 *   - состав строк и их порядок (Фамилия, Имя) — как в запросе;
 *   - Учёт (из Музыканты), Статус, Время — те, что в базе;
 *   - НеоплаченноеВремя — минуты на экране, округлением до целого: `CAST(... AS SIGNED)`
 *     в v2 округляет, а не отбрасывает — на этом и разошёлся день 2026-10-22 (126 против 127);
 *   - Баллы — до трёх знаков, посчитанные по среднему этого дня;
 *   - Оплата на просмотре — из нормы, и Оплата на правке — сырая из базы. Это тот самый
 *     контракт §7, который на экранах намеренно разный и который легко «починить» обратно.
 *
 * Ожидания считаются тем же PointsFormula, что уже доказан равным старой системе на всей базе
 * (architecture.md §6). То есть расхождение здесь — это расхождение не с формулой, а в её
 * подключении к настоящим таблицам: опечатка в имени колонки, забытый JOIN, потерянный NULL.
 *
 * Без базы проверки помечаются пропущенными, как и согласие PHP и SQL: страница /_tests должна
 * открываться и там, где копии нет.
 */
final class DayChecks
{
    /**
     * Сколько последних дней сверять сплошняком. Ограничение — ради страницы /_tests: каждый
     * день это три запроса, и без предела страница открывалась бы заметно дольше, чем полезно.
     * Год работы покрывает все виды строк; глубокая сверка со старой системой шла отдельно и
     * прошла по всей базе (architecture/09-shema-bd.md, подраздел про копию).
     */
    private const SWEEP_DAYS = 300;

    /** Сколько примеров расхождений показывать — остальное только портит отчёт. */
    private const SHOWN_PROBLEMS = 5;

    /**
     * Знаки после запятой у баллов на экране — умолчание настройки display.precision (§16).
     *
     * Число записано здесь значением, а не прочитано из настроек: проверка повторяет правило
     * показа своим счётом, а формуле оно уходит тем самым числом, которое настройка даёт экрану.
     */
    private const DISPLAY_PRECISION = 3;

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        $runner->group('День из базы: разбор случаев');

        if ($pdo === null) {
            $runner->skip(
                'День из базы',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        $repository = new DayRepository($pdo);

        try {
            self::cases($runner, $pdo, $repository);
        } catch (Throwable $e) {
            $runner->fail('День из базы', 'запрос не выполнен: ' . $e->getMessage());
        }

        $runner->group('День из базы: сплошная сверка');

        try {
            self::sweep($runner, $pdo, $repository);
        } catch (Throwable $e) {
            $runner->fail('Сплошная сверка', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    // ─── Разбор случаев ──────────────────────────────────────────────────────────

    /**
     * Несколько настоящих дней, выбранных так, чтобы задеть разные ветки формулы и склейки:
     * поздний и ранний день, день с нормой и день без неё, день с оплатой — и с нормой, и без неё,
     * день со статусом не «ОК», день со строкой вне учёта. Каждый случай — одна проверка по всему
     * дню.
     *
     * День с оплатой и нормой — единственное место, где в формуле дня работает деление
     * «Оплата / НормаОплаты»; при нулевой оплате `Н` равно времени, и эта ветка неотличима от
     * её отсутствия. Полагаться тут на сплошную сверку нельзя: она смотрит последние 300 дней,
     * а оплата редка — 272 строки из 23181. Если такого дня в копии не найдётся, случай честно
     * помечается пропущенным, и в отчёте это видно счётчиком «пропущено».
     */
    private static function cases(CheckRunner $runner, PDO $pdo, DayRepository $repository): void
    {
        foreach (self::categorizedDays() as $label => $query) {
            $day = self::firstDay($pdo, $query);

            if ($day === null) {
                // Категории может не найтись на маленькой или неполной копии: это не ошибка,
                // а честно помеченный пропуск — молчалить об этом нельзя.
                $runner->skip($label, 'в копии такого дня нет — случай не проверен');

                continue;
            }

            $result = self::compare($pdo, $repository, $day['date'], $day['instrument']);
            $name = $label . ' — ' . $day['date'] . ', ' . $day['instrument'] . ': '
                . $result['rows'] . ' строк';

            if ($result['problems'] === []) {
                $runner->assertTrue(true, $name . ' — совпало с формулой');
            } else {
                $runner->fail($name, implode('; ', array_slice($result['problems'], 0, self::SHOWN_PROBLEMS)));
            }
        }

        self::dayRowChecks($runner, $pdo, $repository);
    }

    /**
     * День из таблицы Дни и день без неё.
     *
     * Строка дня — это норма оплаты и комментарий: если их не читать, день на экране окажется
     * оплачиваемым по чужой норме. Отдельно проверяется отсутствие строки: NULL значит «строки
     * нет», а не «норма ноль».
     */
    private static function dayRowChecks(CheckRunner $runner, PDO $pdo, DayRepository $repository): void
    {
        $statement = $pdo->query(
            'SELECT Дата, Инструмент, НормаОплаты, Комментарий FROM Дни ORDER BY Дата DESC, Инструмент LIMIT 1'
        );
        $expected = $statement->fetch();

        if (!is_array($expected)) {
            $runner->skip('dayRow: строка дня', 'в таблице Дни нет строк — сверять нечего');

            return;
        }

        $date = (string) $expected['Дата'];
        $instrument = (string) $expected['Инструмент'];
        $actual = $repository->dayRow($instrument, $date);

        $problems = [];
        if ($actual === null) {
            $problems[] = 'dayRow вернул NULL для существующего дня';
        } else {
            self::sameOptionalNumber(
                $problems,
                'строка дня',
                'норма оплаты',
                self::normOrNull($expected['НормаОплаты']),
                $actual['НормаОплаты'] ?? null,
                1e-9
            );
            self::sameString(
                $problems,
                'строка дня',
                'комментарий',
                $expected['Комментарий'] === null ? 'NULL' : (string) $expected['Комментарий'],
                ($actual['Комментарий'] ?? null) === null ? 'NULL' : (string) $actual['Комментарий']
            );
        }

        $name = 'dayRow: день ' . $date . ', ' . $instrument . ' — норма и комментарий';
        if ($problems === []) {
            $runner->assertTrue(true, $name);
        } else {
            $runner->fail($name, implode('; ', $problems));
        }

        // Заведомо несуществующий день: строки в Дни нет, метод обязан вернуть NULL, а не строку
        // с пустой нормой.
        $runner->assertNull(
            $repository->dayRow($instrument, '1900-01-01'),
            'dayRow: за день без строки в Дни — NULL'
        );
    }

    // ─── Сплошная сверка ─────────────────────────────────────────────────────────

    /**
     * Все последние дни копии подряд, без выбора случаев. Разбор случаев ловит типовые ветки,
     * а этот проход — то, что в них не попало: редкий статус, старую запись, день с одной строкой.
     */
    private static function sweep(CheckRunner $runner, PDO $pdo, DayRepository $repository): void
    {
        $statement = $pdo->prepare(
            'SELECT DISTINCT z.Дата AS Дата, z.Инструмент AS Инструмент'
            . ' FROM Занятость z'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' ORDER BY z.Дата DESC, z.Инструмент'
            . ' LIMIT ' . self::SWEEP_DAYS
        );
        $statement->execute();

        /** @var list<array<string, mixed>> $days */
        $days = $statement->fetchAll();

        $runner->assertTrue($days !== [], 'дни копии найдены для сверки');

        if ($days === []) {
            return;
        }

        $rows = 0;
        $mismatchedDays = 0;
        $examples = [];

        foreach ($days as $day) {
            $date = (string) $day['Дата'];
            $instrument = (string) $day['Инструмент'];
            $result = self::compare($pdo, $repository, $date, $instrument);

            $rows += $result['rows'];

            if ($result['problems'] === []) {
                continue;
            }

            $mismatchedDays++;

            if (count($examples) < self::SHOWN_PROBLEMS) {
                $examples[] = $date . ' ' . $instrument . ': ' . $result['problems'][0];
            }
        }

        $runner->assertSame(
            0,
            $mismatchedDays,
            'сплошная сверка: ' . count($days) . ' дней, ' . $rows . ' строк — расхождений нет'
        );

        if ($mismatchedDays > 0) {
            $runner->fail('сплошная сверка: примеры', implode('; ', $examples));
        }
    }

    // ─── Сверка одного дня ───────────────────────────────────────────────────────

    /**
     * Строки дня из базы против строк, которые отдал репозиторий.
     *
     * Ожидания считаются формулой на PHP по тем же строкам, что видит запрос. Проверяются оба
     * чтения сразу: просмотр (оплата из нормы) и правка (оплата сырая). Расхождение с базой
     * попадает в список словами — по нему видно, какое поле и на какой строке разошлось.
     *
     * @return array{rows: int, problems: list<string>}
     */
    private static function compare(PDO $pdo, DayRepository $repository, string $date, string $instrument): array
    {
        $raw = self::rawRows($pdo, $date, $instrument);
        $view = $repository->dayForView($instrument, $date);
        $edit = $repository->dayForEdit($instrument, $date);

        $problems = [];

        if (count($view) !== count($raw)) {
            $problems[] = 'на просмотре строк ' . count($view) . ', а в базе ' . count($raw);
        }
        if (count($edit) !== count($raw)) {
            $problems[] = 'на правке строк ' . count($edit) . ', а в базе ' . count($raw);
        }

        $formulaRows = [];
        foreach ($raw as $row) {
            $formulaRows[] = [
                'worked' => (int) $row['Время'],
                'payment' => self::numberOrNull($row['Оплата']),
                'norm' => self::numberOrNull($row['НормаОплаты']),
                'accounting' => (int) $row['Учёт'],
                'status' => (string) $row['Статус'],
            ];
        }

        $average = PointsFormula::averageUnpaidMinutes($formulaRows);

        foreach ($raw as $index => $row) {
            $who = (string) $row['Фамилия'] . ' ' . (string) $row['Имя'];
            $viewRow = $view[$index] ?? null;
            $editRow = $edit[$index] ?? null;

            if (!is_array($viewRow) || !is_array($editRow)) {
                $problems[] = $who . ': строки нет в ответе репозитория';

                continue;
            }

            $formula = $formulaRows[$index];
            $counted = PointsFormula::counted($formula['accounting'], $formula['status']);
            $unpaid = PointsFormula::unpaidMinutes($formula['worked'], $formula['payment'], $formula['norm']);
            $points = PointsFormula::roundForDisplay(
                PointsFormula::points($unpaid, $average, $counted),
                self::DISPLAY_PRECISION
            );
            $payment = PointsFormula::paymentOnView($formula['worked'], $unpaid, $formula['norm']);
            $minutes = PointsFormula::minutesForDisplay($unpaid);

            // Порядок строк задаётся фамилией и именем — сравнение с базовой строкой по тому же
            // месту это и проверяет: сдвиг на строку сразу виден.
            self::sameString($problems, $who, 'фамилия', (string) $row['Фамилия'], (string) $viewRow['Фамилия']);
            self::sameString($problems, $who, 'имя', (string) $row['Имя'], (string) $viewRow['Имя']);
            self::sameString($problems, $who, 'статус', (string) $row['Статус'], (string) $viewRow['Статус']);
            self::sameNumber($problems, $who, 'учёт', (float) $formula['accounting'], (float) $viewRow['Учёт'], 0.0);
            self::sameNumber($problems, $who, 'время', (float) $formula['worked'], (float) $viewRow['Время'], 0.0);
            self::sameNumber(
                $problems,
                $who,
                'неоплаченное время',
                (float) $minutes,
                (float) $viewRow['НеоплаченноеВремя'],
                0.0
            );
            // Баллы показываются округлением до трёх знаков — умолчание настройки display.precision
            // (§16), — и обе половины округляет PHP: ROUND(x, 3) в MariaDB для чисел с плавающей
            // точкой округляет «к чётному» и на ровно половине третьего знака даёт другое число,
            // чем PHP и v2. Сверяем то, что покажет экран.
            self::sameNumber(
                $problems,
                $who,
                'баллы',
                $points,
                PointsFormula::roundForDisplay((float) $viewRow['Баллы'], self::DISPLAY_PRECISION),
                1e-6
            );
            self::sameOptionalNumber($problems, $who, 'оплата на просмотре', $payment, $viewRow['Оплата'], 0.0);
            self::sameOptionalNumber(
                $problems,
                $who,
                'оплата на правке',
                $formula['payment'],
                $editRow['Оплата'],
                0.0
            );
        }

        return ['rows' => count($raw), 'problems' => $problems];
    }

    // ─── Данные из базы ──────────────────────────────────────────────────────────

    /**
     * Дни для разбора случаев. Ключ — название случая, значение — запрос, возвращающий один день.
     *
     * @return array<string, string>
     */
    private static function categorizedDays(): array
    {
        return [
            'самый поздний день' => self::dayQuery('', 'z.Дата DESC, z.Инструмент ASC'),
            'самый ранний день' => self::dayQuery('', 'z.Дата ASC, z.Инструмент ASC'),
            'день с нормой оплаты' => self::dayQuery('d.НормаОплаты > 0', 'z.Дата DESC, z.Инструмент ASC'),
            'день без нормы оплаты' => self::dayQuery('d.НормаОплаты IS NULL', 'z.Дата DESC, z.Инструмент ASC'),
            'день с оплатой и нормой' => self::dayQuery(
                'z.Оплата > 0 AND d.НормаОплаты > 0',
                'z.Дата DESC, z.Инструмент ASC'
            ),
            'день с оплатой без нормы' => self::dayQuery(
                'z.Оплата > 0 AND (d.НормаОплаты IS NULL OR d.НормаОплаты <= 0)',
                'z.Дата DESC, z.Инструмент ASC'
            ),
            'день со статусом не «ОК»' => self::dayQuery("z.Статус <> 'ОК'", 'z.Дата DESC, z.Инструмент ASC'),
            'день со строкой вне учёта' => self::dayQuery('m.Учёт <> 1', 'z.Дата DESC, z.Инструмент ASC'),
        ];
    }

    /**
     * Запрос одного дня. Склейка таблиц та же, что в DayRepository, — иначе сверять было бы нечего:
     * если в проверке и в коде JOIN разойдутся, оба вернут согласованную чушь.
     */
    private static function dayQuery(string $condition, string $order): string
    {
        $where = $condition === '' ? '' : ' WHERE ' . $condition;

        return 'SELECT z.Дата AS Дата, z.Инструмент AS Инструмент'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . $where
            . ' ORDER BY ' . $order
            . ' LIMIT 1';
    }

    /**
     * @return array{date: string, instrument: string}|null
     */
    private static function firstDay(PDO $pdo, string $query): ?array
    {
        $statement = $pdo->prepare($query);
        $statement->execute();
        $row = $statement->fetch();

        if (!is_array($row)) {
            return null;
        }

        return [
            'date' => (string) $row['Дата'],
            'instrument' => (string) $row['Инструмент'],
        ];
    }

    /**
     * Сырые строки дня: то, что лежит в таблицах, без единой формулы. Порядок — тот же, что в
     * DayRepository: сверка идёт по месту в списке, поэтому порядок обязан совпадать.
     *
     * @return list<array<string, mixed>>
     */
    private static function rawRows(PDO $pdo, string $date, string $instrument): array
    {
        $statement = $pdo->prepare(
            'SELECT z.Фамилия AS Фамилия, z.Имя AS Имя, m.Учёт AS Учёт, z.Статус AS Статус,'
            . ' z.Время AS Время, z.Оплата AS Оплата, d.НормаОплаты AS НормаОплаты'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE z.Дата = ? AND z.Инструмент = ?'
            . ' ORDER BY z.Фамилия, z.Имя'
        );
        $statement->execute([$date, $instrument]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }

    // ─── Сравнение значений ──────────────────────────────────────────────────────

    /** @param list<string> $problems */
    private static function sameString(
        array &$problems,
        string $who,
        string $field,
        string $expected,
        string $actual
    ): void {
        if ($expected !== $actual) {
            $problems[] = $who . ': ' . $field . ' — ожидалось «' . $expected . '», получено «' . $actual . '»';
        }
    }

    /** @param list<string> $problems */
    private static function sameNumber(
        array &$problems,
        string $who,
        string $field,
        float $expected,
        float $actual,
        float $tolerance
    ): void {
        if (abs($expected - $actual) > $tolerance) {
            $problems[] = $who . ': ' . $field . ' — ожидалось ' . self::text($expected)
                . ', получено ' . self::text($actual);
        }
    }

    /**
     * Число, которое может отсутствовать. NULL и ноль — разные состояния, поэтому они
     * сравниваются как есть, а не приводятся к одному.
     *
     * @param list<string> $problems
     */
    private static function sameOptionalNumber(
        array &$problems,
        string $who,
        string $field,
        int|float|null $expected,
        mixed $actual,
        float $tolerance
    ): void {
        if ($expected === null || $actual === null) {
            if ($expected !== null || $actual !== null) {
                $problems[] = $who . ': ' . $field . ' — ожидалось ' . self::text($expected)
                    . ', получено ' . self::text($actual);
            }

            return;
        }

        self::sameNumber($problems, $who, $field, (float) $expected, (float) $actual, $tolerance);
    }

    /**
     * Значение из базы как число: DECIMAL и INT pdo_mysql отдаёт по-разному, а пустое значение —
     * как NULL. NULL остаётся NULL: подставить вместо него ноль значило бы потерять разницу между
     * «нормы нет» и «норма ноль». У нормы оплаты к этому правилу решения 121 добавляется ещё одно —
     * ноль и меньше тоже читаются как «нормы нет» (`normOrNull` ниже).
     */
    private static function numberOrNull(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    /**
     * Норма из базы по правилу решения 121: ноль и меньше — это «нормы нет», то есть `NULL`.
     *
     * Своим счётом, а не зовом DayRepository: проверка, которая зовёт тот же класс, что и страница,
     * повторила бы его ответ и осталась бы зелёной при любой ошибке в нём. Правило записано здесь
     * заново, и строка дня сверяется с ним, а не с тем, что вернул репозиторий.
     */
    private static function normOrNull(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $norm = (float) $value;

        return $norm > 0.0 ? $norm : null;
    }

    /**
     * Значение словами. Дробные — с запасом знаков, как в CheckRunner: разницу надо видеть,
     * а не сглаживать. Принимает mixed, потому что приходит и из базы, и из формулы.
     */
    private static function text(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_float($value)) {
            $text = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');

            return $text === '' || $text === '-' ? '0' : $text;
        }
        if (is_bool($value)) {
            return $value ? 'да' : 'нет';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return gettype($value);
    }
}
