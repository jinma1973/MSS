<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Статистика: матрица «музыканты × периоды» (записка §7; план §3).
 *
 * Три уровня: 1 — рабочие дни месяца, 2 — месяцы года, 3 — годы всего учётного периода. Строки —
 * музыканты, столбцы — периоды, в клетке — сумма баллов. Режим сравнения и итоговые столбцы
 * репозиторий не считает: это показ, и считается он в PHP из этой же матрицы (записка §7).
 * Строку самого смотрящего убирает показ — репозиторий отдаёт все строки и про смотрящего
 * ничего не знает: разность «другой минус мой» возможна только тогда, когда мои числа есть,
 * даже если моей строки в таблице не будет.
 *
 * Что возвращается и почему именно так:
 *
 *   - строки — все музыканты группы с Учёт = 1, включая тех, у кого в показанных периодах нет
 *     ни одной строки занятости. В v2 такого человека в таблице не было вовсе (§7), и пропавший
 *     человек выглядел как сбой, а не как «не работал»;
 *   - столбцы — периоды, в которые группа работала: в периоде, где нет ни одной строки занятости,
 *     показывать нечего. Считается это по всей группе, без отбора по учёту: «группа работала» —
 *     свойство группы, а не отдельного человека;
 *   - рядом с баллами каждой клетки идёт число строк со статусом «ОК» за этот период
 *     (РабочихСтрок). Ноль — это «не работал», и по нему клетка помечается фиолетовым. Пометка
 *     ставится на клетку, а не на строку: в одной строке соседствуют цветные периоды и
 *     фиолетовые. В v2 на это уходило два запроса на клетку; здесь счётчик приходит из той же
 *     группировки, что и баллы, — отсюда три запроса на всю матрицу (четвёртый, суммы
 *     корректировок, бывает только на третьем уровне);
 *   - столбец «корректировка» — только на третьем уровне и только если у группы есть дни
 *     корректировок (как в v2). Сумма берётся за показанный период, а не за все годы сразу:
 *     в v2 фильтра по датам не было вовсе, и это записано расхождением (§6; §13, п. 6).
 *
 * Формула не повторяется текстом: Н, среднее и баллы берутся из PointsSql. Среднее — по дню
 * (оконная форма с PARTITION BY z.Дата), как в дне и в сумме за период: клетка статистики — сумма
 * дневных баллов, и окно обязано остаться дневным. Баллы в запросе не округляются: округляет
 * показ (PointsFormula::roundForDisplay, решение 31).
 *
 * Порядок всё задаёт явно: столбцы по возрастанию периода, строки по фамилии, затем имени.
 * В v2 итоговый запрос шёл без сортировки, и порядок строк не гарантировался вовсе
 * (architecture.md §13, п. 8) — здесь он одинаков на каждом открытии страницы.
 */
final class StatsRepository
{
    /** Уровни взяты из v2 (classPeriod.php): имена те же, значения те же. */
    public const LEVEL_DAYS = 1;
    public const LEVEL_MONTHS = 2;
    public const LEVEL_YEARS = 3;

    /**
     * Короткие названия месяцев — только для подписи столбца второго уровня. Числа и границы
     * периодов остаются датами: подпись — украшение заголовка, а не данные.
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

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Матрица целиком: столбцы, строки, клетки, пометки.
     *
     * `$date` — любая дата внутри нужного периода: для первого уровня из неё берётся месяц, для
     * второго — год, третий уровень её не использует (в v2 параметр был обязателен на всех
     * уровнях, и адреса страниц отличались только им).
     *
     * Если в показанном наборе группа не работала ни разу, столбцов нет вовсе (`periods` пуст,
     * `from` и `to` — пустые строки), но строки на месте: все музыканты группы с Учёт = 1 и
     * пустыми клетками. Пустой набор — не сбой, а «в этом месяце группа не работала»; в v2 такой
     * случай заканчивался фатальной ошибкой.
     *
     * @return array{
     *     level: int,
     *     from: string,
     *     to: string,
     *     periods: list<array{key: string, start: string, end: string, label: string}>,
     *     rows: list<array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *                      РабочихСтрок: array<string, int>, Корректировка: float}>,
     *     correctionDays: int
     * }
     *
     * @throws InvalidArgumentException если уровень не 1, 2 или 3
     */
    public function matrix(string $instrument, int $level, string $date): array
    {
        if (!in_array($level, [self::LEVEL_DAYS, self::LEVEL_MONTHS, self::LEVEL_YEARS], true)) {
            throw new InvalidArgumentException('Неизвестный уровень периода: ' . $level);
        }

        $periods = $this->periods($instrument, $level, $date);
        $musicians = $this->musicians($instrument);

        $from = $periods === [] ? '' : $periods[0]['start'];
        $to = $periods === [] ? '' : $periods[count($periods) - 1]['end'];

        $points = [];
        $working = [];

        if ($periods !== []) {
            foreach ($this->matrixRows($instrument, $level, $from, $to) as $row) {
                $key = self::keyOf((string) $row['Фамилия'], (string) $row['Имя']);
                $period = (string) $row['Период'];

                $points[$key][$period] = (float) $row['Баллы'];
                $working[$key][$period] = (int) $row['РабочихСтрок'];
            }
        }

        $correctionDays = 0;
        $corrections = [];

        if ($level === self::LEVEL_YEARS && $periods !== []) {
            $corrections = $this->corrections($instrument, $from, $to);
            $correctionDays = $corrections['days'];
        }

        $rows = [];
        foreach ($musicians as $musician) {
            $key = self::keyOf($musician[0], $musician[1]);

            $cells = [];
            $workingCells = [];
            foreach ($periods as $period) {
                $cells[$period['key']] = $points[$key][$period['key']] ?? 0.0;
                $workingCells[$period['key']] = $working[$key][$period['key']] ?? 0;
            }

            $rows[] = [
                'Фамилия' => $musician[0],
                'Имя' => $musician[1],
                'Баллы' => $cells,
                'РабочихСтрок' => $workingCells,
                'Корректировка' => $corrections['musicians'][$key] ?? 0.0,
            ];
        }

        return [
            'level' => $level,
            'from' => $from,
            'to' => $to,
            'periods' => $periods,
            'rows' => $rows,
            'correctionDays' => $correctionDays,
        ];
    }

    // ─── Запросы матрицы: столбцы, строки, корректировки ─────────────────────────

    /**
     * Столбцы: периоды, в которые группа работала.
     *
     * Группировка задаётся уровнем (день, месяц, год), а отбор — границами уровня: для месяца и
     * года это календарные границы месяца и года, для третьего уровня границ нет вовсе — берётся
     * весь учётный период группы. Так же считал и v2: набор периодов строился от первой даты
     * группы до последней, а периоды без работы выбрасывались (classPeriodSet.php).
     *
     * @return list<array{key: string, start: string, end: string, label: string}>
     */
    private function periods(string $instrument, int $level, string $date): array
    {
        $bounds = self::levelBounds($level, $date);

        $sql = 'SELECT DISTINCT ' . self::periodKey('z', $level) . ' AS Период'
            . ' FROM Занятость z'
            . ' WHERE z.Инструмент = ?';
        $params = [$instrument];

        if ($bounds !== null) {
            $sql .= ' AND z.Дата BETWEEN ? AND ?';
            $params[] = $bounds[0];
            $params[] = $bounds[1];
        }

        $sql .= ' ORDER BY Период';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $periods = [];
        foreach ($rows as $row) {
            $start = (string) $row['Период'];

            $periods[] = [
                'key' => $start,
                'start' => $start,
                'end' => self::periodEnd($start, $level),
                'label' => self::periodLabel($start, $level),
            ];
        }

        return $periods;
    }

    /**
     * Строки для матрицы: кто из музыкантов группы с Учёт = 1 в какой период сколько работал.
     *
     * Среднее считается оконной функцией по дню (PARTITION BY z.Дата) во вложенном запросе, а
     * суммирование по периодам — снаружи: внутри группировки оконная функция недопустима.
     * Поэтому вложенный запрос сначала считает Н и среднее построчно, внешний — баллы строки,
     * а уже затем сумма баллов по музыканту и периоду.
     *
     * @return list<array<string, mixed>>
     */
    private function matrixRows(string $instrument, int $level, string $from, string $to): array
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
        $key = self::periodKey('i', $level);

        $sql = 'SELECT i.Фамилия AS Фамилия, i.Имя AS Имя, ' . $key . ' AS Период,'
            . ' SUM(' . PointsSql::points('i.Н', 'i.Среднее', 'i.Учёт', 'i.Статус') . ') AS Баллы,'
            . " SUM(CASE WHEN i.Статус = '" . PointsSql::WORKING_STATUS . "' THEN 1 ELSE 0 END)"
            . ' AS РабочихСтрок'
            . ' FROM ('
            . ' SELECT z.Фамилия AS Фамилия, z.Имя AS Имя, z.Дата AS Дата,'
            . '  m.Учёт AS Учёт, z.Статус AS Статус,'
            . '  ' . $unpaid . ' AS Н,'
            . '  ' . $average . ' AS Среднее'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m'
            . '  ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE z.Инструмент = ? AND z.Дата BETWEEN ? AND ? AND m.Учёт = 1'
            . ' ) i'
            . ' GROUP BY i.Фамилия, i.Имя, ' . $key;

        $statement = $this->pdo->prepare($sql);
        $statement->execute([$instrument, $from, $to]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }

    /**
     * Столбец «корректировка» третьего уровня — одним запросом вместе со счётчиком дней.
     *
     * Счётчик дней корректировок (таблица `ДниКорректировок`) и суммы по людям (таблица
     * `Корректировка`) нужны вместе: по первому видно, показывать ли столбец, по вторым — что в
     * нём. Поэтому таблица дней стоит слева, а суммы приклеены к ней: когда корректировок нет,
     * запрос всё равно возвращает одну строку — с числом дней и пустыми людьми. Иначе пустая
     * таблица значений унесла бы с собой и признак «столбец нужен».
     *
     * Фильтр по датам обязателен: в v2 суммы брались по всем годам сразу, и это записано
     * расхождением (§6; §13, п. 6). Соединения `Корректировка` с `ДниКорректировок` здесь нет
     * (только каждая таблица со своими значениями), поэтому разное сравнение строк у этих таблиц
     * запросу не мешает (architecture.md §9).
     *
     * @return array{days: int, musicians: array<string, float>}
     */
    private function corrections(string $instrument, string $from, string $to): array
    {
        $sql = 'SELECT k.Дней AS Дней, c.Фамилия AS Фамилия, c.Имя AS Имя,'
            . ' COALESCE(SUM(c.Баллы), 0) AS Баллы'
            . ' FROM ('
            . ' SELECT COUNT(*) AS Дней FROM ДниКорректировок WHERE Инструмент = ?'
            . ' ) k'
            . ' LEFT JOIN Корректировка c ON c.Инструмент = ? AND c.Дата BETWEEN ? AND ?'
            . ' GROUP BY k.Дней, c.Фамилия, c.Имя';

        $statement = $this->pdo->prepare($sql);
        $statement->execute([$instrument, $instrument, $from, $to]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $days = 0;
        $musicians = [];

        foreach ($rows as $row) {
            $days = (int) $row['Дней'];

            if ($row['Фамилия'] === null) {
                continue;
            }

            $key = self::keyOf((string) $row['Фамилия'], (string) $row['Имя']);
            $musicians[$key] = (float) $row['Баллы'];
        }

        return ['days' => $days, 'musicians' => $musicians];
    }

    /**
     * Все музыканты группы с Учёт = 1 — тот состав, что обязан быть в таблице целиком.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function musicians(string $instrument): array
    {
        $statement = $this->pdo->prepare(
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

    // ─── Уровни, границы и подписи ───────────────────────────────────────────────

    /**
     * Границы уровня по дате: месяц для первого уровня, год для второго. У третьего уровня
     * границ нет — это весь учётный период группы, и его начало с концом задаёт сама база
     * (первая и последняя дата, в которые группа работала).
     *
     * @return array{0: string, 1: string}|null
     */
    private static function levelBounds(int $level, string $date): ?array
    {
        if ($level === self::LEVEL_DAYS) {
            $day = new DateTimeImmutable($date);

            return [$day->format('Y-m-01'), $day->format('Y-m-t')];
        }

        if ($level === self::LEVEL_MONTHS) {
            $day = new DateTimeImmutable($date);

            return [$day->format('Y-01-01'), $day->format('Y-12-31')];
        }

        return null;
    }

    /**
     * Выражение периода для запроса. Псевдоним подставляет сам класс — имена `z` и `i` заданы
     * в тексте запроса, а не приходят снаружи, поэтому проверять их нечего.
     */
    private static function periodKey(string $alias, int $level): string
    {
        if ($level === self::LEVEL_DAYS) {
            return $alias . '.Дата';
        }

        $format = $level === self::LEVEL_MONTHS ? '%Y-%m-01' : '%Y-01-01';

        return "DATE_FORMAT($alias.Дата, '" . $format . "')";
    }

    /** Последний день периода: у дня он сам, у месяца — конец месяца, у года — 31 декабря. */
    private static function periodEnd(string $start, int $level): string
    {
        if ($level === self::LEVEL_DAYS) {
            return $start;
        }

        $day = new DateTimeImmutable($start);

        return $level === self::LEVEL_MONTHS ? $day->format('Y-m-t') : $day->format('Y-12-31');
    }

    /** Подпись столбца: число дня, короткое имя месяца или год. */
    private static function periodLabel(string $start, int $level): string
    {
        if ($level === self::LEVEL_DAYS) {
            return (string) (int) substr($start, 8, 2);
        }

        if ($level === self::LEVEL_MONTHS) {
            $month = (int) substr($start, 5, 2);

            return self::MONTH_LABELS[$month] ?? (string) $month;
        }

        return substr($start, 0, 4);
    }

    /** Ключ строки — фамилия и имя: различаются нулевым байтом, чтобы не слепить «Иванов А.» и «Иванов А». */
    private static function keyOf(string $surname, string $name): string
    {
        return $surname . "\x00" . $name;
    }
}
