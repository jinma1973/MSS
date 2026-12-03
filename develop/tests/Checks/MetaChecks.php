<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Infrastructure\Database\MetaRepository;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Проверки границ учёта группы: шаг 4 плана (sql-layer/11), записка §2 и §5.
 *
 * Границы — первая и последняя дата группы по таблице «Дни». От них зависит и календарь месяца
 * (что считать «вне учёта»), и период на экране суммы, поэтому проверка сверяет ответ репозитория
 * с независимыми запросами к той же таблице: одна и та же граница берётся тремя способами — MIN/MAX,
 * ORDER BY ... LIMIT 1 и счётом строк за границей. Если MIN и MAX разъедутся с данными, это видно
 * сразу, а выдуманных строк для такого случая придумывать не нужно.
 *
 * Группа выбирается по данным, а не по названию (решение 32): берётся группа с наибольшим числом
 * дней. Название группы — не свойство запроса, и вписанное в проверку оно молча перестало бы
 * работать на других данных.
 *
 * Отдельно проверяется группа, у которой дней нет вовсе: у неё обе границы — NULL, и это
 * расхождение с v2 записано в MetaRepository (там подставлялся сегодняшний день). Таких групп
 * может и не быть — тогда проверка сравнивает счётчики, а не строки, и остаётся осмысленной.
 *
 * Без базы проверки помечаются пропущенными.
 */
final class MetaChecks
{
    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        $runner->group('Границы учёта группы');

        if ($pdo === null) {
            $runner->skip(
                'Границы учёта',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        try {
            self::cases($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Границы учёта', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    private static function cases(CheckRunner $runner, PDO $pdo): void
    {
        $repository = new MetaRepository($pdo);
        $instruments = self::column(
            $pdo,
            'SELECT Инструмент FROM Дни GROUP BY Инструмент ORDER BY COUNT(*) DESC'
        );

        if ($instruments === []) {
            $runner->skip('Границы учёта', 'в таблице Дни нет строк — сверять нечего');

            return;
        }

        $biggest = $instruments[0];
        $dates = $repository->dates($biggest);

        $runner->assertTrue(
            self::isDate($dates['ПерваяДата']) && self::isDate($dates['ПоследняяДата']),
            'у группы с данными обе границы — даты («' . $biggest . '»)'
        );

        // Границы — по возрастанию: если первая окажется позже последней, значит перепутаны MIN и MAX.
        // Сравнивать их можно как строки: ГГГГ-ММ-ДД сравнивается посимвольно ровно так же, как по дате.
        $runner->assertTrue(
            $dates['ПерваяДата'] !== null
                && $dates['ПоследняяДата'] !== null
                && $dates['ПерваяДата'] <= $dates['ПоследняяДата'],
            'первая дата не позже последней'
        );

        // Тот же ответ тремя способами: MIN/MAX, порядок с ограничением и «за границей ничего нет».
        $runner->assertSame(
            self::text($pdo, 'SELECT Дата FROM Дни WHERE Инструмент = ? ORDER BY Дата ASC LIMIT 1', [$biggest]),
            $dates['ПерваяДата'],
            'первая дата сходится с отдельным запросом'
        );
        $runner->assertSame(
            self::text($pdo, 'SELECT Дата FROM Дни WHERE Инструмент = ? ORDER BY Дата DESC LIMIT 1', [$biggest]),
            $dates['ПоследняяДата'],
            'последняя дата сходится с отдельным запросом'
        );
        $runner->assertSame(
            0,
            self::count(
                $pdo,
                'SELECT COUNT(*) FROM Дни WHERE Инструмент = ? AND Дата < ?',
                [$biggest, (string) $dates['ПерваяДата']]
            ),
            'дней раньше первой даты нет'
        );
        $runner->assertSame(
            0,
            self::count(
                $pdo,
                'SELECT COUNT(*) FROM Дни WHERE Инструмент = ? AND Дата > ?',
                [$biggest, (string) $dates['ПоследняяДата']]
            ),
            'дней позже последней даты нет'
        );

        // Все группы разом: границы каждой сверяются с отдельным запросом по её же дням.
        $expected = [];
        $actual = [];
        foreach ($instruments as $instrument) {
            $expected[] = self::minMax($pdo, $instrument);
            $own = $repository->dates($instrument);
            $actual[] = ($own['ПерваяДата'] ?? 'NULL') . '..' . ($own['ПоследняяДата'] ?? 'NULL');
        }
        $runner->assertSame(
            implode(' | ', $expected),
            implode(' | ', $actual),
            'границы всех групп (' . count($instruments) . ') сходятся'
        );

        // Группы без дней: их число видно и по таблице групп, и по ответу репозитория.
        $withoutDays = self::count(
            $pdo,
            'SELECT COUNT(*) FROM Группы WHERE Инструмент NOT IN (SELECT Инструмент FROM Дни)'
        );
        $nullDates = 0;
        foreach (self::column($pdo, 'SELECT Инструмент FROM Группы') as $instrument) {
            $own = $repository->dates($instrument);

            if ($own['ПерваяДата'] === null && $own['ПоследняяДата'] === null) {
                $nullDates++;
            }
        }
        $runner->assertSame(
            $withoutDays,
            $nullDates,
            'у групп без дней границ нет: NULL, а не сегодняшний день'
        );
        $runner->assertSame(
            0,
            self::count($pdo, "SELECT COUNT(*) FROM Дни WHERE Инструмент = ''"),
            'строк без группы в таблице Дни нет: MIN и MAX считаются по одной группе'
        );

        $unknown = $repository->dates('такой-группы-нет');
        $runner->assertNull($unknown['ПерваяДата'], 'неизвестная группа: первой даты нет');
        $runner->assertNull($unknown['ПоследняяДата'], 'неизвестная группа: последней даты нет');
    }

    /**
     * Границы группы строкой, отдельным запросом: «первая..последняя», NULL — если дней нет.
     * Склейка делается на PHP, а не в CONCAT: так в запросе нет строковых литералов со кавычками,
     * и он одинаково работает при любом sql_mode.
     */
    private static function minMax(PDO $pdo, string $instrument): string
    {
        $statement = $pdo->prepare('SELECT MIN(Дата) AS Мин, MAX(Дата) AS Макс FROM Дни WHERE Инструмент = ?');
        $statement->execute([$instrument]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        if ($row === false) {
            return 'NULL..NULL';
        }

        return self::plain($row['Мин'] ?? null) . '..' . self::plain($row['Макс'] ?? null);
    }

    private static function plain(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : 'NULL';
    }

    private static function isDate(?string $value): bool
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }

    /**
     * @param list<string> $params
     */
    private static function count(PDO $pdo, string $sql, array $params = []): int
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param list<string> $params
     */
    private static function text(PDO $pdo, string $sql, array $params = []): string
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        /** @var mixed $value */
        $value = $statement->fetchColumn();

        return $value === null || $value === false ? 'NULL' : (string) $value;
    }

    /**
     * @param list<string> $params
     *
     * @return list<string>
     */
    private static function column(PDO $pdo, string $sql, array $params = []): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        /** @var array<int, mixed> $values */
        $values = $statement->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn (mixed $value): string => (string) $value, $values);
    }
}
