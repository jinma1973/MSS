<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Infrastructure\Database\GroupRepository;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Проверки групп: шаг 4 плана (sql-layer/11), записка §2 и §9.
 *
 * Что здесь можно проверить осмысленно. Сам запрос простой — «прочитать четыре столбца», — и ошибка
 * в нём не арифметическая, а словарная: перепутаны русское имя и латиница, потеряна норма, NULL
 * превратился в ноль, поиск перестал находить группу. Поэтому ожидания берутся не из ответа
 * репозитория, а отдельными запросами к тем же таблицам: число строк, порядок, счётчики NULL и
 * пустых имён.
 *
 * Отдельно проверяется круговорот «латиница → группа → русское имя → та же группа»: адрес страницы
 * собирается из латиницы, а данные дальше берутся по русскому имени, поэтому расхождение между ними
 * — это не косметика, а неверная страница. Регистр проверяется там же: сравнение идёт по правилам
 * базы (utf8_general_ci), и адрес с заглавной буквой обязан работать так же, как в v2.
 *
 * Проверки, которые гоняются по каждой группе, названы именем группы — иначе в отчёте на десяток
 * строк не видно, какая именно группа не сошлась.
 *
 * Без базы проверки помечаются пропущенными: страница /_tests должна открываться и там, где копии нет.
 */
final class GroupChecks
{
    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        $runner->group('Группы: имена, норма и поиск');

        if ($pdo === null) {
            $runner->skip(
                'Группы',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        try {
            self::cases($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Группы', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    private static function cases(CheckRunner $runner, PDO $pdo): void
    {
        $repository = new GroupRepository($pdo);
        $groups = $repository->all();

        if ($groups === []) {
            $runner->skip('Группы', 'в таблице Группы нет строк — сверять нечего');

            return;
        }

        // Состав и порядок — двумя отдельными запросами: один считает строки, второй отдаёт
        // русские имена в том же порядке, какой обещан слоем.
        $runner->assertSame(
            self::count($pdo, 'SELECT COUNT(*) FROM Группы'),
            count($groups),
            'все группы: число строк'
        );
        $runner->assertSame(
            implode(' | ', self::column($pdo, 'SELECT Инструмент FROM Группы ORDER BY Инструмент')),
            implode(' | ', array_column($groups, 'Инструмент')),
            'все группы: порядок и состав (по русскому имени)'
        );

        // Латиница — часть адреса страницы, поэтому повторов быть не должно: два одинаковых
        // значения сделали бы адрес неоднозначным, и вторая группа стала бы недостижимой.
        $latin = array_column($groups, 'Instrument');
        $runner->assertSame(
            count($latin),
            count(array_unique($latin)),
            'латиница у групп не повторяется: адрес страницы однозначен'
        );
        $runner->assertSame(
            0,
            self::count($pdo, "SELECT COUNT(*) FROM Группы WHERE Инструмент = '' OR Instrument = ''"),
            'пустых имён групп нет'
        );

        // «NULL и 0 — разные вещи» (sql-layer §1, п. 5): норма либо есть числом, либо её нет.
        // Строки с нулём здесь намеренно не считаются ошибкой: это норма, а не отсутствие нормы.
        $runner->assertSame(
            self::count($pdo, 'SELECT COUNT(*) FROM Группы WHERE НормаОплаты IS NULL'),
            count(array_filter($groups, static fn (array $group): bool => $group['НормаОплаты'] === null)),
            'групп без нормы оплаты: NULL не превратился в ноль'
        );

        foreach ($groups as $group) {
            $ru = $group['Инструмент'];
            $en = $group['Instrument'];

            $byLatin = $repository->byLatin($en);
            $runner->assertSame(
                $ru,
                $byLatin === null ? null : $byLatin['Инструмент'],
                'по латинице «' . $en . '» найдена группа «' . $ru . '»'
            );

            $byRussian = $repository->byRussian($ru);
            $runner->assertSame(
                $en,
                $byRussian === null ? null : $byRussian['Instrument'],
                'по русскому имени «' . $ru . '» найдена группа «' . $en . '»'
            );

            // Круговорот целиком: латиница из адреса ведёт к тем же данным, что и русское имя,
            // по которому связаны дни и занятость.
            $runner->assertSame(
                $group,
                $byLatin,
                'группа «' . $ru . '» читается одинаково всеми способами'
            );

            // Регистр не важен: так же отвечала v2, и адрес с заглавной буквой обязан работать.
            $upper = $repository->byLatin(strtoupper($en));
            $runner->assertSame(
                $ru,
                $upper === null ? null : $upper['Инструмент'],
                'адрес с заглавными буквами ведёт туда же: «' . strtoupper($en) . '»'
            );
        }

        $runner->assertNull($repository->byLatin('такой-группы-нет'), 'неизвестная латиница: группы нет');
        $runner->assertNull($repository->byRussian('Такой группы нет'), 'неизвестное русское имя: группы нет');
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
