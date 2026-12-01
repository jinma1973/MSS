<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Points\PointsFormula;
use App\Infrastructure\Database\PeriodRepository;
use App\Tests\Support\CheckRunner;
use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * Проверки суммы за период: шаг 3 плана (sql-layer/11), записка §2 и §6.
 *
 * Смысл — тот же, что у DayChecks. Формула доказана сама по себе (PointsChecks), день доказан
 * на настоящих днях (DayChecks). Здесь проверяется третья склейка: как из строк многих дней
 * складывается сумма за период и как считаются счётчики режима «дни и часы работы». Ошибка тут
 * не видна ни на формуле, ни на одном дне: перепутанное окно среднего (по периоду вместо дня),
 * потерянная строка, не тот JOIN — всё это проявляется только на длинном промежутке.
 *
 * Ожидания считаются на PHP тем же PointsFormula, что уже доказан равным старой системе на всей
 * базе (architecture.md §6). Среднее берётся по дню — ровно так, как его берёт запрос
 * (PointsSql::averageOver с PARTITION BY z.Дата): баллы дня считаются от среднего этого дня, а
 * сумма за месяц — сумма таких дневных баллов. Если в запросе окно случайно станет периодическим,
 * баллы разойдутся, и эта проверка это покажет.
 *
 * Область сверки. Сплошной проход по всем дням здесь не делается: сумма за период — это уже
 * агрегат, и на каждый случай хватает одного запроса. Поэтому берётся несколько настоящих
 * промежутков (весь учётный период, поздний и ранний месяц, месяц с нормой, месяц со статусом
 * не «ОК»), а также крайние случаи: пустой период, обратный порядок дат, один день, музыкант
 * без учёта. Редкие случаи, не попавшие в эти промежутки, покрыты дневной сверкой DayChecks.
 *
 * Групп две: самая большая — на ней видно состав, порядок и упорядочивание по баллам, — и,
 * если оплаты в ней нет вовсе, ещё та, где есть строки с оплатой и нормой. Оплата на копии
 * встречается только в группе альтов (сказал заказчик), но выбирается группа по данным, а не по
 * названию: имя группы — не свойство формулы, и вписанное в проверку оно молча перестало бы
 * работать на других данных. Что такая строка в сверенных периодах действительно была, проверяется
 * отдельно — иначе пропуск ветки с оплатой остался бы безмолвным.
 *
 * Допуск на баллы (TOLERANCE). Сумма — это сумма дневных баллов, а среднее дня обе половины
 * округляют до AVERAGE_PRECISION знаков, и у запроса и у PHP это округление может разойтись на
 * младший разряд (почему — написано у константы в PointsFormula). Один такой разряд даёт в баллах
 * около 10⁻⁸ на день; на всём учётном периоде в две с лишним тысячи дней это меньше 10⁻⁴, что на
 * четыре порядка мельче показываемых трёх знаков. Отсюда допуск 10⁻³: он заведомо перекрывает
 * накопление округления и при этом не скрывает ни одной настоящей ошибки — не та колонка, не тот
 * JOIN или периодическое окно разойдутся куда крупнее.
 *
 * Без базы проверки помечаются пропущенными, как и у дня: страница /_tests должна открываться
 * и там, где копии нет.
 */
final class PeriodChecks
{
    /** Допуск на баллы при сверке сумм — почему такой, написано в заголовке класса. */
    private const TOLERANCE = 1e-3;

    /** Сколько примеров расхождений показывать — остальное только портит отчёт. */
    private const SHOWN_PROBLEMS = 5;

    /**
     * Значения статуса из определения колонки `Занятость.Статус` (тип `set`). Те же два, что
     * в PeriodRepository: проверка обязана повторять счётчики v2 независимо от кода, поэтому
     * строки продублированы, а не взяты из класса.
     */
    private const STATUS_SICK = 'На больничном';
    private const STATUS_VACATION = 'В отпуске';

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        $runner->group('Сумма за период: разбор случаев');

        if ($pdo === null) {
            $runner->skip(
                'Сумма за период',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        try {
            $instruments = self::checkInstruments($pdo);
        } catch (Throwable $e) {
            $runner->fail('Сумма за период', 'запрос не выполнен: ' . $e->getMessage());

            return;
        }

        if ($instruments === []) {
            $runner->skip('Сумма за период', 'в таблице Занятость нет строк — сверять нечего');

            return;
        }

        $repository = new PeriodRepository($pdo);

        try {
            self::cases($runner, $pdo, $repository, $instruments);
        } catch (Throwable $e) {
            $runner->fail('Сумма за период', 'запрос не выполнен: ' . $e->getMessage());
        }

        $runner->group('Сумма за период: крайние случаи');

        try {
            self::edgeCases($runner, $pdo, $repository, $instruments[0]);
        } catch (Throwable $e) {
            $runner->fail('Крайние случаи', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    // ─── Разбор случаев ──────────────────────────────────────────────────────────

    /**
     * Несколько настоящих промежутков. Каждый случай — по две проверки: таблица баллов и режим
     * «дни и часы работы». Промежутки задаются по данным (самый поздний месяц, месяц с нормой и
     * так далее), поэтому подпись случая называет и группу, и границы, и число строк в ответе.
     *
     * Последняя проверка — не сверка чисел, а сторож: она падает, если ни в одном сверенном
     * периоде не нашлось строки, где и оплата, и норма непусты. Именно такая строка — единственное
     * место, где в формуле работает деление «Оплата / НормаОплаты»: при нулевой оплате `Н = Время`,
     * и подмена оплаты на время прошла бы незамеченной. Молча пропущенная ветка — это как раз то,
     * чего в отчёте не видно, а цена у неё высокая (решения 27–29).
     *
     * @param list<string> $instruments
     */
    private static function cases(
        CheckRunner $runner,
        PDO $pdo,
        PeriodRepository $repository,
        array $instruments
    ): void {
        $sawPayment = false;

        foreach ($instruments as $instrument) {
            foreach (self::periods($pdo, $instrument) as $label => $bounds) {
                [$from, $to] = $bounds;
                $raw = self::rawRows($pdo, $instrument, $from, $to);

                if (self::hasPaidRow($raw)) {
                    $sawPayment = true;
                }

                // Баллы за период.
                $points = $repository->pointsByMusician($instrument, $from, $to);
                $problems = self::comparePoints($pdo, $raw, $points, $instrument);
                $name = 'баллы за ' . $label . ' (' . $instrument . ') — ' . $from . '..' . $to
                    . ': ' . count($points) . ' музыкантов';

                if ($problems === []) {
                    $runner->assertTrue(true, $name . ' — совпало с формулой');
                } else {
                    $runner->fail($name, implode('; ', array_slice($problems, 0, self::SHOWN_PROBLEMS)));
                }

                // Дни и часы за период.
                $details = $repository->daysAndHours($instrument, $from, $to);
                $problems = self::compareDetails($raw, $details, $from, $to);
                $name = 'дни и часы за ' . $label . ' (' . $instrument . ') — ' . $from . '..' . $to
                    . ': ' . count($details['musicians']) . ' музыкантов';

                if ($problems === []) {
                    $runner->assertTrue(true, $name . ' — совпало со счётчиками v2');
                } else {
                    $runner->fail($name, implode('; ', array_slice($problems, 0, self::SHOWN_PROBLEMS)));
                }
            }
        }

        $runner->assertTrue(
            $sawPayment,
            'ветка оплаты проверена: в сверенных периодах есть строка с оплатой и нормой'
        );
    }

    /**
     * Промежутки для разбора случаев. Ключ — название случая, значение — пара дат включительно.
     *
     * «Весь учётный период» — самый ценный случай: на нём одном видно, осталось ли окно среднего
     * дневным на длинном промежутке. Месяцы добавлены потому, что они короткие и в них видно
     * каждый день, а также потому, что месяц с нормой оплаты и месяц со статусом не «ОК» задевают
     * ветки формулы с оплатой и со статусом.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function periods(PDO $pdo, string $instrument): array
    {
        $periods = [];

        $min = self::scalar($pdo, 'SELECT MIN(Дата) FROM Занятость WHERE Инструмент = ?', [$instrument]);
        $max = self::scalar($pdo, 'SELECT MAX(Дата) FROM Занятость WHERE Инструмент = ?', [$instrument]);

        if ($min !== null && $max !== null) {
            $periods['весь учётный период'] = [$min, $max];
            $periods['самый поздний месяц'] = self::monthBounds($max);
            $periods['самый ранний месяц'] = self::monthBounds($min);
        }

        $normDay = self::scalar(
            $pdo,
            'SELECT MAX(d.Дата) FROM Дни d WHERE d.Инструмент = ? AND d.НормаОплаты > 0',
            [$instrument]
        );
        if ($normDay !== null) {
            $periods['месяц с нормой оплаты'] = self::monthBounds($normDay);
        }

        $otherStatusDay = self::scalar(
            $pdo,
            'SELECT MAX(Дата) FROM Занятость WHERE Инструмент = ? AND Статус <> ?',
            [$instrument, PointsFormula::WORKING_STATUS]
        );
        if ($otherStatusDay !== null) {
            $periods['месяц со статусом не «ОК»'] = self::monthBounds($otherStatusDay);
        }

        return $periods;
    }

    // ─── Крайние случаи ──────────────────────────────────────────────────────────

    /**
     * Случаи, которые не выбираются по данным, а задаются руками: пустой период, обратный порядок
     * дат, один день и музыкант без учёта. Здесь проверяются обещания, а не числа: пустой период
     * обязан вернуть всех музыкантов с Учёт = 1 и нулями (пропавший человек — это сбой, а не «не
     * работал»), обратный порядок — ноль дней и ни одной строки, а музыкант без учёта — не попасть
     * в таблицу баллов.
     */
    private static function edgeCases(
        CheckRunner $runner,
        PDO $pdo,
        PeriodRepository $repository,
        string $instrument
    ): void {
        // Пустой период: заведомо раньше всех данных группы.
        $expectedMusicians = count(self::accountingMusicians($pdo, $instrument));
        $empty = $repository->pointsByMusician($instrument, '1900-01-01', '1900-01-02');

        $problems = [];
        if (count($empty) !== $expectedMusicians) {
            $problems[] = 'музыкантов ' . count($empty) . ', ожидалось ' . $expectedMusicians;
        }
        foreach ($empty as $row) {
            $who = self::human(self::keyOf($row['Фамилия'], $row['Имя']));
            if ($row['Баллы'] !== 0.0) {
                $problems[] = $who . ': баллы ' . self::text($row['Баллы']) . ' вместо 0';
            }
            if ($row['РабочихСтрок'] !== 0) {
                $problems[] = $who . ': рабочих строк ' . $row['РабочихСтрок'] . ' вместо 0';
            }
        }

        $name = 'пустой период: ' . $expectedMusicians . ' музыкантов с нулями';
        if ($problems === []) {
            $runner->assertTrue(true, $name);
        } else {
            $runner->fail($name, implode('; ', array_slice($problems, 0, self::SHOWN_PROBLEMS)));
        }

        $emptyDetails = $repository->daysAndHours($instrument, '1900-01-01', '1900-01-02');
        $runner->assertSame([], $emptyDetails['musicians'], 'пустой период: в «днях и часах» строк нет');

        $min = self::scalar($pdo, 'SELECT MIN(Дата) FROM Занятость WHERE Инструмент = ?', [$instrument]);
        $max = self::scalar($pdo, 'SELECT MAX(Дата) FROM Занятость WHERE Инструмент = ?', [$instrument]);

        if ($min === null || $max === null) {
            $runner->skip('обратный период', 'в таблице Занятость нет строк — случай не проверен');

            return;
        }

        // Обратный порядок дат: календарных дней ноль, строк нет.
        $reversed = $repository->daysAndHours($instrument, $max, $min);
        $runner->assertSame(
            0,
            $reversed['calendarDays'],
            'обратный период ' . $max . '..' . $min . ': календарных дней ноль'
        );
        $runner->assertSame([], $reversed['musicians'], 'обратный период: строк нет');

        // Один день: календарных дней ровно один, а не ноль и не два.
        $single = $repository->daysAndHours($instrument, $max, $max);
        $runner->assertSame(1, $single['calendarDays'], 'один день ' . $max . ': календарных дней ровно один');

        // Музыкант без учёта в таблицу баллов не попадает.
        $nonAccounting = self::nonAccountingMusicians($pdo, $instrument);

        if ($nonAccounting === []) {
            $runner->skip(
                'музыканты без учёта',
                'в группе нет музыкантов с Учёт <> 1 — случай не проверен'
            );

            return;
        }

        $present = [];
        foreach ($repository->pointsByMusician($instrument, $min, $max) as $row) {
            $present[self::keyOf($row['Фамилия'], $row['Имя'])] = true;
        }

        $leaked = [];
        foreach ($nonAccounting as $musician) {
            if (isset($present[self::keyOf($musician[0], $musician[1])])) {
                $leaked[] = $musician[0] . ' ' . $musician[1];
            }
        }

        $runner->assertSame(
            [],
            $leaked,
            'музыканты без учёта в таблицу баллов не попадают (проверено ' . count($nonAccounting) . ')'
        );
    }

    // ─── Сверка баллов за период ─────────────────────────────────────────────────

    /**
     * Таблица баллов против формулы на PHP.
     *
     * Сверяется три вещи: состав и порядок строк, баллы и число рабочих строк.
     *
     *   - состав — все музыканты группы с Учёт = 1, включая тех, у кого за период нет ни одной
     *     строки занятости (записка §6). Пропавший или лишний человек — расхождение;
     *   - порядок — по убыванию баллов, при равенстве по фамилии, затем по имени. Это порядок v2.
     *     Сравнение баллов при этом идёт с допуском, иначе две почти равные суммы могли бы
     *     поменяться местами из-за младшего разряда округления, и проверка ругалась бы зря;
     *   - баллы — сумма дневных баллов по формуле, с допуском TOLERANCE (почему — см. заголовок);
     *   - рабочие строки — точное число строк со статусом «ОК». Ноль значит «не работал», и это
     *     то, по чему клетка помечается фиолетовым; округлять или допускать тут нечего.
     *
     * @param list<array<string, mixed>> $raw
     * @param list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}> $actual
     * @return list<string>
     */
    private static function comparePoints(PDO $pdo, array $raw, array $actual, string $instrument): array
    {
        $problems = [];
        $expected = self::expectedPoints($pdo, $raw, $instrument);

        $actualByKey = [];
        foreach ($actual as $row) {
            $actualByKey[self::keyOf($row['Фамилия'], $row['Имя'])] = $row;
        }

        foreach ($expected as $key => $want) {
            if (!isset($actualByKey[$key])) {
                $problems[] = 'нет музыканта ' . self::human($key);

                continue;
            }

            $row = $actualByKey[$key];
            if (abs($row['Баллы'] - $want['points']) > self::TOLERANCE) {
                $problems[] = self::human($key) . ': баллы — ожидалось ' . self::text($want['points'])
                    . ', получено ' . self::text($row['Баллы']);
            }
            if ($row['РабочихСтрок'] !== $want['working']) {
                $problems[] = self::human($key) . ': рабочих строк — ожидалось ' . $want['working']
                    . ', получено ' . $row['РабочихСтрок'];
            }
        }

        foreach ($actualByKey as $key => $row) {
            if (!isset($expected[$key])) {
                $problems[] = 'лишний музыкант ' . self::human($key);
            }
        }

        if (count($actual) !== count($expected)) {
            $problems[] = 'строк ' . count($actual) . ', ожидалось ' . count($expected);
        }

        $order = self::pointsOrderProblems($actual);
        if ($order !== null) {
            $problems[] = $order;
        }

        return $problems;
    }

    /**
     * Баллы за период по формуле, посчитанные на PHP: ожидание для сверки.
     *
     * Среднее считается по дню — так же, как в запросе (PARTITION BY z.Дата), и это главное, что
     * здесь проверяется. Строки берутся только с Учёт = 1 (запрос их тоже отбирает), поэтому
     * среднее дня совпадает с запросом по построению. Музыканты без строк получают ноль и ноль
     * рабочих строк — их в ответе всё равно надо показать.
     *
     * @param list<array<string, mixed>> $raw
     * @return array<string, array{points: float, working: int}>
     */
    private static function expectedPoints(PDO $pdo, array $raw, string $instrument): array
    {
        $expected = [];
        foreach (self::accountingMusicians($pdo, $instrument) as $musician) {
            $expected[self::keyOf($musician[0], $musician[1])] = ['points' => 0.0, 'working' => 0];
        }

        $rowsByDate = [];
        foreach ($raw as $row) {
            $rowsByDate[(string) $row['Дата']][] = self::formulaRow($row);
        }

        $averageByDate = [];
        foreach ($rowsByDate as $date => $rows) {
            $averageByDate[$date] = PointsFormula::averageUnpaidMinutes($rows);
        }

        foreach ($raw as $row) {
            $key = self::keyOf((string) $row['Фамилия'], (string) $row['Имя']);
            if (!isset($expected[$key])) {
                continue;
            }

            $formula = self::formulaRow($row);
            $counted = PointsFormula::counted($formula['accounting'], $formula['status']);
            $unpaid = PointsFormula::unpaidMinutes($formula['worked'], $formula['payment'], $formula['norm']);
            $points = PointsFormula::points($unpaid, $averageByDate[(string) $row['Дата']], $counted);

            $expected[$key]['points'] += $points;

            if ($formula['status'] === PointsFormula::WORKING_STATUS) {
                $expected[$key]['working']++;
            }
        }

        return $expected;
    }

    // ─── Сверка режима «дни и часы работы» ───────────────────────────────────────

    /**
     * «Дни и часы работы» против счётчиков v2 (classSummaryTable2.php). Здесь нет формулы вовсе:
     * это счётчики строк, и они повторяются один в один.
     *
     * Состав строк — только музыканты с Учёт = 1, у кого за период есть хотя бы одна строка
     * занятости (в v2 — DISTINCT по Периоду). Это намеренное отличие от таблицы баллов: там
     * человек без строк показан нулём с пометкой, здесь его считать нечего.
     *
     * Итог по группе — число разных дат, в которые группа работала; нерабочие дни — календарные
     * минус рабочие. Обе величины приходят из того же ответа.
     *
     * @param list<array<string, mixed>> $raw
     * @param array{calendarDays: int, group: array{РабочихДат: int, НерабочихДат: int}, musicians: list<array<string, mixed>>} $actual
     * @return list<string>
     */
    private static function compareDetails(array $raw, array $actual, string $from, string $to): array
    {
        $problems = [];
        $expected = self::expectedDetails($raw, $from, $to);

        self::sameCount($problems, 'календарных дней', $expected['calendarDays'], $actual['calendarDays']);
        self::sameCount(
            $problems,
            'рабочих дат группы',
            $expected['group']['РабочихДат'],
            $actual['group']['РабочихДат']
        );
        self::sameCount(
            $problems,
            'нерабочих дат группы',
            $expected['group']['НерабочихДат'],
            $actual['group']['НерабочихДат']
        );

        $actualByKey = [];
        foreach ($actual['musicians'] as $row) {
            $actualByKey[self::keyOf((string) $row['Фамилия'], (string) $row['Имя'])] = $row;
        }

        foreach ($expected['musicians'] as $key => $want) {
            if (!isset($actualByKey[$key])) {
                $problems[] = 'нет музыканта ' . self::human($key);

                continue;
            }

            $row = $actualByKey[$key];
            self::sameNumber($problems, self::human($key), 'рабочее время', (float) $want['Время'], (float) $row['Время']);
            self::sameNumber($problems, self::human($key), 'рабочие дни', (float) $want['РабочиеДни'], (float) $row['РабочиеДни']);
            self::sameNumber($problems, self::human($key), 'нерабочие дни', (float) $want['НерабочиеДни'], (float) $row['НерабочиеДни']);
            self::sameNumber($problems, self::human($key), 'больничные дни', (float) $want['БольничныеДни'], (float) $row['БольничныеДни']);
            self::sameNumber($problems, self::human($key), 'отпускные дни', (float) $want['ОтпускныеДни'], (float) $row['ОтпускныеДни']);
        }

        foreach ($actualByKey as $key => $row) {
            if (!isset($expected['musicians'][$key])) {
                $problems[] = 'лишний музыкант ' . self::human($key);
            }
        }

        if (count($actual['musicians']) !== count($expected['musicians'])) {
            $problems[] = 'строк ' . count($actual['musicians']) . ', ожидалось ' . count($expected['musicians']);
        }

        $order = self::detailsOrderProblems($actual['musicians']);
        if ($order !== null) {
            $problems[] = $order;
        }

        return $problems;
    }

    /**
     * Счётчики v2 по сырым строкам периода, посчитанные на PHP: ожидание для сверки.
     *
     * Рабочие дни — строки, где Время > 0 и статус «ОК». Рабочее время — сумма Время по всем
     * строкам (у больничных и отпускных Время нулевое, поэтому на число это не влияет, но мы
     * повторяем v2, а не сокращаем). Нерабочие дни — календарные минус рабочие. Рабочие часы
     * группы — число разных дат в строках.
     *
     * @param list<array<string, mixed>> $raw
     * @return array{calendarDays: int, group: array{РабочихДат: int, НерабочихДат: int}, musicians: array<string, array{Фамилия: string, Имя: string, Время: int, РабочиеДни: int, НерабочиеДни: int, БольничныеДни: int, ОтпускныеДни: int}>}
     */
    private static function expectedDetails(array $raw, string $from, string $to): array
    {
        $musicians = [];
        $dates = [];

        foreach ($raw as $row) {
            $key = self::keyOf((string) $row['Фамилия'], (string) $row['Имя']);
            if (!isset($musicians[$key])) {
                $musicians[$key] = [
                    'Фамилия' => (string) $row['Фамилия'],
                    'Имя' => (string) $row['Имя'],
                    'Время' => 0,
                    'РабочиеДни' => 0,
                    'НерабочиеДни' => 0,
                    'БольничныеДни' => 0,
                    'ОтпускныеДни' => 0,
                ];
            }

            $worked = (int) $row['Время'];
            $status = (string) $row['Статус'];

            $musicians[$key]['Время'] += $worked;
            if ($worked > 0 && $status === PointsFormula::WORKING_STATUS) {
                $musicians[$key]['РабочиеДни']++;
            }
            if ($status === self::STATUS_SICK) {
                $musicians[$key]['БольничныеДни']++;
            }
            if ($status === self::STATUS_VACATION) {
                $musicians[$key]['ОтпускныеДни']++;
            }

            $dates[(string) $row['Дата']] = true;
        }

        $calendarDays = self::calendarDays($from, $to);
        foreach ($musicians as $key => $musician) {
            $musicians[$key]['НерабочиеДни'] = $calendarDays - $musician['РабочиеДни'];
        }

        return [
            'calendarDays' => $calendarDays,
            'group' => [
                'РабочихДат' => count($dates),
                'НерабочихДат' => $calendarDays - count($dates),
            ],
            'musicians' => $musicians,
        ];
    }

    // ─── Порядок строк ───────────────────────────────────────────────────────────

    /**
     * Проверка порядка списка баллов: по убыванию баллов, при равенстве — по фамилии, затем имени.
     * Первое нарушение словами, потому что порядок — это одно свойство, а не список расхождений.
     *
     * Баллы сравниваются с тем же допуском, что и сами значения: иначе две почти равные суммы,
     * разошедшиеся в младшем разряде округления, выглядели бы как нарушение порядка.
     *
     * @param list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}> $rows
     */
    private static function pointsOrderProblems(array $rows): ?string
    {
        for ($i = 1; $i < count($rows); $i++) {
            $previous = $rows[$i - 1];
            $current = $rows[$i];

            if ($previous['Баллы'] < $current['Баллы'] - self::TOLERANCE) {
                return 'порядок: ' . self::human(self::keyOf($previous['Фамилия'], $previous['Имя']))
                    . ' (' . self::text($previous['Баллы']) . ') стоит выше '
                    . self::human(self::keyOf($current['Фамилия'], $current['Имя']))
                    . ' (' . self::text($current['Баллы']) . ')';
            }

            if (abs($previous['Баллы'] - $current['Баллы']) <= self::TOLERANCE
                && self::compareWho($previous['Фамилия'], $previous['Имя'], $current['Фамилия'], $current['Имя']) > 0
            ) {
                return 'порядок при равных баллах: '
                    . self::human(self::keyOf($previous['Фамилия'], $previous['Имя'])) . ' стоит выше '
                    . self::human(self::keyOf($current['Фамилия'], $current['Имя']));
            }
        }

        return null;
    }

    /**
     * Проверка порядка строк «дней и часов»: по фамилии, затем имени — как задаёт запрос.
     * Отдельно от баллов, потому что строки здесь другого вида: ни баллов, ни рабочих строк.
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function detailsOrderProblems(array $rows): ?string
    {
        for ($i = 1; $i < count($rows); $i++) {
            $surnameA = (string) $rows[$i - 1]['Фамилия'];
            $nameA = (string) $rows[$i - 1]['Имя'];
            $surnameB = (string) $rows[$i]['Фамилия'];
            $nameB = (string) $rows[$i]['Имя'];

            if (self::compareWho($surnameA, $nameA, $surnameB, $nameB) > 0) {
                return 'порядок: ' . $surnameA . ' ' . $nameA . ' стоит выше ' . $surnameB . ' ' . $nameB;
            }
        }

        return null;
    }

    // ─── Данные из базы ──────────────────────────────────────────────────────────

    /**
     * Группы для сверки суммы за период. Всегда самая большая — на ней видно и состав, и порядок,
     * и упорядочивание по баллам. И, если оплата в ней не встречается вовсе, ещё одна группа, где
     * есть строки с оплатой и нормой: без неё ветка «Оплата / НормаОплаты» в сумме за период не
     * проверяется ничем — Н = Время там и так, и подмена оплаты на время прошла бы незамеченной.
     *
     * Обе группы ищутся по данным. Оплата на копии встречается только у альтов (сказал заказчик),
     * и соблазн вписать это имя в проверку велик, но имя группы — не свойство формулы.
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
     * Группа, у которой больше всего строк с оплатой и нормой. Именно «больше всего», а не «первая
     * попавшаяся»: на одной такой строке ветка оплаты проверяется вяло, а на целом месяце — как
     * надо.
     *
     * Норма без оплаты не годится: при нулевой оплате деление даёт ноль, `Н` остаётся временем,
     * и от ветки без оплаты такой случай не отличается. Оплата без нормы — тем более: там деления
     * нет вовсе (деление на NULL).
     */
    private static function instrumentWithMostPaidRows(PDO $pdo): ?string
    {
        $statement = $pdo->query(
            'SELECT z.Инструмент FROM Занятость z'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE z.Оплата > 0 AND d.НормаОплаты > 0'
            . ' GROUP BY z.Инструмент ORDER BY COUNT(*) DESC, z.Инструмент LIMIT 1'
        );
        $row = $statement->fetch();

        return is_array($row) ? (string) $row['Инструмент'] : null;
    }

    /**
     * Группа с наибольшим числом строк занятости — основной инструмент сверки: сумма за период
     * считается по группе, а не по всей базе (записка §6).
     */
    private static function largestInstrument(PDO $pdo): ?string
    {
        $statement = $pdo->query(
            'SELECT Инструмент FROM Занятость GROUP BY Инструмент ORDER BY COUNT(*) DESC, Инструмент LIMIT 1'
        );
        $row = $statement->fetch();

        return is_array($row) ? (string) $row['Инструмент'] : null;
    }

    /**
     * Все музыканты группы с Учёт = 1 — тот состав, что обязан быть в таблице баллов целиком.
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

        $result = [];
        foreach ($rows as $row) {
            $result[] = [(string) $row['Фамилия'], (string) $row['Имя']];
        }

        return $result;
    }

    /**
     * Музыканты группы с Учёт <> 1 — те, кого в таблице баллов быть не должно.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function nonAccountingMusicians(PDO $pdo, string $instrument): array
    {
        $statement = $pdo->prepare(
            'SELECT Фамилия, Имя FROM Музыканты WHERE Инструмент = ? AND Учёт <> 1 ORDER BY Фамилия, Имя'
        );
        $statement->execute([$instrument]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [(string) $row['Фамилия'], (string) $row['Имя']];
        }

        return $result;
    }

    /**
     * Сырые строки периода: то, что лежит в таблицах, без единой формулы. Склейка та же, что
     * в PeriodRepository, и по той же причине, что в DayChecks: если в проверке и в коде JOIN
     * разойдутся, оба вернут согласованную чушь. Отбор по Учёт = 1 — как в запросе.
     *
     * @return list<array<string, mixed>>
     */
    private static function rawRows(PDO $pdo, string $instrument, string $from, string $to): array
    {
        $statement = $pdo->prepare(
            'SELECT z.Дата AS Дата, z.Фамилия AS Фамилия, z.Имя AS Имя, m.Учёт AS Учёт,'
            . ' z.Статус AS Статус, z.Время AS Время, z.Оплата AS Оплата, d.НормаОплаты AS НормаОплаты'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE z.Инструмент = ? AND z.Дата BETWEEN ? AND ? AND m.Учёт = 1'
            . ' ORDER BY z.Дата, z.Фамилия, z.Имя'
        );
        $statement->execute([$instrument, $from, $to]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }

    /**
     * Одно значение из базы или NULL, если строк нет. Для границ периода и выбора случаев.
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

    // ─── Служебное ───────────────────────────────────────────────────────────────

    /**
     * Первый и последний день месяца, в который попадает дата. Нужны, чтобы взять настоящий
     * месяц данных, а не выдуманный: в коротком месяце видно каждый день, и по нему удобно
     * ловить расхождения.
     *
     * @return array{0: string, 1: string}
     */
    private static function monthBounds(string $date): array
    {
        $first = new DateTimeImmutable(substr($date, 0, 7) . '-01');

        return [$first->format('Y-m-d'), $first->format('Y-m-t')];
    }

    /**
     * Число календарных дней периода включительно. Считается независимо от PeriodRepository —
     * `%a + 1`, как в v2, — иначе проверка не поймала бы ошибку в самом счёте.
     */
    private static function calendarDays(string $from, string $to): int
    {
        if ($from > $to) {
            return 0;
        }

        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%a') + 1;
    }

    /**
     * Есть ли среди строк периода строка, где оплата и норма непусты, — то есть та, на которой
     * ветка «Оплата / НормаОплаты» работает по-настоящему. Ноль оплаты не годится: деление даёт
     * ноль, и `Н` остаётся временем. Оплата без нормы — тем более: деления нет вовсе.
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

    /** Ключ строки — фамилия и имя: различаются с нулевым байтом, чтобы не слепить «Иванов А.» и «Иванов А». */
    private static function keyOf(string $surname, string $name): string
    {
        return $surname . "\x00" . $name;
    }

    /** Ключ обратно в читаемый вид — для сообщений о расхождениях. */
    private static function human(string $key): string
    {
        return str_replace("\x00", ' ', $key);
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

    /** @param list<string> $problems */
    private static function sameCount(array &$problems, string $field, int $expected, int $actual): void
    {
        if ($expected !== $actual) {
            $problems[] = $field . ' — ожидалось ' . $expected . ', получено ' . $actual;
        }
    }

    /** @param list<string> $problems */
    private static function sameNumber(
        array &$problems,
        string $who,
        string $field,
        float $expected,
        float $actual
    ): void {
        if (abs($expected - $actual) > 0.0) {
            $problems[] = $who . ': ' . $field . ' — ожидалось ' . self::text($expected)
                . ', получено ' . self::text($actual);
        }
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
