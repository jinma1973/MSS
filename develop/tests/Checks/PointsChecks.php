<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Points\PointsFormula;
use App\Infrastructure\Database\PointsSql;
use App\Tests\Support\CheckRunner;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Проверки формулы баллов: архитектура §6, записка §1, шаг 1 плана.
 *
 * Главное здесь — согласие двух половин формулы: расчёт на PHP (PointsFormula)
 * и тот же расчёт в запросе (PointsSql) обязаны давать одно и то же. В v2 формула
 * была записана дважды, и расхождение между записями никто не ловил — именно поэтому
 * проверка вынесена в отдельный пункт плана.
 *
 * Проверки на PHP идут всегда. Проверки согласия требуют копии базы (vh42745_1)
 * и без неё помечаются пропущенными: страница должна открываться и на машине без базы.
 */
final class PointsChecks
{
    /**
     * Знаки после запятой у баллов на экране — умолчание настройки display.precision (§16).
     *
     * Число записано здесь значением, а не прочитано из настроек: проверка повторяет правило
     * показа своим счётом, а формуле оно уходит тем самым числом, которое настройка даёт экрану.
     */
    private const DISPLAY_PRECISION = 3;

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        $runner->group('Формула: неоплаченное время');
        self::unpaidMinutes($runner);

        $runner->group('Формула: ввод времени');
        self::workTime($runner);

        $runner->group('Формула: день целиком');
        self::day($runner);

        if ($pdo === null) {
            $runner->group('Согласие PHP и SQL');
            $runner->skip(
                'Согласие PHP и SQL',
                'нет соединения с базой: проверяется только там, где доступна копия vh42745_1'
            );

            return;
        }

        $runner->group('Согласие PHP и SQL: Н и оплата');
        try {
            self::sqlUnpaidMinutes($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Н и оплата в запросе', 'запрос не выполнен: ' . $e->getMessage());
        }

        $runner->group('Согласие PHP и SQL: среднее и баллы');
        try {
            self::sqlDay($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Среднее и баллы в запросе', 'запрос не выполнен: ' . $e->getMessage());
        }

        $runner->group('Согласие PHP и SQL: округление среднего');
        try {
            self::averageRounding($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Округление среднего в запросе', 'запрос не выполнен: ' . $e->getMessage());
        }

        $runner->group('Согласие PHP и SQL: округление баллов');
        try {
            self::pointsRounding($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Округление баллов', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    // ─── Формула на PHP ──────────────────────────────────────────────────────────

    private static function unpaidMinutes(CheckRunner $runner): void
    {
        foreach (self::unpaidCases() as $name => $case) {
            $runner->assertEqualsWithDelta(
                $case['expected'],
                PointsFormula::unpaidMinutes($case['worked'], $case['payment'], $case['norm']),
                1e-9,
                $name . ' — ' . $case['why']
            );
        }
    }

    private static function workTime(CheckRunner $runner): void
    {
        $runner->assertSame(450, PointsFormula::workedMinutes(7, 30), '7 ч 30 мин — 450 минут');
        $runner->assertSame(1440, PointsFormula::workedMinutes(24, 0), '24 ч — 1440 минут');
        $runner->assertSame(0, PointsFormula::workedMinutes(0, 0), '0 ч 0 мин — 0 минут');

        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn () => PointsFormula::workedMinutes(24, 5),
            '24 ч 5 мин отвергается: сутки кончаются полночью'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn () => PointsFormula::workedMinutes(7, 33),
            'минуты не по шагу настройки (5) отвергаются'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn () => PointsFormula::workedMinutes(-1, 0),
            'отрицательные часы отвергаются'
        );

        $runner->assertTrue(PointsFormula::isValidWorkTime(7, 35), '7 ч 35 мин принимается');
        $runner->assertTrue(!PointsFormula::isValidWorkTime(24, 5), '24 ч 5 мин не принимается');
    }

    private static function day(CheckRunner $runner): void
    {
        $rows = self::dayRows();
        $average = PointsFormula::averageUnpaidMinutes($rows);

        $runner->assertNotNull($average, 'среднее по участвующим строкам посчитано');

        if ($average === null) {
            return;
        }

        // Среднее посчитано вручную по участвующим строкам 480, 420, 600 и 1428 минут:
        // 2928 / 4 = 732. Без этой сверки неверное среднее проходит незаметно — сумма
        // баллов по дню остаётся нулём и при нулевом среднем.
        $runner->assertEqualsWithDelta(732.0, $average, 1e-6, 'среднее по участвующим строкам — 732 минуты');
        $runner->assertSame(
            round($average, 6),
            $average,
            'среднее уже округлено до шести знаков, а не только на выводе'
        );

        self::dayRowChecks($runner, $rows, $average, 'PHP');
    }

    /**
     * Сверка строк дня с формулой и проверка, что сумма баллов равна нулю.
     *
     * @param list<array{number: int, comment: string, worked: int, payment: int|float|null,
     *                   norm: int|float|null, accounting: int, status: string,
     *                   expectedUnpaid: float, expectedPoints: float|null}> $rows
     */
    private static function dayRowChecks(CheckRunner $runner, array $rows, float $average, string $source): void
    {
        $sum = 0.0;

        foreach ($rows as $row) {
            $label = $source . ', строка ' . $row['number'] . ' (' . $row['comment'] . ')';
            $counted = PointsFormula::counted($row['accounting'], $row['status']);
            $unpaid = PointsFormula::unpaidMinutes($row['worked'], $row['payment'], $row['norm']);
            $points = PointsFormula::points($unpaid, $average, $counted);

            $sum += $points;

            $runner->assertEqualsWithDelta($row['expectedUnpaid'], $unpaid, 1e-6, $label . ': Н');

            // Баллы вне среднего обязаны быть ровно нулём, хотя Н у такой строки своё.
            // Для участвующих в среднем сверять нечего: сумма по ним проверяется ниже.
            if ($row['expectedPoints'] !== null) {
                $runner->assertEqualsWithDelta(
                    $row['expectedPoints'],
                    $points,
                    1e-6,
                    $label . ': баллы вне среднего'
                );
            }
        }

        $runner->assertEqualsWithDelta(0.0, $sum, 1e-6, $source . ': сумма баллов дня равна нулю');
    }

    // ─── Формула в запросе ───────────────────────────────────────────────────────

    private static function sqlUnpaidMinutes(CheckRunner $runner, PDO $pdo): void
    {
        $unpaid = PointsSql::unpaidMinutes('worked', 'payment', 'norm');

        // Колонка «Оплата» считается уровнем выше: в одном списке выборки на алиас н
        // ссылаться нельзя.
        $sql = 'SELECT н, минуты, ' . PointsSql::paymentOnView('worked', 'н', 'norm') . ' AS оплата FROM ('
            . 'SELECT worked, norm, ' . $unpaid . ' AS н, '
            . PointsSql::minutesForDisplay($unpaid) . ' AS минуты '
            . 'FROM (SELECT ? AS worked, ? AS payment, ? AS norm) AS т'
            . ') AS б';

        foreach (self::unpaidCases() as $name => $case) {
            $row = self::oneRow($pdo, $sql, [$case['worked'], $case['payment'], $case['norm']]);

            if ($row === null) {
                $runner->fail('Н в запросе: ' . $name, 'запрос не вернул строку');
                continue;
            }

            $expected = PointsFormula::unpaidMinutes($case['worked'], $case['payment'], $case['norm']);

            $runner->assertEqualsWithDelta($expected, (float) $row['н'], 1e-6, 'Н в запросе: ' . $name);
            $runner->assertSame(
                PointsFormula::minutesForDisplay($expected),
                (int) $row['минуты'],
                'минуты на экране в запросе: ' . $name
            );

            $payment = PointsFormula::paymentOnView($case['worked'], $expected, $case['norm']);

            if ($payment === null) {
                $runner->assertNull(
                    $row['оплата'],
                    'оплата в запросе: ' . $name . ' — нормы нет, NULL, а не ноль'
                );
            } else {
                $runner->assertSame($payment, (int) $row['оплата'], 'оплата в запросе: ' . $name);
            }
        }
    }

    private static function sqlDay(CheckRunner $runner, PDO $pdo): void
    {
        $rows = self::dayRows();
        $rowSql = 'SELECT ? AS номер, ? AS worked, ? AS payment, ? AS norm, ? AS accounting, ? AS status';
        $union = implode(' UNION ALL ', array_fill(0, count($rows), $rowSql));

        // Порядок строк задаётся номером: UNION ALL его не сохраняет, а сверять
        // результат по индексу без явного порядка нельзя.
        $sql = 'WITH б AS (SELECT * FROM (' . $union . ') AS т), '
            . 'д AS (SELECT *, ' . PointsSql::unpaidMinutes('worked', 'payment', 'norm') . ' AS н FROM б), '
            . 'е AS (SELECT *, (SELECT '
            . PointsSql::average('worked', 'payment', 'norm', 'accounting', 'status')
            . ' FROM д) AS среднее FROM д) '
            . 'SELECT номер, н, среднее, '
            . PointsSql::points('н', 'среднее', 'accounting', 'status') . ' AS баллы '
            . 'FROM е ORDER BY номер';

        $params = [];
        foreach ($rows as $row) {
            $params[] = $row['number'];
            $params[] = $row['worked'];
            $params[] = $row['payment'];
            $params[] = $row['norm'];
            $params[] = $row['accounting'];
            $params[] = $row['status'];
        }

        $statement = $pdo->prepare($sql);
        self::bind($statement, $params);
        $statement->execute();
        $result = $statement->fetchAll();

        $runner->assertSame(count($rows), count($result), 'запрос вернул все строки дня');

        $average = PointsFormula::averageUnpaidMinutes($rows);
        if ($average === null) {
            $runner->fail('Среднее в запросе', 'на PHP среднее не посчиталось — сверить не с чем');

            return;
        }

        $sum = 0.0;

        foreach ($rows as $index => $row) {
            $label = 'в запросе, строка ' . $row['number'] . ' (' . $row['comment'] . ')';
            $actual = $result[$index] ?? null;

            if (!is_array($actual)) {
                $runner->fail($label, 'строки с таким номером в ответе нет');

                continue;
            }

            $counted = PointsFormula::counted($row['accounting'], $row['status']);
            $unpaid = PointsFormula::unpaidMinutes($row['worked'], $row['payment'], $row['norm']);
            $points = PointsFormula::points($unpaid, $average, $counted);

            $sum += (float) $actual['баллы'];

            $runner->assertEqualsWithDelta($unpaid, (float) $actual['н'], 1e-6, $label . ': Н');
            $runner->assertEqualsWithDelta($average, (float) $actual['среднее'], 1e-6, $label . ': среднее');
            $runner->assertEqualsWithDelta($points, (float) $actual['баллы'], 1e-6, $label . ': баллы');

            if (!$counted) {
                $runner->assertSame(0, (int) $actual['баллы'], $label . ': вне среднего баллы ровно ноль');
            }
        }

        $runner->assertEqualsWithDelta(0.0, $sum, 1e-6, 'в запросе: сумма баллов дня равна нулю');
    }

    /**
     * Среднее округляется до шести знаков в обеих половинах формулы.
     *
     * День подобран так, что точное среднее — бесконечная дробь: (100 + 101 + 101) / 3 =
     * 100,6666… Без округления PHP и запрос расходятся в младшем бите, а на днях с «некруглой»
     * нормой это переворачивало третий знак баллов — на копии так разошлись 11 дней из 300.
     * Допуск здесь 10⁻⁹, а не 10⁻⁶: он и ловит пропавшее округление (расхождение 3,3·10⁻⁷).
     */
    private static function averageRounding(CheckRunner $runner, PDO $pdo): void
    {
        $rows = [
            ['worked' => 100, 'payment' => 0, 'norm' => null, 'accounting' => 1, 'status' => 'ОК'],
            ['worked' => 101, 'payment' => 0, 'norm' => null, 'accounting' => 1, 'status' => 'ОК'],
            ['worked' => 101, 'payment' => 0, 'norm' => null, 'accounting' => 1, 'status' => 'ОК'],
        ];

        $average = PointsFormula::averageUnpaidMinutes($rows);

        if ($average === null) {
            $runner->fail('Округление среднего', 'на PHP среднее не посчиталось — сверить не с чем');

            return;
        }

        $runner->assertEqualsWithDelta(100.666667, $average, 1e-9, 'среднее 302 / 3 округлено до шести знаков');
        $runner->assertSame(
            round($average, 6),
            $average,
            'среднее на PHP округлено в самой формуле, а не только при выводе'
        );

        $rowSql = 'SELECT ? AS worked, ? AS payment, ? AS norm, ? AS accounting, ? AS status';
        $union = implode(' UNION ALL ', array_fill(0, count($rows), $rowSql));

        $sql = 'SELECT '
            . PointsSql::average('worked', 'payment', 'norm', 'accounting', 'status') . ' AS среднее'
            . ' FROM (' . $union . ') AS т';

        $params = [];
        foreach ($rows as $row) {
            $params[] = $row['worked'];
            $params[] = $row['payment'];
            $params[] = $row['norm'];
            $params[] = $row['accounting'];
            $params[] = $row['status'];
        }

        $actual = self::oneRow($pdo, $sql, $params);

        if ($actual === null) {
            $runner->fail('Округление среднего в запросе', 'запрос не вернул строку');

            return;
        }

        $runner->assertEqualsWithDelta(
            $average,
            (float) $actual['среднее'],
            1e-9,
            'среднее в запросе округлено так же, как на PHP'
        );
    }

    /**
     * Баллы округляются на выводе, в PHP, а не в запросе.
     *
     * `ROUND(x, 3)` в MariaDB для чисел с плавающей точкой берёт правило округления из библиотеки C:
     * на этом сервере оно «к чётному», и ровно 1,0625 даёт 1,062 — тогда как PHP (round, как в v2)
     * даёт 1,063, то самое число, которое заказчик видел в старой системе. Поэтому запрос баллы
     * не округляет: округление живёт в PointsFormula::roundForDisplay, и оно одно на все экраны.
     * Знаков у него столько, сколько показывает экран, — умолчание настройки display.precision
     * (§16): проверка передаёт его сама, потому что настроек не читает.
     */
    private static function pointsRounding(CheckRunner $runner, PDO $pdo): void
    {
        $runner->assertEqualsWithDelta(
            1.063,
            PointsFormula::roundForDisplay(1.0625, self::DISPLAY_PRECISION),
            1e-9,
            'ровно половина третьего знака округляется от нуля: 1,0625 → 1,063, как в v2'
        );
        $runner->assertEqualsWithDelta(
            -0.313,
            PointsFormula::roundForDisplay(-0.3125, self::DISPLAY_PRECISION),
            1e-9,
            'то же для отрицательных: −0,3125 → −0,313'
        );

        // Среднее 504 / 5 = 100,8 не «круглое», поэтому баллы первой строки равны −0,01333…:
        // округлил бы запрос — вернулось бы −0,013, и это было бы видно.
        $rows = [
            ['worked' => 100, 'payment' => 0, 'norm' => null, 'accounting' => 1, 'status' => 'ОК'],
            ['worked' => 101, 'payment' => 0, 'norm' => null, 'accounting' => 1, 'status' => 'ОК'],
            ['worked' => 101, 'payment' => 0, 'norm' => null, 'accounting' => 1, 'status' => 'ОК'],
            ['worked' => 101, 'payment' => 0, 'norm' => null, 'accounting' => 1, 'status' => 'ОК'],
            ['worked' => 101, 'payment' => 0, 'norm' => null, 'accounting' => 1, 'status' => 'ОК'],
        ];

        $rowSql = 'SELECT ? AS номер, ? AS worked, ? AS payment, ? AS norm, ? AS accounting, ? AS status';
        $union = implode(' UNION ALL ', array_fill(0, count($rows), $rowSql));

        $sql = 'WITH б AS (SELECT * FROM (' . $union . ') AS т), '
            . 'д AS (SELECT *, ' . PointsSql::unpaidMinutes('worked', 'payment', 'norm') . ' AS н FROM б), '
            . 'е AS (SELECT *, (SELECT '
            . PointsSql::average('worked', 'payment', 'norm', 'accounting', 'status')
            . ' FROM д) AS среднее FROM д) '
            . 'SELECT номер, ' . PointsSql::points('н', 'среднее', 'accounting', 'status') . ' AS баллы '
            . 'FROM е ORDER BY номер';

        $params = [];
        foreach ($rows as $number => $row) {
            $params[] = $number + 1;
            $params[] = $row['worked'];
            $params[] = $row['payment'];
            $params[] = $row['norm'];
            $params[] = $row['accounting'];
            $params[] = $row['status'];
        }

        $statement = $pdo->prepare($sql);
        self::bind($statement, $params);
        $statement->execute();
        $result = $statement->fetchAll();

        $average = PointsFormula::averageUnpaidMinutes($rows);
        $first = $result[0] ?? null;

        if ($average === null || !is_array($first)) {
            $runner->fail('Баллы в запросе', 'запрос не вернул строки дня — сверить не с чем');

            return;
        }

        $actual = (float) $first['баллы'];
        $expected = PointsFormula::points(PointsFormula::unpaidMinutes(100, 0, null), $average, true);

        $runner->assertEqualsWithDelta(
            $expected,
            $actual,
            1e-9,
            'запрос баллы не округляет: −0,01333…, а не −0,013 (округлённое разошлось бы на 3·10⁻⁴)'
        );
        $runner->assertTrue(
            abs($actual - PointsFormula::roundForDisplay($actual, self::DISPLAY_PRECISION)) > 1e-6,
            'запрос отдаёт баллы как есть: до трёх знаков их округляет показ'
        );
    }

    // ─── Данные ──────────────────────────────────────────────────────────────────

    /**
     * Таблица случаев Н. Ожидания посчитаны вручную по §6 — это не пересказ кода,
     * а независимый ответ, с которым код сверяется.
     *
     * @return array<string, array{worked: int, payment: int|float|null, norm: int|float|null,
     *                             expected: float, why: string}>
     */
    private static function unpaidCases(): array
    {
        return [
            'нормы нет' => [
                'worked' => 480, 'payment' => 0, 'norm' => null, 'expected' => 480.0,
                'why' => 'норма NULL — день не оплачивался, Н = Время',
            ],
            'норма ноль' => [
                'worked' => 480, 'payment' => 0, 'norm' => 0, 'expected' => 480.0,
                'why' => 'норма 0 — то же, что нормы нет',
            ],
            'норма отрицательная' => [
                'worked' => 480, 'payment' => 0, 'norm' => -100, 'expected' => 480.0,
                'why' => 'отрицательная норма оплатой не считается',
            ],
            'оплата ноль' => [
                'worked' => 480, 'payment' => 0, 'norm' => 1000, 'expected' => 480.0,
                'why' => 'оплата 0 — оплаченного времени нет',
            ],
            'оплата пустая' => [
                'worked' => 480, 'payment' => null, 'norm' => 1000, 'expected' => 480.0,
                'why' => 'оплата NULL — то же, что ноль',
            ],
            'оплачен час' => [
                'worked' => 480, 'payment' => 1000, 'norm' => 1000, 'expected' => 420.0,
                'why' => 'норма 1000 за час, оплата 1000 — оплачен час, Н = 480 − 60',
            ],
            'оплачено полчаса' => [
                'worked' => 480, 'payment' => 500, 'norm' => 1000, 'expected' => 450.0,
                'why' => 'оплата 500 при норме 1000 за час — оплачено 30 минут',
            ],
            'оплата больше нормы за час' => [
                'worked' => 480, 'payment' => 4800, 'norm' => 1000, 'expected' => 192.0,
                'why' => 'оплата 4800 — 288 минут из 480',
            ],
            'оплата больше стоимости дня' => [
                'worked' => 480, 'payment' => 999999, 'norm' => 1000, 'expected' => 0.0,
                'why' => 'Н не бывает отрицательным',
            ],
            'время ноль' => [
                'worked' => 0, 'payment' => 0, 'norm' => 1000, 'expected' => 0.0,
                'why' => 'время 0 — и Н 0',
            ],
            'двадцать четыре часа' => [
                'worked' => 1440, 'payment' => 0, 'norm' => 1000, 'expected' => 1440.0,
                'why' => '24 часа — верхняя граница суток',
            ],
        ];
    }

    /**
     * Один день: работавшие с оплатой и без, день без нормы оплаты, строка
     * вне учёта, больничный.
     *
     * @return list<array{number: int, comment: string, worked: int, payment: int|float|null,
     *                   norm: int|float|null, accounting: int, status: string,
     *                   expectedUnpaid: float, expectedPoints: float|null}>
     */
    private static function dayRows(): array
    {
        return [
            [
                'number' => 1, 'comment' => 'работал без оплаты',
                'worked' => 480, 'payment' => 0, 'norm' => 1000,
                'accounting' => 1, 'status' => 'ОК',
                'expectedUnpaid' => 480.0, 'expectedPoints' => null,
            ],
            [
                'number' => 2, 'comment' => 'работал, оплачен час',
                'worked' => 480, 'payment' => 1000, 'norm' => 1000,
                'accounting' => 1, 'status' => 'ОК',
                'expectedUnpaid' => 420.0, 'expectedPoints' => null,
            ],
            [
                'number' => 3, 'comment' => 'день без нормы оплаты',
                'worked' => 600, 'payment' => 0, 'norm' => null,
                'accounting' => 1, 'status' => 'ОК',
                'expectedUnpaid' => 600.0, 'expectedPoints' => null,
            ],
            [
                'number' => 4, 'comment' => 'не учитывается',
                'worked' => 300, 'payment' => 0, 'norm' => 1000,
                'accounting' => 0, 'status' => 'ОК',
                'expectedUnpaid' => 300.0, 'expectedPoints' => 0.0,
            ],
            [
                'number' => 5, 'comment' => 'больничный',
                'worked' => 240, 'payment' => 0, 'norm' => 1000,
                'accounting' => 1, 'status' => 'Б',
                'expectedUnpaid' => 240.0, 'expectedPoints' => 0.0,
            ],
            [
                'number' => 6, 'comment' => 'длинный день с частичной оплатой',
                'worked' => 1440, 'payment' => 100, 'norm' => 500,
                'accounting' => 1, 'status' => 'ОК',
                'expectedUnpaid' => 1428.0, 'expectedPoints' => null,
            ],
        ];
    }

    // ─── Обращение к базе ────────────────────────────────────────────────────────

    /**
     * @param list<int|float|string|null> $params
     *
     * @return array<string, mixed>|null
     */
    private static function oneRow(PDO $pdo, string $sql, array $params): ?array
    {
        $statement = $pdo->prepare($sql);
        self::bind($statement, $params);
        $statement->execute();
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * Значения передаются только заполнителями, тип — по значению: NULL остаётся NULL,
     * а не превращается в пустую строку. Норма оплаты и оплата в этом нуждаются больше всего.
     *
     * @param list<int|float|string|null> $params
     */
    private static function bind(PDOStatement $statement, array $params): void
    {
        foreach ($params as $index => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };

            $statement->bindValue($index + 1, $value, $type);
        }
    }
}
