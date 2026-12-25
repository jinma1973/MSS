<?php
declare(strict_types=1);

namespace App\Domain\Statistics;

use InvalidArgumentException;

/**
 * Разбивка столбцов статистики на таблицы (записка §7; architecture.md §16).
 *
 * Столбцов у статистики бывает много: в месяце до тридцати одного рабочего дня, в учётном периоде
 * восемь лет. Одна таблица такой ширины не читается и не влезает в экран, поэтому столбцы режутся
 * на блоки — так делала v2 (classStatisticsTable.php, `$maximum_columns = 8`), и так же остаётся
 * здесь. Сколько столбцов в блоке — настройка `statistics.columns_per_table`; в v2 это было число
 * в коде.
 *
 * Блоки выравниваются, а предел — это «не больше», а не «ровно столько»: при двадцати столбцах
 * и пределе 8 получаются три блока по 7, 7 и 6, а не 8, 8 и 4. Правило взято у v2 буквально
 * (`$columns_in_table = ceil(count($all_periods) / ceil(count($all_periods) / $maximum_columns))`),
 * потому что неровный последний блок из одного-двух столбцов выглядит обрывом, а не концом
 * таблицы. Число столбцов при этом одно и то же у всех блоков строки, кроме последнего, — отсюда
 * padding: пустое место в узком блоке, чтобы столбец итога стоял в одном месте по всей высоте.
 *
 * Класс решает ровно одно: где проходят границы блоков, какой диапазон столбцов подписывает блок
 * в сводной подтаблице и сколько пустого места нужно узкому блоку. Ни баллов, ни цветов, ни
 * разметки здесь нет — только нарезка списка, и потому она проверяется на выдуманных периодах,
 * без базы.
 *
 * Границы считаются по порядку столбцов и без пропусков: каждый период попадает ровно в один блок,
 * и блоки идут подряд. Проверка на этом и стоит — «ни один столбец не потерян и не показан дважды».
 *
 * Слов «частичный итог» и «итого» здесь нет: они зависят не от блока, а от того, сколько блоков
 * вышло у экрана. У единственного блока правый столбец — «итого» (он и есть итог по строке),
 * у нескольких все блоки «частичный итог», а «итого» стоит в сводной подтаблице, где столбцами
 * стали сами блоки (решение 124, StatsController). Нарезка об этом знать не может: она видит
 * только столбцы периода, а сводной подтаблицы в ней ещё нет.
 */
final class StatsBlocks
{
    /**
     * Блоки столбцов.
     *
     * @param list<array{key: string, start: string, end: string, label: string}> $periods столбцы в порядке показа
     *
     * @return list<array{columns: list<array{key: string, start: string, end: string, label: string}>,
     *                    range: string, padding: int}>
     *
     * @throws InvalidArgumentException если столбцов в блоке меньше одного
     */
    public static function split(array $periods, int $maxColumns): array
    {
        if ($maxColumns < 1) {
            throw new InvalidArgumentException(
                'Столбцов в таблице статистики — не меньше одного: получено ' . $maxColumns
            );
        }

        $total = count($periods);

        if ($total === 0) {
            return [];
        }

        $perTable = self::perTable($total, $maxColumns);
        $blocks = [];

        for ($first = 0; $first < $total; $first += $perTable) {
            $columns = array_slice($periods, $first, $perTable);

            $blocks[] = [
                'columns' => $columns,
                'range' => self::range($columns),
                'padding' => $perTable - count($columns),
            ];
        }

        return $blocks;
    }

    /**
     * Сколько столбцов кладём в блок: предел, выровненный по числу блоков (v2).
     *
     * При пределе больше числа столбцов получается один блок со всеми столбцами, и дробное деление
     * здесь не мешает: у блока из одного столбца итог тоже один, а лишних блоков не заводится.
     */
    private static function perTable(int $total, int $maxColumns): int
    {
        $blocks = (int) ceil($total / $maxColumns);

        return (int) ceil($total / $blocks);
    }

    /**
     * Подпись блока для сводной таблицы: «3—9», «янв—авг», «2019—2026».
     *
     * Подписи берутся у самих столбцов, а не считаются заново: у дня это число дня, у месяца —
     * короткое имя, у года — год, и второе правило для тех же слов завело бы вторую правду
     * (первая — в запросе, §7). У блока из одного столбца подпись не удваивается.
     *
     * @param list<array{key: string, start: string, end: string, label: string}> $columns
     */
    private static function range(array $columns): string
    {
        $first = (string) $columns[0]['label'];
        $last = (string) $columns[count($columns) - 1]['label'];

        return $first === $last ? $first : $first . '—' . $last;
    }
}
