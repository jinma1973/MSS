<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use App\Domain\Points\PointsFormula;
use InvalidArgumentException;

/**
 * Та же формула баллов, но как часть запроса.
 *
 * Класс ничего не выполняет: он собирает выражения, которые репозитории вставляют
 * в свои запросы. Так формула остаётся в одном месте — иначе она снова разъедется
 * по разным запросам, как это вышло в v2.
 *
 * Правила (записка, §1):
 *
 *   - значения в текст запроса не подставляются никогда: репозитории передают их
 *     заполнителями `?`. Здесь подставляются только имена колонок, и каждое из них
 *     проверяется на вид идентификатора;
 *   - функция UnpayedTime из базы не вызывается;
 *   - точность двойная: норма приводится к DOUBLE, поэтому деление идёт в двойной
 *     точности, а не в DECIMAL с ограниченной шкалой;
 *   - порядок действий как в v2: Время − Оплата / (Норма / 60).
 *
 * Пример употребления в репозитории:
 *
 *   $н = PointsSql::unpaidMinutes('z.Время', 'z.Оплата', 'd.НормаОплаты');
 *   $sql = 'SELECT z.Фамилия, z.Имя, ' . $н . ' AS неоплаченное FROM Занятость z JOIN Дни d ...';
 *
 * Колонки с кириллицей в именах допустимы: недопустимы именованные заполнители
 * с кириллицей, а не имена колонок.
 */
final class PointsSql
{
    /**
     * Значение статуса «работал» берётся у формулы, а не повторяется здесь:
     * один источник — App\Domain\Points\PointsFormula.
     */
    public const WORKING_STATUS = PointsFormula::WORKING_STATUS;

    private function __construct()
    {
    }

    /**
     * Н — неоплаченное время, минуты (дробное).
     *
     * Норма NULL или ≤ 0 либо оплата NULL — Н = Время, как IFNULL(...) вокруг UnpayedTime в v2.
     */
    public static function unpaidMinutes(string $worked, string $payment, string $normPerHour): string
    {
        $worked = self::name($worked);
        $payment = self::name($payment);
        $norm = self::name($normPerHour);

        return 'CASE WHEN ' . $norm . ' IS NULL OR ' . $norm . ' <= 0 OR ' . $payment . ' IS NULL'
            . ' THEN ' . $worked
            . ' ELSE GREATEST(0, ' . $worked . ' - ' . $payment
            . ' / (CAST(' . $norm . ' AS DOUBLE) / ' . PointsFormula::MINUTES_PER_HOUR . '))'
            . ' END';
    }

    /**
     * Условие участия строки в среднем: учитывается и статус «работал».
     */
    public static function counted(string $accounting, string $status): string
    {
        return self::name($accounting) . ' = 1 AND ' . self::name($status) . " = '" . self::WORKING_STATUS . "'";
    }

    /**
     * Среднее неоплаченное время дня. Нет ни одной участвующей строки — NULL, а не ноль.
     *
     * Округляется до AVERAGE_PRECISION знаков, и это не украшение: то же среднее считает PHP,
     * порядок сложения у двух половин разный, и на половине третьего знака расхождение в младшем
     * бите переворачивало показываемые баллы. Округление делает оба числа одним и тем же.
     */
    public static function average(
        string $worked,
        string $payment,
        string $normPerHour,
        string $accounting,
        string $status
    ): string {
        return 'ROUND(' . self::averageAggregate($worked, $payment, $normPerHour, $accounting, $status)
            . ', ' . PointsFormula::AVERAGE_PRECISION . ')';
    }

    /**
     * То же среднее оконной функцией: одно значение на все строки дня.
     *
     * Отдельный метод, а не «average() плюс OVER снаружи»: OVER обязан стоять внутри ROUND —
     * `ROUND(AVG(...) OVER (PARTITION BY Дата), 6)`, — а склейка снаружи дала бы неверный запрос.
     *
     * @param string $partitionBy колонка, по которой считается день (обычно Дата)
     */
    public static function averageOver(
        string $worked,
        string $payment,
        string $normPerHour,
        string $accounting,
        string $status,
        string $partitionBy
    ): string {
        return 'ROUND(' . self::averageAggregate($worked, $payment, $normPerHour, $accounting, $status)
            . ' OVER (PARTITION BY ' . self::name($partitionBy) . ')'
            . ', ' . PointsFormula::AVERAGE_PRECISION . ')';
    }

    /**
     * Само среднее, без округления: общее для свёртки и для оконной формы.
     */
    private static function averageAggregate(
        string $worked,
        string $payment,
        string $normPerHour,
        string $accounting,
        string $status
    ): string {
        return 'AVG(CASE WHEN ' . self::counted($accounting, $status)
            . ' THEN ' . self::unpaidMinutes($worked, $payment, $normPerHour) . ' END)';
    }

    /**
     * Баллы строки. Вне среднего — ровно ноль.
     *
     * @param string $unpaidSql  выражение Н (или ссылка на колонку с ним) — не имя колонки таблицы
     * @param string $averageSql выражение среднего (или ссылка на колонку с ним)
     */
    public static function points(
        string $unpaidSql,
        string $averageSql,
        string $accounting,
        string $status
    ): string {
        return 'CASE WHEN ' . self::counted($accounting, $status)
            . ' THEN (' . self::expression($unpaidSql) . ' - ' . self::expression($averageSql) . ')'
            . ' / ' . PointsFormula::MINUTES_PER_HOUR
            . ' ELSE 0 END';
    }

    /**
     * Колонка «Оплата» на просмотре дня: из нормы, дробная часть округляется до целого.
     * `CAST(... AS SIGNED)` округляет до ближайшего целого, а не отбрасывает — на стороне PHP
     * то же самое делает round(), и числа обязаны совпасть.
     *
     * Нормы нет — NULL: «день не оплачивался» и «оплата ноль» — разные состояния.
     *
     * @param string $unpaidSql выражение Н (или ссылка на колонку с ним)
     */
    public static function paymentOnView(string $worked, string $unpaidSql, string $normPerHour): string
    {
        return 'CAST((' . self::name($worked) . ' - ' . self::expression($unpaidSql) . ')'
            . ' * ' . self::name($normPerHour)
            . ' / ' . PointsFormula::MINUTES_PER_HOUR . ' AS SIGNED)';
    }

    /**
     * Минуты на экране: округление до целого. `CAST(... AS SIGNED)` округляет до ближайшего
     * целого, а не отбрасывает дробную часть — PHP повторяет это тем же round().
     */
    public static function minutesForDisplay(string $unpaidSql): string
    {
        return 'CAST(' . self::expression($unpaidSql) . ' AS SIGNED)';
    }

    /** Баллы на экране: единое округление до трёх знаков — и для таблиц, и для диаграммы. */
    public static function roundForDisplay(string $pointsSql): string
    {
        return 'ROUND(' . self::expression($pointsSql) . ', ' . PointsFormula::DISPLAY_PRECISION . ')';
    }

    /**
     * Имя колонки: `Колонка` или `псевдоним.Колонка`.
     *
     * Подставляется в текст запроса, поэтому проверяется. Это защита от опечатки,
     * а не от чужого ввода: имена приходят из кода слоя, значения — только заполнителями.
     *
     * @throws InvalidArgumentException если это не похоже на имя колонки
     */
    private static function name(string $identifier): string
    {
        if (preg_match(
            '/^[A-Za-zА-Яа-яЁё_][A-Za-zА-Яа-яЁё0-9_]*(\.[A-Za-zА-Яа-яЁё_][A-Za-zА-Яа-яЁё0-9_]*)?$/u',
            $identifier
        ) !== 1) {
            throw new InvalidArgumentException('Не имя колонки: ' . $identifier);
        }

        return $identifier;
    }

    /**
     * Выражение, собранное этим же классом (или ссылка на колонку с ним).
     *
     * Отличие от name(): здесь допустимы скобки, знаки и запятые — то есть результат
     * соседнего метода. Проверяются только опасные последовательности.
     *
     * @throws InvalidArgumentException
     */
    private static function expression(string $sql): string
    {
        if ($sql === '' || str_contains($sql, ';') || str_contains($sql, '--') || str_contains($sql, '/*')) {
            throw new InvalidArgumentException('Недопустимое выражение формулы: ' . $sql);
        }

        return $sql;
    }
}
