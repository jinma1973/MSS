<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Points\PointsFormula;
use App\Infrastructure\Database\StatsRepository;
use App\Tests\Support\CheckRunner;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Проверки статистики: шаг 3 плана (sql-layer/11), записка §7.
 *
 * Смысл — тот же, что у суммы за период, но склейка здесь третья по счёту: не «день» и не «сумма
 * за промежуток», а матрица «музыканты × периоды». Ошибка тут не видна ни на формуле, ни на дне,
 * ни на сумме: перепутанное окно среднего, потерянный период, пропавший музыкант без строк,
 * не тот счётчик строк со статусом «ОК» (по нему ставится фиолетовая пометка) — всё это
 * проявляется только на длинной сетке.
 *
 * Ожидания считаются на PHP тем же PointsFormula, что уже доказан равным старой системе на всей
 * базе (architecture.md §6), а список периодов — по сырым датам, без участия SQL-группировки:
 * если в проверке и в запросе группировка разойдётся (например, месяц возьмётся не тот), числа
 * сойдутся на согласованной чепухе. По той же причине в проверке нет ничего из кода под проверкой,
 * кроме самого вызова: границы уровня, ключи периодов и подписи считаются здесь заново. Из
 * репозитория взяты только номера уровней (1/2/3) — это внешний договор (в v2 тот же номер
 * приходил параметром `level` в адресе страницы, classPeriod.php), а не деталь репозитория, и их
 * значения проверка закрепляет отдельно: иначе подмена номера уехала бы вслед за ожиданием.
 *
 * Чего в проверке нет и почему. Статистика v2 брала сохранённые баллы из `Занятость.Баллы`, а не
 * формулу (§7), и на копии эти числа расходятся с формулой — сверять с ними нечего. Режим
 * сравнения и итоговые столбцы считает показ, а не репозиторий (§7): их сверка появится вместе
 * со страницей, на этой она была бы проверкой отсутствующего кода. Столбец «корректировка»
 * сравнивается как есть: таблица `Корректировка` пуста, поэтому числа нулевые, и проверка
 * подтверждает именно это — а вот признак «дни корректировок есть» берётся из базы и печатается
 * в названии случая, чтобы пустой столбец не выглядел проверенным.
 *
 * Групп две: самая большая — на ней видно состав, порядок и длину сетки, — и, если оплаты в ней
 * нет вовсе, ещё та, где есть строки с оплатой и нормой. Оплата на копии встречается только
 * в группе альтов (сказал заказчик), но выбирается группа по данным, а не по названию: имя
 * группы — не свойство формулы (решение 32).
 *
 * Допуск на баллы (TOLERANCE) — тот же, что у суммы за период, и по той же причине: клетка это
 * сумма дневных баллов, среднее дня обе половины округляют до AVERAGE_PRECISION знаков, и младший
 * разряд округления копится по числу дней. На четырёхзначной сумме это меньше 10⁻⁴ — на четыре
 * порядка мельче показываемых трёх знаков. Всё, что крупнее, — настоящая ошибка: не та колонка,
 * не тот JOIN, периодическое окно вместо дневного или потерянный период дают куда больше.
 *
 * Без базы проверки помечаются пропущенными, как и у дня: страница /_tests должна открываться
 * и там, где копии нет.
 *
 * Мелкие помощники (ключ строки, вывод числа словами, чтение сырых строк) повторены здесь, а не
 * вынесены в общий класс: то же сделано в DayChecks и PeriodChecks. Проверка, зависящая от общего
 * кода, ломается вместе с ним — а тогда непонятно, что именно сломалось.
 */
final class StatsChecks
{
    /** Допуск на баллы при сверке клеток — почему такой, написано в заголовке класса. */
    private const TOLERANCE = 1e-3;

    /** Сколько примеров расхождений показывать — остальное только портит отчёт. */
    private const SHOWN_PROBLEMS = 5;

    /**
     * Подписи месяцев для проверки заголовков столбцов. Значения продублированы, а не взяты
     * из StatsRepository: проверка обязана получить их независимо.
     */
    private const MONTH_LABELS = [
        1 => 'янв',
        2 => 'фев',
        3 => 'мар',
        4 => 'апр',
        5 => 'май',
        6 => 'июн',
        7 => 'июл',
        8 => 'авг',
        9 => 'сен',
        10 => 'окт',
        11 => 'ноя',
        12 => 'дек',
    ];

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        $runner->group('Статистика: разбор случаев');

        if ($pdo === null) {
            $runner->skip(
                'Статистика',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        try {
            $instruments = self::checkInstruments($pdo);
        } catch (Throwable $e) {
            $runner->fail('Статистика', 'запрос не выполнен: ' . $e->getMessage());

            return;
        }

        if ($instruments === []) {
            $runner->skip('Статистика', 'в таблице Занятость нет строк — сверять нечего');

            return;
        }

        $repository = new StatsRepository($pdo);

        try {
            self::cases($runner, $pdo, $repository, $instruments);
        } catch (Throwable $e) {
            $runner->fail('Статистика', 'запрос не выполнен: ' . $e->getMessage());
        }

        $runner->group('Статистика: крайние случаи');

        try {
            self::edgeCases($runner, $pdo, $repository, $instruments[0]);
        } catch (Throwable $e) {
            $runner->fail('Крайние случаи', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    // ─── Разбор случаев ──────────────────────────────────────────────────────────

    /**
     * Шесть случаев на группу: все три уровня на настоящих данных, оба конца учётного периода
     * и месяц, в который группа не работала ни разу.
     *
     * «Весь учётный период» — самый ценный случай: на нём одном видно, осталось ли окно среднего
     * дневным на длинной сетке, и видно всех музыкантов сразу. Месяц нужен потому, что в нём
     * клетки — дни, и в коротком месяце видна каждая клетка, включая пустые: пустая клетка — это
     * та самая фиолетовая пометка, и её появление проверяется отдельно. Годы и месяцы на обоих
     * концах данных ловят потерянный первый или последний период.
     *
     * Последняя проверка — не сверка чисел, а сторож: она падает, если в сверенных периодах не
     * нашлось ни одной клетки без рабочих строк или ни одной строки с оплатой и нормой. Молча
     * пропущенная ветка — это как раз то, чего в отчёте не видно, а цена у неё высокая
     * (решения 27–29, 32).
     *
     * @param list<string> $instruments
     */
    private static function cases(
        CheckRunner $runner,
        PDO $pdo,
        StatsRepository $repository,
        array $instruments
    ): void {
        $sawPayment = false;
        $emptyCells = 0;

        foreach ($instruments as $instrument) {
            foreach (self::caseList($pdo, $instrument) as $label => $case) {
                [$level, $date] = $case;

                $actual = $repository->matrix($instrument, $level, $date);
                $expected = self::expectation($pdo, $instrument, $level, $date);

                if ($expected['paid']) {
                    $sawPayment = true;
                }
                $emptyCells += self::emptyCellCount($expected);

                $problems = self::compare($expected, $actual, $level);

                $name = $label . ' (' . $instrument . ') — ' . self::levelName($level) . ' за ' . $date
                    . ': ' . count($actual['periods']) . ' столбцов, ' . count($actual['rows']) . ' строк';
                if ($level === StatsRepository::LEVEL_YEARS) {
                    $name .= ', дней корректировок: ' . $expected['correctionDays'];
                }

                if ($problems === []) {
                    $runner->assertTrue(true, $name . ' — совпало с формулой');
                } else {
                    $runner->fail($name, implode('; ', array_slice($problems, 0, self::SHOWN_PROBLEMS)));
                }
            }
        }

        $runner->assertTrue(
            $sawPayment,
            'ветка оплаты проверена: в сверенных периодах есть строка с оплатой и нормой'
        );

        $runner->assertTrue(
            $emptyCells > 0,
            'ветка «нет рабочих строк» проверена: в сверенных матрицах есть такие клетки ('
            . $emptyCells . '), по ним в показе ставится фиолетовая пометка'
        );
    }

    /**
     * Случаи для одной группы. Ключ — название случая, значение — уровень и дата внутри периода.
     *
     * Даты берутся по данным (первая и последняя), а «месяц раньше данных» — на месяц назад
     * от первой даты группы: заведомо пустой набор периодов, на котором проверяется обещание
     * «строки на месте, клеток нет», а не числа.
     *
     * @return array<string, array{0: int, 1: string}>
     */
    private static function caseList(PDO $pdo, string $instrument): array
    {
        $min = self::scalar($pdo, 'SELECT MIN(Дата) FROM Занятость WHERE Инструмент = ?', [$instrument]);
        $max = self::scalar($pdo, 'SELECT MAX(Дата) FROM Занятость WHERE Инструмент = ?', [$instrument]);

        if ($min === null || $max === null) {
            return [];
        }

        // Ровно «первое число прошлого месяца», а не «минус месяц»: при вычитании месяца
        // тридцать первое число короткого месяца заезжает внутрь того же месяца, и случай
        // «до данных» перестал бы быть пустым, оставшись при этом пройденным.
        $before = (new DateTimeImmutable($min))->modify('first day of previous month')->format('Y-m-d');

        return [
            'весь учётный период' => [StatsRepository::LEVEL_YEARS, $max],
            'год последней даты' => [StatsRepository::LEVEL_MONTHS, $max],
            'год первой даты' => [StatsRepository::LEVEL_MONTHS, $min],
            'месяц последней даты' => [StatsRepository::LEVEL_DAYS, $max],
            'месяц первой даты' => [StatsRepository::LEVEL_DAYS, $min],
            'месяц раньше данных' => [StatsRepository::LEVEL_DAYS, $before],
        ];
    }

    // ─── Ожидания ────────────────────────────────────────────────────────────────

    /**
     * Всё, что должно получиться, посчитанное по сырым данным.
     *
     * Границы уровня задаются здесь же (месяц даты, год даты, а у третьего уровня границ нет),
     * поэтому ожидание не зависит от того, что вернул репозиторий: сравнение границ и столбцов —
     * такая же проверка, как сравнение баллов.
     *
     * @return array{
     *     from: string,
     *     to: string,
     *     periods: list<array{key: string, start: string, end: string, label: string}>,
     *     musicians: array<string, string>,
     *     points: array<string, array<string, float>>,
     *     working: array<string, array<string, int>>,
     *     corrections: array<string, float>,
     *     correctionDays: int,
     *     paid: bool
     * }
     */
    private static function expectation(PDO $pdo, string $instrument, int $level, string $date): array
    {
        $bounds = self::levelBounds($level, $date);
        $from = $bounds === null ? null : $bounds[0];
        $to = $bounds === null ? null : $bounds[1];

        $periods = self::expectedPeriods(self::rawDates($pdo, $instrument, $from, $to), $level);
        $cells = self::expectedCells(self::rawRows($pdo, $instrument, $from, $to), $level);

        $musicians = [];
        foreach (self::accountingMusicians($pdo, $instrument) as $musician) {
            $musicians[self::keyOf($musician[0], $musician[1])] = $musician[0] . ' ' . $musician[1];
        }

        $expectedFrom = $periods === [] ? '' : $periods[0]['start'];
        $expectedTo = $periods === [] ? '' : $periods[count($periods) - 1]['end'];

        $corrections = [];
        $correctionDays = 0;

        // Столбец корректировок бывает только на третьем уровне и только когда есть показанные
        // периоды: ровно то же условие у репозитория, и проверяется оно сравнением.
        if ($level === StatsRepository::LEVEL_YEARS && $periods !== []) {
            $corrections = self::correctionRows($pdo, $instrument, $expectedFrom, $expectedTo);
            $correctionDays = self::correctionDays($pdo, $instrument);
        }

        return [
            'from' => $expectedFrom,
            'to' => $expectedTo,
            'periods' => $periods,
            'musicians' => $musicians,
            'points' => $cells['points'],
            'working' => $cells['working'],
            'corrections' => $corrections,
            'correctionDays' => $correctionDays,
            'paid' => $cells['paid'],
        ];
    }

    /**
     * Столбцы: все периоды уровня, в которые группа работала хотя бы раз за показанный набор.
     *
     * Периоды собираются из сырых дат на PHP, а не берутся из запроса: тогда неверная группировка
     * в запросе (месяц вместо года, потерянный период) видна как расхождение, а не подтверждается
     * тем же самым запросом. Порядок — по возрастанию ключа, то есть по календарю: ключи этого
     * вида (дата, первое число месяца, первое января) сортируются как строки ровно в том же
     * порядке.
     *
     * @param list<string> $dates даты всех строк занятости группы, без отбора по учёту
     * @return list<array{key: string, start: string, end: string, label: string}>
     */
    private static function expectedPeriods(array $dates, int $level): array
    {
        $keys = [];
        foreach ($dates as $date) {
            $keys[self::periodKeyOf($date, $level)] = true;
        }
        ksort($keys);

        $periods = [];
        foreach (array_keys($keys) as $key) {
            $start = (string) $key;

            $periods[] = [
                'key' => $start,
                'start' => $start,
                'end' => self::periodEndOf($start, $level),
                'label' => self::periodLabelOf($start, $level),
            ];
        }

        return $periods;
    }

    /**
     * Клетки: баллы и число рабочих строк по каждому музыканту и периоду.
     *
     * Среднее считается по дню — так же, как в запросе (PARTITION BY z.Дата), и это главное, что
     * здесь проверяется. Строки берутся только с Учёт = 1 (запрос их тоже отбирает), поэтому
     * среднее дня совпадает с запросом по построению. Музыкант без строк в ответе всё равно
     * должен быть — но его клеток здесь нет вовсе, и это правильно: отсутствие клетки и ноль
     * в клетке показываются одинаково (§13, п. 13).
     *
     * @param list<array<string, mixed>> $raw
     * @return array{points: array<string, array<string, float>>, working: array<string, array<string, int>>, paid: bool}
     */
    private static function expectedCells(array $raw, int $level): array
    {
        $rowsByDate = [];
        foreach ($raw as $row) {
            $rowsByDate[(string) $row['Дата']][] = self::formulaRow($row);
        }

        $averageByDate = [];
        foreach ($rowsByDate as $date => $rows) {
            $averageByDate[$date] = PointsFormula::averageUnpaidMinutes($rows);
        }

        $points = [];
        $working = [];

        foreach ($raw as $row) {
            $date = (string) $row['Дата'];
            $formula = self::formulaRow($row);
            $key = self::keyOf((string) $row['Фамилия'], (string) $row['Имя']);
            $period = self::periodKeyOf($date, $level);

            $counted = PointsFormula::counted($formula['accounting'], $formula['status']);
            $unpaid = PointsFormula::unpaidMinutes($formula['worked'], $formula['payment'], $formula['norm']);
            $value = PointsFormula::points($unpaid, $averageByDate[$date], $counted);

            $points[$key][$period] = ($points[$key][$period] ?? 0.0) + $value;

            if ($formula['status'] === PointsFormula::WORKING_STATUS) {
                $working[$key][$period] = ($working[$key][$period] ?? 0) + 1;
            }
        }

        return ['points' => $points, 'working' => $working, 'paid' => self::hasPaidRow($raw)];
    }

    // ─── Сверка матрицы ──────────────────────────────────────────────────────────

    /**
     * Матрица против ожидания. Сверяется всё, что репозиторий обещает:
     *
     *   - уровень, границы набора и столбцы (ключ, начало, конец, подпись) — по порядку. Порядок
     *     здесь часть обещания: в v2 его не было вовсе (§13, п. 8);
     *   - строки — все музыканты с Учёт = 1, включая тех, у кого нет ни одной строки занятости:
     *     и пропавший, и лишний человек одинаково расхождение. Порядок — по фамилии, затем имени;
     *   - клетки — баллы (с допуском TOLERANCE) и число рабочих строк (точно) по каждому периоду.
     *     Сравниваются все клетки сетки, а не только непустые: пустая клетка — это и есть
     *     фиолетовая пометка, и её потеря выглядела бы как «всё сошлось»;
     *   - корректировки — на третьем уровне суммы по музыкантам, а число дней корректировок
     *     сверяется на всех трёх: на первом и втором столбца быть не должно вовсе (как в v2),
     *     и нулевой счётчик — часть этого обещания.
     *
     * @param array{
     *     from: string, to: string,
     *     periods: list<array{key: string, start: string, end: string, label: string}>,
     *     musicians: array<string, string>,
     *     points: array<string, array<string, float>>,
     *     working: array<string, array<string, int>>,
     *     corrections: array<string, float>,
     *     correctionDays: int,
     *     paid: bool
     * } $expected
     * @param array{
     *     level: int, from: string, to: string,
     *     periods: list<array{key: string, start: string, end: string, label: string}>,
     *     rows: list<array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *                      РабочихСтрок: array<string, int>, Корректировка: float}>,
     *     correctionDays: int
     * } $actual
     * @return list<string>
     */
    private static function compare(array $expected, array $actual, int $level): array
    {
        $problems = [];

        if ($actual['level'] !== $level) {
            $problems[] = 'уровень ' . $actual['level'] . ', ожидался ' . $level;
        }
        if ($actual['from'] !== $expected['from'] || $actual['to'] !== $expected['to']) {
            $problems[] = 'границы набора — ожидалось ' . $expected['from'] . '..' . $expected['to']
                . ', получено ' . $actual['from'] . '..' . $actual['to'];
        }

        if ($actual['correctionDays'] !== $expected['correctionDays']) {
            $problems[] = 'дней корректировок — ожидалось ' . $expected['correctionDays']
                . ', получено ' . $actual['correctionDays'];
        }

        self::comparePeriods($problems, $expected['periods'], $actual['periods']);

        $actualRows = [];
        foreach ($actual['rows'] as $row) {
            $actualRows[self::keyOf($row['Фамилия'], $row['Имя'])] = $row;
        }

        foreach ($expected['musicians'] as $key => $who) {
            if (!isset($actualRows[$key])) {
                $problems[] = 'нет музыканта ' . $who;
            }
        }

        foreach ($actualRows as $key => $row) {
            if (!isset($expected['musicians'][$key])) {
                $problems[] = 'лишний музыкант ' . $row['Фамилия'] . ' ' . $row['Имя'];
            }
        }

        if (count($actual['rows']) !== count($expected['musicians'])) {
            $problems[] = 'строк ' . count($actual['rows']) . ', ожидалось ' . count($expected['musicians']);
        }

        $order = self::orderProblems($actual['rows']);
        if ($order !== null) {
            $problems[] = $order;
        }

        foreach ($expected['periods'] as $period) {
            $key = $period['key'];

            foreach ($expected['musicians'] as $rowKey => $who) {
                if (!isset($actualRows[$rowKey])) {
                    continue;
                }

                $row = $actualRows[$rowKey];
                $wantPoints = $expected['points'][$rowKey][$key] ?? 0.0;
                $gotPoints = $row['Баллы'][$key] ?? 0.0;

                if (abs($gotPoints - $wantPoints) > self::TOLERANCE) {
                    $problems[] = $who . ', ' . $period['label'] . ': баллы — ожидалось '
                        . self::text($wantPoints) . ', получено ' . self::text($gotPoints);
                }

                $wantWorking = $expected['working'][$rowKey][$key] ?? 0;
                $gotWorking = $row['РабочихСтрок'][$key] ?? 0;

                if ($gotWorking !== $wantWorking) {
                    $problems[] = $who . ', ' . $period['label'] . ': рабочих строк — ожидалось '
                        . $wantWorking . ', получено ' . $gotWorking;
                }
            }
        }

        // Клетки, которых быть не должно: лишний столбец заметен только так — по сравнению
        // значений его не поймать.
        foreach ($actualRows as $rowKey => $row) {
            $extra = self::extraCellProblems($row['Баллы'], $row['РабочихСтрок'], $expected['periods']);
            foreach ($extra as $problem) {
                $problems[] = $row['Фамилия'] . ' ' . $row['Имя'] . ': ' . $problem;
            }
        }

        self::compareCorrections($problems, $expected, $actualRows, $level);

        return $problems;
    }

    /**
     * Столбцы: тот же состав, тот же порядок, те же границы и подписи.
     *
     * @param list<string> $problems
     * @param list<array{key: string, start: string, end: string, label: string}> $expected
     * @param list<array{key: string, start: string, end: string, label: string}> $actual
     */
    private static function comparePeriods(array &$problems, array $expected, array $actual): void
    {
        $expectedKeys = [];
        foreach ($expected as $period) {
            $expectedKeys[] = $period['key'];
        }

        $actualKeys = [];
        foreach ($actual as $period) {
            $actualKeys[] = $period['key'];
        }

        if ($expectedKeys !== $actualKeys) {
            $problems[] = 'столбцы — ожидалось ' . self::listText($expectedKeys)
                . ', получено ' . self::listText($actualKeys);

            return;
        }

        foreach ($expected as $index => $period) {
            $got = $actual[$index];

            if ($got['start'] !== $period['start'] || $got['end'] !== $period['end']) {
                $problems[] = 'границы столбца ' . $period['key'] . ' — ожидалось '
                    . $period['start'] . '..' . $period['end'] . ', получено '
                    . $got['start'] . '..' . $got['end'];
            }
            if ($got['label'] !== $period['label']) {
                $problems[] = 'подпись столбца ' . $period['key'] . ' — ожидалось '
                    . $period['label'] . ', получено ' . $got['label'];
            }
        }
    }

    /**
     * Клетки строки, которых нет ни в одном ожидаемом столбце. Отдельно от сверки значений:
     * лишняя клетка со значением ноль по значениям не отличается от правильной.
     *
     * @param array<string, float> $points
     * @param array<string, int> $working
     * @param list<array{key: string, start: string, end: string, label: string}> $periods
     * @return list<string>
     */
    private static function extraCellProblems(array $points, array $working, array $periods): array
    {
        $known = [];
        foreach ($periods as $period) {
            $known[$period['key']] = true;
        }

        $problems = [];
        foreach ([$points, $working] as $cells) {
            foreach ($cells as $key => $value) {
                if (!isset($known[$key])) {
                    $problems[] = 'лишняя клетка ' . $key;
                }
            }
        }

        return $problems;
    }

    /**
     * Столбец корректировок. На третьем уровне — суммы по музыкантам, на первом и втором — ни
     * одного ненулевого значения: столбец там не показывается (как в v2). Число дней сверяется
     * в compare() отдельно и на всех уровнях.
     *
     * @param list<string> $problems
     * @param array{
     *     from: string, to: string,
     *     periods: list<array{key: string, start: string, end: string, label: string}>,
     *     musicians: array<string, string>,
     *     points: array<string, array<string, float>>,
     *     working: array<string, array<string, int>>,
     *     corrections: array<string, float>,
     *     correctionDays: int,
     *     paid: bool
     * } $expected
     * @param array<string, array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *                            РабочихСтрок: array<string, int>, Корректировка: float}> $actualRows
     */
    private static function compareCorrections(
        array &$problems,
        array $expected,
        array $actualRows,
        int $level
    ): void {
        if ($level !== StatsRepository::LEVEL_YEARS) {
            foreach ($actualRows as $row) {
                if ($row['Корректировка'] !== 0.0) {
                    $problems[] = $row['Фамилия'] . ' ' . $row['Имя']
                        . ': корректировка на уровне ' . $level . ' не ожидалась';
                }
            }

            return;
        }

        foreach ($expected['musicians'] as $key => $who) {
            if (!isset($actualRows[$key])) {
                continue;
            }

            $want = $expected['corrections'][$key] ?? 0.0;
            $got = $actualRows[$key]['Корректировка'];

            if (abs($got - $want) > self::TOLERANCE) {
                $problems[] = $who . ': корректировка — ожидалось ' . self::text($want)
                    . ', получено ' . self::text($got);
            }
        }
    }

    /**
     * Сколько клеток сетки осталось без единой рабочей строки — по ожиданию, а не по ответу
     * репозитория: так это утверждение о данных, а не повтор уже сверенных чисел. Нужно только
     * сторожу: если таких клеток не окажется ни в одном случае, ветка «нет рабочих строк»
     * осталась бы непроверенной, и отчёт об этом должен сказать.
     *
     * @param array{
     *     from: string, to: string,
     *     periods: list<array{key: string, start: string, end: string, label: string}>,
     *     musicians: array<string, string>,
     *     working: array<string, array<string, int>>,
     *     correctionDays: int
     * } $expected
     */
    private static function emptyCellCount(array $expected): int
    {
        $count = 0;

        foreach (array_keys($expected['musicians']) as $rowKey) {
            foreach ($expected['periods'] as $period) {
                if (($expected['working'][$rowKey][$period['key']] ?? 0) === 0) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Порядок строк: по фамилии, затем имени — как задаёт запрос. Первое нарушение словами,
     * потому что порядок — одно свойство, а не список расхождений.
     *
     * @param list<array{Фамилия: string, Имя: string}> $rows
     */
    private static function orderProblems(array $rows): ?string
    {
        for ($i = 1; $i < count($rows); $i++) {
            $surnameA = $rows[$i - 1]['Фамилия'];
            $nameA = $rows[$i - 1]['Имя'];
            $surnameB = $rows[$i]['Фамилия'];
            $nameB = $rows[$i]['Имя'];

            if (self::compareWho($surnameA, $nameA, $surnameB, $nameB) > 0) {
                return 'порядок: ' . $surnameA . ' ' . $nameA . ' стоит выше ' . $surnameB . ' ' . $nameB;
            }
        }

        return null;
    }

    // ─── Крайние случаи ──────────────────────────────────────────────────────────

    /**
     * То, что задаётся руками, а не выбирается по данным: недопустимый уровень и группа без
     * данных. Обещания те же, что и у остальных проверок: чужая страница не должна ронять показ
     * фатальной ошибкой, а отсутствие данных — выглядеть как данные.
     */
    private static function edgeCases(
        CheckRunner $runner,
        PDO $pdo,
        StatsRepository $repository,
        string $instrument
    ): void {
        $runner->assertSame(
            [1, 2, 3],
            [StatsRepository::LEVEL_DAYS, StatsRepository::LEVEL_MONTHS, StatsRepository::LEVEL_YEARS],
            'уровни 1/2/3 — как в адресе страницы и в v2 (номера, которыми пользуются ожидания)'
        );

        $runner->assertThrows(
            InvalidArgumentException::class,
            static function () use ($repository, $instrument, $pdo): void {
                $repository->matrix($instrument, 4, self::sampleDate($pdo, $instrument));
            },
            'уровень 4 отвергнут (в v2 на это было своё исключение)'
        );

        $runner->assertThrows(
            InvalidArgumentException::class,
            static function () use ($repository, $instrument, $pdo): void {
                $repository->matrix($instrument, 0, self::sampleDate($pdo, $instrument));
            },
            'уровень 0 отвергнут'
        );

        $date = self::sampleDate($pdo, $instrument);
        $unknown = $repository->matrix('НетТакойГруппы', StatsRepository::LEVEL_DAYS, $date);

        $runner->assertSame([], $unknown['periods'], 'неизвестная группа: столбцов нет');
        $runner->assertSame([], $unknown['rows'], 'неизвестная группа: строк нет');
        $runner->assertSame(
            ['', '', 0],
            [$unknown['from'], $unknown['to'], $unknown['correctionDays']],
            'неизвестная группа: пустые границы и ни одного дня корректировок'
        );
    }

    /** Дата внутри учётного периода группы — для случаев, которым нужна любая настоящая дата. */
    private static function sampleDate(PDO $pdo, string $instrument): string
    {
        $max = self::scalar($pdo, 'SELECT MAX(Дата) FROM Занятость WHERE Инструмент = ?', [$instrument]);

        return $max ?? '2000-01-01';
    }

    // ─── Данные из базы ──────────────────────────────────────────────────────────

    /**
     * Группы для сверки статистики. Всегда самая большая — на ней видно и состав, и порядок,
     * и длину сетки. И, если оплаты в ней нет вовсе, ещё одна группа, где есть строки с оплатой
     * и нормой: без неё ветка «Оплата / НормаОплаты» в клетках не проверяется ничем — при нулевой
     * оплате `Н = Время`, и подмена оплаты на время прошла бы незамеченной (решение 32).
     *
     * @return list<string>
     */
    private static function checkInstruments(PDO $pdo): array
    {
        $largest = self::largestInstrument($pdo);
        if ($largest === null) {
            return [];
        }

        $instruments = [$largest];
        $withPayment = self::instrumentWithMostPaidRows($pdo);
        if ($withPayment !== null && $withPayment !== $largest) {
            $instruments[] = $withPayment;
        }

        return $instruments;
    }

    /**
     * Группа, у которой больше всего строк с оплатой и нормой. Именно «больше всего»: на одной
     * такой строке ветка оплаты проверяется вяло, а на целом месяце — как надо.
     *
     * Норма без оплаты не годится: при нулевой оплате деление даёт ноль, `Н` остаётся временем,
     * и от ветки без оплаты такой случай не отличается. Оплата без нормы — тем более: там деления
     * нет вовсе.
     */
    private static function instrumentWithMostPaidRows(PDO $pdo): ?string
    {
        $statement = $pdo->query(
            // Учёт = 1 здесь не украшение: сторож ветки оплаты считается по строкам учёта, и группа,
            // выбранная без этого отбора, сторожа бы не накормила — проверка падала бы на верном коде.
            'SELECT z.Инструмент FROM Занятость z'
            . ' JOIN Музыканты m'
            . '  ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE z.Оплата > 0 AND d.НормаОплаты > 0 AND m.Учёт = 1'
            . ' GROUP BY z.Инструмент ORDER BY COUNT(*) DESC, z.Инструмент LIMIT 1'
        );
        $row = $statement->fetch();

        return is_array($row) ? (string) $row['Инструмент'] : null;
    }

    /** Группа с наибольшим числом строк занятости — основной инструмент сверки. */
    private static function largestInstrument(PDO $pdo): ?string
    {
        $statement = $pdo->query(
            'SELECT Инструмент FROM Занятость GROUP BY Инструмент ORDER BY COUNT(*) DESC, Инструмент LIMIT 1'
        );
        $row = $statement->fetch();

        return is_array($row) ? (string) $row['Инструмент'] : null;
    }

    /**
     * Все музыканты группы с Учёт = 1 — тот состав, что обязан быть в таблице целиком.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function accountingMusicians(PDO $pdo, string $instrument): array
    {
        $statement = $pdo->prepare(
            'SELECT Фамилия, Имя FROM Музыканты WHERE Инструмент = ? AND Учёт = 1 ORDER BY Фамилия, Имя'
        );
        $statement->execute([$instrument]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $musicians = [];
        foreach ($rows as $row) {
            $musicians[] = [(string) $row['Фамилия'], (string) $row['Имя']];
        }

        return $musicians;
    }

    /**
     * Сырые строки занятости: то, что лежит в таблицах, без единой формулы. Склейка та же, что
     * в StatsRepository, и по той же причине, что в DayChecks и PeriodChecks: если в проверке
     * и в коде JOIN разойдутся, оба вернут согласованную чушь. Отбор по Учёт = 1 — как в запросе.
     *
     * `null` в границах значит «без границ»: так берётся третий уровень, у которого нет
     * календарных границ, — тогда годы в ожидании получаются из самих данных, а не из ответа
     * репозитория.
     *
     * @return list<array<string, mixed>>
     */
    private static function rawRows(PDO $pdo, string $instrument, ?string $from, ?string $to): array
    {
        $sql = 'SELECT z.Дата AS Дата, z.Фамилия AS Фамилия, z.Имя AS Имя, m.Учёт AS Учёт,'
            . ' z.Статус AS Статус, z.Время AS Время, z.Оплата AS Оплата, d.НормаОплаты AS НормаОплаты'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE z.Инструмент = ? AND m.Учёт = 1';
        $params = [$instrument];

        if ($from !== null && $to !== null) {
            $sql .= ' AND z.Дата BETWEEN ? AND ?';
            $params[] = $from;
            $params[] = $to;
        }

        $sql .= ' ORDER BY z.Дата, z.Фамилия, z.Имя';

        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }

    /**
     * Даты всех строк занятости группы — без отбора по учёту, потому что «группа работала» это
     * свойство группы, а не человека. Из них собирается список периодов.
     *
     * @return list<string>
     */
    private static function rawDates(PDO $pdo, string $instrument, ?string $from, ?string $to): array
    {
        $sql = 'SELECT z.Дата AS Дата FROM Занятость z WHERE z.Инструмент = ?';
        $params = [$instrument];

        if ($from !== null && $to !== null) {
            $sql .= ' AND z.Дата BETWEEN ? AND ?';
            $params[] = $from;
            $params[] = $to;
        }

        $sql .= ' ORDER BY z.Дата';

        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $dates = [];
        foreach ($rows as $row) {
            $dates[] = (string) $row['Дата'];
        }

        return $dates;
    }

    /**
     * Число дней с корректировками у группы (таблица `ДниКорректировок`) — по нему видно,
     * показывать ли столбец.
     */
    private static function correctionDays(PDO $pdo, string $instrument): int
    {
        $value = self::scalar($pdo, 'SELECT COUNT(*) FROM ДниКорректировок WHERE Инструмент = ?', [$instrument]);

        return $value === null ? 0 : (int) $value;
    }

    /**
     * Суммы корректировок по музыкантам за показанный период. Фильтр по датам здесь не украшение:
     * в v2 суммы брались по всем годам сразу, и это записано расхождением (§6; §13, п. 6).
     *
     * @return array<string, float>
     */
    private static function correctionRows(
        PDO $pdo,
        string $instrument,
        string $from,
        string $to
    ): array {
        $statement = $pdo->prepare(
            'SELECT Фамилия, Имя, SUM(Баллы) AS Баллы FROM Корректировка'
            . ' WHERE Инструмент = ? AND Дата BETWEEN ? AND ? GROUP BY Фамилия, Имя'
        );
        $statement->execute([$instrument, $from, $to]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $corrections = [];
        foreach ($rows as $row) {
            $corrections[self::keyOf((string) $row['Фамилия'], (string) $row['Имя'])] = (float) $row['Баллы'];
        }

        return $corrections;
    }

    /**
     * Одно значение из базы или NULL, если строк нет. Для границ учётного периода и подбора дат.
     *
     * @param list<mixed> $params
     */
    private static function scalar(PDO $pdo, string $query, array $params): ?string
    {
        $statement = $pdo->prepare($query);
        $statement->execute($params);
        $value = $statement->fetchColumn();

        return $value === null || $value === false ? null : (string) $value;
    }

    // ─── Уровни и ключи периодов ─────────────────────────────────────────────────

    /**
     * Границы уровня по дате: месяц для первого, год для второго, ничего для третьего.
     * Считается здесь заново, чтобы неверные границы в запросе были видны как расхождение.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function levelBounds(int $level, string $date): ?array
    {
        $day = new DateTimeImmutable($date);

        if ($level === StatsRepository::LEVEL_DAYS) {
            return [$day->format('Y-m-01'), $day->format('Y-m-t')];
        }

        if ($level === StatsRepository::LEVEL_MONTHS) {
            return [$day->format('Y-01-01'), $day->format('Y-12-31')];
        }

        return null;
    }

    /** Ключ периода по дате строки: сама дата, первое число месяца или первое января. */
    private static function periodKeyOf(string $date, int $level): string
    {
        $day = new DateTimeImmutable($date);

        if ($level === StatsRepository::LEVEL_DAYS) {
            return $day->format('Y-m-d');
        }

        return $level === StatsRepository::LEVEL_MONTHS ? $day->format('Y-m-01') : $day->format('Y-01-01');
    }

    /** Последний день периода: у дня он сам, у месяца — конец месяца, у года — 31 декабря. */
    private static function periodEndOf(string $start, int $level): string
    {
        $day = new DateTimeImmutable($start);

        if ($level === StatsRepository::LEVEL_DAYS) {
            return $start;
        }

        return $level === StatsRepository::LEVEL_MONTHS ? $day->format('Y-m-t') : $day->format('Y-12-31');
    }

    /**
     * Подпись столбца: число дня без ведущего нуля, короткое имя месяца или год. Имена месяцев
     * продублированы в константе класса, а не взяты из репозитория.
     */
    private static function periodLabelOf(string $start, int $level): string
    {
        $day = new DateTimeImmutable($start);

        if ($level === StatsRepository::LEVEL_DAYS) {
            return $day->format('j');
        }

        if ($level === StatsRepository::LEVEL_MONTHS) {
            // Запасного значения здесь нет, а в репозитории есть: там месяц — обычное число,
            // а тут PHPStan доказал, что он всегда 1..12, и `??` оказалось бы мёртвым кодом.
            $month = (int) $day->format('n');

            return self::MONTH_LABELS[$month];
        }

        return $day->format('Y');
    }

    /** Уровень словами — только для названий случаев в отчёте. */
    private static function levelName(int $level): string
    {
        if ($level === StatsRepository::LEVEL_DAYS) {
            return 'дни';
        }

        return $level === StatsRepository::LEVEL_MONTHS ? 'месяцы' : 'годы';
    }

    // ─── Служебное ───────────────────────────────────────────────────────────────

    /**
     * Есть ли среди строк строка, где оплата и норма непусты, — то есть та, на которой ветка
     * «Оплата / НормаОплаты» работает по-настоящему. Ноль оплаты не годится: деление даёт ноль,
     * и `Н` остаётся временем. Оплата без нормы — тем более: деления нет вовсе.
     *
     * @param list<array<string, mixed>> $raw
     */
    private static function hasPaidRow(array $raw): bool
    {
        foreach ($raw as $row) {
            $payment = self::numberOrNull($row['Оплата']);
            $norm = self::numberOrNull($row['НормаОплаты']);

            if ($payment !== null && $payment > 0.0 && $norm !== null && $norm > 0.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Строка сырых данных как строка формулы: те же имена ключей, что ждёт PointsFormula.
     *
     * @param array<string, mixed> $row
     * @return array{worked: int, payment: int|float|null, norm: int|float|null, accounting: int, status: string}
     */
    private static function formulaRow(array $row): array
    {
        return [
            'worked' => (int) $row['Время'],
            'payment' => self::numberOrNull($row['Оплата']),
            'norm' => self::numberOrNull($row['НормаОплаты']),
            'accounting' => (int) $row['Учёт'],
            'status' => (string) $row['Статус'],
        ];
    }

    /** Ключ строки — фамилия и имя: различаются нулевым байтом, чтобы не слепить «Иванов А.» и «Иванов А». */
    private static function keyOf(string $surname, string $name): string
    {
        return $surname . "\x00" . $name;
    }

    /** Фамилия, затем имя — тот же порядок, что задаёт запрос. */
    private static function compareWho(string $surnameA, string $nameA, string $surnameB, string $nameB): int
    {
        $bySurname = strcmp($surnameA, $surnameB);

        return $bySurname !== 0 ? $bySurname : strcmp($nameA, $nameB);
    }

    /** Значение из базы как число. NULL остаётся NULL: «нормы нет» и «норма ноль» — разные состояния. */
    private static function numberOrNull(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    /**
     * Список словом — для сообщения о расхождении столбцов. Длинный список досказывается
     * многоточием: он не должен вытеснить собой остальные расхождения.
     *
     * @param list<string> $items
     */
    private static function listText(array $items): string
    {
        return count($items) > 12
            ? implode(',', array_slice($items, 0, 12)) . '… (всего ' . count($items) . ')'
            : implode(',', $items);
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
