<?php
declare(strict_types=1);

namespace App\Tests\Cases;

use App\Domain\Points\PointsFormula;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\PointsSql;
use App\Support\Config\Config;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Согласие двух половин формулы: PointsFormula (PHP) и PointsSql (запрос).
 *
 * Записка, §1: тест прогоняет таблицу случаев и требует, чтобы обе части дали одно и то же.
 * Если кто-то однажды поправит формулу в одном месте, тест это поймает — именно расхождение
 * двух формул в v2 и осталось незамеченным.
 *
 * Часть на PHP идёт всегда. Часть на SQL требует живой копии базы (config/local.php
 * с реквизитами db); если базы нет, она помечается пропущенной, а не падает.
 */
final class PointsFormulaTest extends TestCase
{
    private const SKIP_MESSAGE = 'Нужна копия базы: config/local.php с реквизитами db. '
        . 'Согласие PHP и SQL проверяется только на живой базе.';

    // ─── Формула на PHP: таблица случаев ──────────────────────────────────────────

    /**
     * @return array<string, array{int, int|float|null, int|float|null, float, string}>
     */
    public static function unpaidCases(): array
    {
        return [
            'нормы нет' => [480, 0, null, 480.0, 'норма NULL — день не оплачивался, Н = Время'],
            'норма ноль' => [480, 0, 0, 480.0, 'норма 0 — то же, что нормы нет'],
            'норма отрицательная' => [480, 0, -100, 480.0, 'отрицательная норма оплатой не считается'],
            'оплата ноль' => [480, 0, 1000, 480.0, 'оплата 0 — оплаченного времени нет'],
            'оплата пустая' => [480, null, 1000, 480.0, 'оплата NULL — то же, что ноль'],
            'оплачен час' => [480, 1000, 1000, 420.0, 'норма 1000 ₽/ч, оплата 1000 ₽ — оплачен час'],
            'оплачено полчаса' => [480, 500, 1000, 450.0, 'оплата 500 ₽ при норме 1000 ₽/ч — 30 минут'],
            'оплата больше нормы за час' => [480, 4800, 1000, 192.0, 'оплата 4800 ₽ — 288 минут из 480'],
            'оплата больше стоимости дня' => [480, 999999, 1000, 0.0, 'Н не бывает отрицательным'],
            'время ноль' => [0, 0, 1000, 0.0, 'время 0 — и Н 0'],
            'двадцать четыре часа' => [1440, 0, 1000, 1440.0, '24 часа — верхняя граница суток'],
        ];
    }

    #[DataProvider('unpaidCases')]
    public function testUnpaidMinutesMatchesHandComputedTable(
        int $worked,
        int|float|null $payment,
        int|float|null $norm,
        float $expected,
        string $why
    ): void {
        self::assertEqualsWithDelta(
            $expected,
            PointsFormula::unpaidMinutes($worked, $payment, $norm),
            1e-9,
            $why
        );
    }

    // ─── Проверка ввода ───────────────────────────────────────────────────────────

    /**
     * @return array<string, array{int, int, bool}>
     */
    public static function workTimeCases(): array
    {
        return [
            'ноль' => [0, 0, true],
            'обычное время' => [7, 30, true],
            'минуты по шагу' => [7, 35, true],
            'двадцать четыре часа' => [24, 0, true],
            'минуты не по шагу' => [7, 33, false],
            'часы сверх суток' => [25, 0, false],
            'минуты сверх часа' => [7, 60, false],
            'у 24 часов ненулевые минуты' => [24, 5, false],
            'отрицательные часы' => [-1, 0, false],
        ];
    }

    #[DataProvider('workTimeCases')]
    public function testWorkTimeValidation(int $hours, int $minutes, bool $valid): void
    {
        self::assertSame($valid, PointsFormula::isValidWorkTime($hours, $minutes));
    }

    public function testWorkedMinutes(): void
    {
        self::assertSame(450, PointsFormula::workedMinutes(7, 30));
        self::assertSame(1440, PointsFormula::workedMinutes(24, 0));
    }

    public function testWorkedMinutesRejectsInvalidInput(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PointsFormula::workedMinutes(24, 5);
    }

    // ─── День целиком: сумма баллов равна нулю по построению ──────────────────────

    public function testDayPointsSumToZero(): void
    {
        $rows = self::dayRows();
        $average = PointsFormula::averageUnpaidMinutes($rows);

        self::assertNotNull($average);

        $sum = 0.0;
        foreach ($rows as $row) {
            $counted = PointsFormula::counted((int) $row['accounting'], (string) $row['status']);
            $sum += PointsFormula::points(
                PointsFormula::unpaidMinutes((int) $row['workedMinutes'], $row['payment'], $row['normPerHour']),
                $average,
                $counted
            );
        }

        self::assertEqualsWithDelta(0.0, $sum, 1e-12);
    }

    public function testDayWithoutCountedRowsHasNoAverage(): void
    {
        $rows = [
            ['workedMinutes' => 240, 'payment' => 0, 'normPerHour' => 1000, 'accounting' => 1, 'status' => 'Б'],
            ['workedMinutes' => 480, 'payment' => 0, 'normPerHour' => 1000, 'accounting' => 0, 'status' => 'ОК'],
        ];

        self::assertNull(PointsFormula::averageUnpaidMinutes($rows));
    }

    // ─── Согласие PHP и SQL: нужна копия базы ─────────────────────────────────────

    public function testSqlAgreesOnUnpaidMinutesAndPayment(): void
    {
        $pdo = self::connection();
        if ($pdo === null) {
            self::markTestSkipped(self::SKIP_MESSAGE);
        }

        $unpaid = PointsSql::unpaidMinutes('worked', 'payment', 'norm');

        // Оплата считается уровнем выше: в одном списке выборки на алиас н ссылаться нельзя.
        $sql = 'SELECT н, минуты, ' . PointsSql::paymentOnView('worked', 'н', 'norm') . ' AS оплата FROM ('
            . 'SELECT worked, norm, ' . $unpaid . ' AS н, '
            . PointsSql::minutesForDisplay($unpaid) . ' AS минуты '
            . 'FROM (SELECT ? AS worked, ? AS payment, ? AS norm) AS т'
            . ') AS б';

        foreach (self::unpaidCases() as $name => [$worked, $payment, $norm, , $why]) {
            $statement = $pdo->prepare($sql);
            self::bind($statement, [$worked, $payment, $norm]);
            $statement->execute();
            $row = $statement->fetch();

            self::assertIsArray($row, $name);

            $expectedUnpaid = PointsFormula::unpaidMinutes($worked, $payment, $norm);

            self::assertEqualsWithDelta((float) $expectedUnpaid, (float) $row['н'], 1e-6, $name . ': Н, ' . $why);
            self::assertSame(
                PointsFormula::minutesForDisplay($expectedUnpaid),
                (int) $row['минуты'],
                $name . ': минуты на экране'
            );

            $expectedPayment = PointsFormula::paymentOnView($worked, $expectedUnpaid, $norm);
            if ($expectedPayment === null) {
                self::assertNull($row['оплата'], $name . ': нормы нет — оплата NULL, а не ноль');
            } else {
                self::assertSame($expectedPayment, (int) $row['оплата'], $name . ': оплата на просмотре');
            }
        }
    }

    public function testSqlAgreesOnDayAverageAndPoints(): void
    {
        $pdo = self::connection();
        if ($pdo === null) {
            self::markTestSkipped(self::SKIP_MESSAGE);
        }

        $rows = self::dayRows();
        $rowSql = 'SELECT ? AS номер, ? AS worked, ? AS payment, ? AS norm, ? AS accounting, ? AS status';
        $union = implode(' UNION ALL ', array_fill(0, count($rows), $rowSql));

        $sql = 'WITH б AS (SELECT * FROM (' . $union . ') AS т), '
            . 'д AS (SELECT *, ' . PointsSql::unpaidMinutes('worked', 'payment', 'norm') . ' AS н FROM б), '
            . 'е AS (SELECT *, '
            . PointsSql::average('worked', 'payment', 'norm', 'accounting', 'status') . ' OVER () AS среднее FROM д) '
            . 'SELECT номер, н, среднее, '
            . PointsSql::points('н', 'среднее', 'accounting', 'status') . ' AS баллы '
            . 'FROM е ORDER BY номер';

        $params = [];
        foreach ($rows as $index => $row) {
            $params[] = $index + 1;
            $params[] = $row['workedMinutes'];
            $params[] = $row['payment'];
            $params[] = $row['normPerHour'];
            $params[] = $row['accounting'];
            $params[] = $row['status'];
        }

        $statement = $pdo->prepare($sql);
        self::bind($statement, $params);
        $statement->execute();
        $result = $statement->fetchAll();

        self::assertCount(count($rows), $result);

        $expectedAverage = PointsFormula::averageUnpaidMinutes($rows);
        self::assertNotNull($expectedAverage);

        $pointsSum = 0.0;
        foreach ($result as $index => $row) {
            $source = $rows[$index];
            $label = 'строка ' . ($index + 1);
            self::assertSame($index + 1, (int) $row['номер'], $label . ': порядок строк задан явно');

            $counted = PointsFormula::counted((int) $source['accounting'], (string) $source['status']);
            $expectedUnpaid = PointsFormula::unpaidMinutes(
                (int) $source['workedMinutes'],
                $source['payment'],
                $source['normPerHour']
            );

            self::assertEqualsWithDelta($expectedUnpaid, (float) $row['н'], 1e-6, $label . ': Н');
            self::assertEqualsWithDelta($expectedAverage, (float) $row['среднее'], 1e-6, $label . ': среднее');
            self::assertEqualsWithDelta(
                PointsFormula::points($expectedUnpaid, $expectedAverage, $counted),
                (float) $row['баллы'],
                1e-6,
                $label . ': баллы'
            );

            $pointsSum += (float) $row['баллы'];
        }

        self::assertEqualsWithDelta(0.0, $pointsSum, 1e-6, 'сумма баллов дня равна нулю по построению');
    }

    // ─── Данные и вспомогательное ─────────────────────────────────────────────────

    /**
     * Один день: работавшие, не учитываемый, больничный и день без нормы оплаты.
     *
     * @return list<array{workedMinutes: int, payment: int|float|null, normPerHour: int|float|null,
     *                   accounting: int, status: string}>
     */
    private static function dayRows(): array
    {
        return [
            ['workedMinutes' => 480, 'payment' => 0, 'normPerHour' => 1000, 'accounting' => 1, 'status' => 'ОК'],
            ['workedMinutes' => 480, 'payment' => 1000, 'normPerHour' => 1000, 'accounting' => 1, 'status' => 'ОК'],
            ['workedMinutes' => 600, 'payment' => 0, 'normPerHour' => null, 'accounting' => 1, 'status' => 'ОК'],
            ['workedMinutes' => 300, 'payment' => 0, 'normPerHour' => 1000, 'accounting' => 0, 'status' => 'ОК'],
            ['workedMinutes' => 240, 'payment' => 0, 'normPerHour' => 1000, 'accounting' => 1, 'status' => 'Б'],
            ['workedMinutes' => 1440, 'payment' => 100, 'normPerHour' => 500, 'accounting' => 1, 'status' => 'ОК'],
        ];
    }

    /**
     * Соединение с копией базы; NULL — базы нет, тест согласия пропускается.
     */
    private static function connection(): ?PDO
    {
        static $pdo = false;

        if ($pdo !== false) {
            return $pdo;
        }

        $pdo = null;

        try {
            $config = Config::load([
                dirname(__DIR__, 3) . '/config',
                dirname(__DIR__, 4) . '/config',
                dirname(__DIR__, 2) . '/config',
            ]);
            $db = $config->get('db');
            if (is_array($db)) {
                $pdo = Connection::create($db);
            }
        } catch (Throwable) {
            $pdo = null;
        }

        return $pdo;
    }

    /**
     * Значения передаются только заполнителями, тип — по значению.
     * NULL передаётся как NULL, а не пустой строкой: NULL и 0 в норме оплаты — разные вещи.
     *
     * @param list<int|float|string|null> $params
     */
    private static function bind(PDOStatement $statement, array $params): void
    {
        foreach (array_values($params) as $index => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };

            $statement->bindValue($index + 1, $value, $type);
        }
    }
}
