<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use DateTimeImmutable;
use PDO;

/**
 * Сумма за период: баллы по музыкантам и режим «дни и часы работы» (записка, §2 и §6).
 *
 * Два чтения, и они намеренно разные:
 *
 *   - pointsByMusician() — один запрос, который отдаёт строки «фамилия, имя, баллы за период»
 *     для всех музыкантов группы с Учёт = 1. Этим же результатом пользуется и таблица, и
 *     диаграмма: в диаграмме дополнительно нужны только минимум и максимум, а они считаются
 *     в PHP по готовым строкам. Формула здесь не повторяется текстом — Н, среднее и баллы
 *     берутся из PointsSql, единственного места, где они записаны.
 *
 *   - daysAndHours() — отдельный запрос, который выполняется только когда открыт режим
 *     «дни и часы работы». Он ничего не считает по формуле: это счётчики строк, и в v2 они
 *     были ровно такими же (classSummaryTable2.php).
 *
 * Кого показывать: в таблицу баллов попадают все музыканты с Учёт = 1, включая тех, у кого за
 * период нет ни одной строки занятости. Пропавший из таблицы человек выглядит как сбой, а не как
 * «не работал». Признак «не работал» — ноль строк со статусом «ОК» за период (РабочихСтрок);
 * клетка помечается фиолетовым. В v2 такой пометки на этой странице не было вовсе.
 *
 * Корректировки в расчёт первого выпуска не входят (architecture.md §13, п. 24; sql-layer §1,
 * п. 17). Когда их ввод появится, они будут считаться за показанный период, а не за все годы,
 * как ошибочно делала v2 (§6).
 *
 * Среднее — по-прежнему по дню (оконная форма PointsSql::averageOver с PARTITION BY z.Дата),
 * а не по периоду: баллы дня считаются от среднего этого дня. Месячная сумма — сумма таких
 * дневных баллов, поэтому окно обязано остаться дневным и на длинном периоде.
 */
final class PeriodRepository
{
    /**
     * Значения статуса из определения колонки `Занятость.Статус` (тип `set`), а не пункты
     * редактируемого списка: список для ввода читается из таблицы `Статусы` (sql-layer §1, п. 8).
     * Эти два нужны только колонкам «дни на больничном» и «дни в отпуске».
     */
    private const STATUS_SICK = 'На больничном';
    private const STATUS_VACATION = 'В отпуске';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Баллы по музыкантам за период.
     *
     * Порядок строк — как в v2: по убыванию баллов, при равенстве по фамилии. Баллы здесь
     * не округляются: округляет показ, в PHP (PointsFormula::roundForDisplay), — правило
     * из architecture.md §6, решение 31. Поэтому сортировка идёт по точной сумме, а не по
     * показанному числу.
     *
     * `РабочихСтрок` — сколько строк со статусом «ОК» у человека за период. Ноль значит
     * «не работал»: клетка помечается фиолетовым. Это не «баллы равны нулю» — честный ноль
     * выглядит иначе (architecture.md §13, п. 13).
     *
     * @return list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}>
     */
    public function pointsByMusician(string $instrument, string $from, string $to): array
    {
        $unpaid = PointsSql::unpaidMinutes('z.Время', 'z.Оплата', 'd.НормаОплаты');
        $average = PointsSql::averageOver(
            'z.Время',
            'z.Оплата',
            'd.НормаОплаты',
            'm.Учёт',
            'z.Статус',
            'z.Дата'
        );

        $sql = 'SELECT m.Фамилия AS Фамилия, m.Имя AS Имя,'
            . ' COALESCE(t.Баллы, 0) AS Баллы,'
            . ' COALESCE(t.РабочихСтрок, 0) AS РабочихСтрок'
            . ' FROM Музыканты m'
            . ' LEFT JOIN ('
            . ' SELECT p.Фамилия AS Фамилия, p.Имя AS Имя,'
            . '  SUM(p.Баллы) AS Баллы,'
            . "  SUM(CASE WHEN p.Статус = '" . PointsSql::WORKING_STATUS . "' THEN 1 ELSE 0 END) AS РабочихСтрок"
            . ' FROM ('
            . '  SELECT i.Фамилия AS Фамилия, i.Имя AS Имя, i.Учёт AS Учёт, i.Статус AS Статус,'
            . '   ' . PointsSql::points('Н', 'Среднее', 'Учёт', 'Статус') . ' AS Баллы'
            . '  FROM ('
            . '   SELECT z.Фамилия AS Фамилия, z.Имя AS Имя, m.Учёт AS Учёт, z.Статус AS Статус,'
            . '    ' . $unpaid . ' AS Н,'
            . '    ' . $average . ' AS Среднее'
            . '   FROM Занятость z'
            . '   JOIN Музыканты m'
            . '    ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . '   JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . '   WHERE z.Инструмент = ? AND z.Дата BETWEEN ? AND ? AND m.Учёт = 1'
            . '  ) i'
            . ' ) p'
            . ' GROUP BY p.Фамилия, p.Имя'
            . ' ) t ON t.Фамилия = m.Фамилия AND t.Имя = m.Имя'
            . ' WHERE m.Инструмент = ? AND m.Учёт = 1'
            . ' ORDER BY Баллы DESC, m.Фамилия, m.Имя';

        $statement = $this->pdo->prepare($sql);
        $statement->execute([$instrument, $from, $to, $instrument]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'Фамилия' => (string) $row['Фамилия'],
                'Имя' => (string) $row['Имя'],
                'Баллы' => (float) $row['Баллы'],
                'РабочихСтрок' => (int) $row['РабочихСтрок'],
            ];
        }

        return $result;
    }

    /**
     * Режим «дни и часы работы»: рабочие часы, рабочие, нерабочие, больничные и отпускные дни.
     *
     * Счётчики повторяют v2 (`classSummaryTable2.php`) один в один:
     *
     *   - рабочие часы — сумма Время по всем строкам периода (Время у больничных и отпускных
     *     нулевое, поэтому на число это не влияет, но запрос остаётся таким же, как в v2);
     *   - рабочие дни — строки, где Время > 0 и статус «ОК»;
     *   - нерабочие дни — календарные дни периода минус рабочие дни;
     *   - дни на больничном и в отпуске — по статусу.
     *
     * Строки — только те музыканты с Учёт = 1, у кого за период есть хотя бы одна строка
     * занятости (в v2 — DISTINCT по Периоду). Это отличие от таблицы баллов намеренно:
     * там человек без строк показан нулём с пометкой, здесь его считать нечего.
     *
     * Итог по группе — число разных дат, в которые группа работала. Оно приходит из того же
     * запроса (CROSS JOIN с одной строкой), поэтому режим укладывается в один запрос, как
     * записано в приёмке (sql-layer §2, §1 п. 10).
     *
     * @return array{
     *     calendarDays: int,
     *     group: array{РабочихДат: int, НерабочихДат: int},
     *     musicians: list<array{Фамилия: string, Имя: string, Время: int, РабочиеДни: int,
     *                           НерабочиеДни: int, БольничныеДни: int, ОтпускныеДни: int}>
     * }
     */
    public function daysAndHours(string $instrument, string $from, string $to): array
    {
        $sql = 'SELECT m.Фамилия AS Фамилия, m.Имя AS Имя,'
            . ' COALESCE(SUM(z.Время), 0) AS Время,'
            . " SUM(CASE WHEN z.Время > 0 AND z.Статус = '" . PointsSql::WORKING_STATUS . "' THEN 1 ELSE 0 END) AS РабочиеДни,"
            . " SUM(CASE WHEN z.Статус = '" . self::STATUS_SICK . "' THEN 1 ELSE 0 END) AS БольничныеДни,"
            . " SUM(CASE WHEN z.Статус = '" . self::STATUS_VACATION . "' THEN 1 ELSE 0 END) AS ОтпускныеДни,"
            . ' g.РабочихДат AS РабочихДат'
            . ' FROM Музыканты m'
            . ' JOIN Занятость z'
            . ' ON z.Фамилия = m.Фамилия AND z.Имя = m.Имя AND z.Инструмент = m.Инструмент'
            . ' CROSS JOIN ('
            . ' SELECT COUNT(DISTINCT z2.Дата) AS РабочихДат'
            . ' FROM Занятость z2'
            . ' JOIN Музыканты m2'
            . ' ON m2.Фамилия = z2.Фамилия AND m2.Имя = z2.Имя AND m2.Инструмент = z2.Инструмент'
            . ' WHERE m2.Инструмент = ? AND m2.Учёт = 1 AND z2.Дата BETWEEN ? AND ?'
            . ' ) g'
            . ' WHERE m.Инструмент = ? AND m.Учёт = 1 AND z.Дата BETWEEN ? AND ?'
            . ' GROUP BY m.Фамилия, m.Имя, g.РабочихДат'
            . ' ORDER BY m.Фамилия, m.Имя';

        $statement = $this->pdo->prepare($sql);
        $statement->execute([$instrument, $from, $to, $instrument, $from, $to]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $calendarDays = self::calendarDays($from, $to);
        $workingDates = 0;

        $musicians = [];
        foreach ($rows as $row) {
            $workingDays = (int) $row['РабочиеДни'];
            $workingDates = (int) $row['РабочихДат'];

            $musicians[] = [
                'Фамилия' => (string) $row['Фамилия'],
                'Имя' => (string) $row['Имя'],
                'Время' => (int) $row['Время'],
                'РабочиеДни' => $workingDays,
                'НерабочиеДни' => $calendarDays - $workingDays,
                'БольничныеДни' => (int) $row['БольничныеДни'],
                'ОтпускныеДни' => (int) $row['ОтпускныеДни'],
            ];
        }

        return [
            'calendarDays' => $calendarDays,
            'group' => [
                'РабочихДат' => $workingDates,
                'НерабочихДат' => $calendarDays - $workingDates,
            ],
            'musicians' => $musicians,
        ];
    }

    /**
     * Число календарных дней периода включительно — то, что в v2 считалось как
     * `$end_date->diff($start_date)->format('%a') + 1`.
     *
     * Некорректный порядок дат (конец раньше начала) даёт 0: показывать отрицательную длину
     * периода хуже, чем показать, что считать нечего.
     */
    private static function calendarDays(string $from, string $to): int
    {
        if ($from > $to) {
            return 0;
        }

        $start = new DateTimeImmutable($from);
        $end = new DateTimeImmutable($to);

        return (int) $start->diff($end)->format('%a') + 1;
    }
}