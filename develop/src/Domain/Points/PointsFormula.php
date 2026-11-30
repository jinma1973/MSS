<?php
declare(strict_types=1);

namespace App\Domain\Points;

use InvalidArgumentException;

/**
 * Формула баллов: правила словами и на PHP.
 *
 * Это половина формулы. Вторая половина — App\Infrastructure\Database\PointsSql,
 * тот же расчёт, но как часть запроса. Обе обязаны давать одно и то же; за этим следит
 * App\Tests\Cases\PointsFormulaTest. Если формула когда-нибудь разъедется, тест это поймает —
 * именно расхождение двух формул в v2 и осталось незамеченным.
 *
 * Величины (записка, §1; architecture.md, §6):
 *
 *   Н       = неоплаченное время строки, минуты (дробное);
 *   Среднее = AVG(Н) по строкам дня, у которых Учёт = 1 и Статус = 'ОК';
 *   Баллы   = (Н − Среднее) / 60 для тех же строк, иначе 0.
 *
 * Что здесь закреплено:
 *
 *   - Норма оплаты NULL или ≤ 0 значит «день не оплачивался»: Н = Время.
 *     NULL и 0 — разные вещи, поэтому сравнение идёт с NULL, а не через IF.
 *   - Порядок действий — как в v2: Время − Оплата / (Норма / 60), а не Оплата · 60 / Норма.
 *     Записи эквивалентны, но выбор сделан в пользу той, что стояла в старой системе.
 *   - Считаем точно (двойная точность), округляем при выводе: баллы — до трёх знаков,
 *     минуты и колонка «Оплата» на просмотре дня — отбрасыванием дробной части.
 *   - Ставка не участвует (все равны 1). Сохранённые баллы (Занятость.Баллы, Дни.Среднее)
 *     не читаются: источник истины — расчёт, а не то, что лежит в базе.
 *
 * Функция UnpayedTime из базы не вызывается: у неё параметры объявлены как float,
 * то есть она считает в одинарной точности и расходится с точной арифметикой.
 */
final class PointsFormula
{
    /**
     * Определения, а не настройки: 60 минут в часе и 24 часа в сутках.
     * Это единственные две величины, которые не настраиваются.
     */
    public const MINUTES_PER_HOUR = 60;
    public const HOURS_PER_DAY = 24;
    public const MAX_WORKED_MINUTES = self::HOURS_PER_DAY * self::MINUTES_PER_HOUR;

    /** Шаг ввода минут. В v3 это настройка (architecture.md §16), здесь — значение по умолчанию. */
    public const MINUTE_STEP = 5;

    /**
     * Статус «работал». Список статусов берётся из таблицы Статусы; это значение —
     * часть формулы, а не пункт списка, поэтому живёт здесь, а не в базе.
     */
    public const WORKING_STATUS = 'ОК';

    /** Знаков после запятой при выводе баллов — настройка, здесь значение по умолчанию. */
    public const DISPLAY_PRECISION = 3;

    private function __construct()
    {
    }

    // ─── Проверка ввода ────────────────────────────────────────────────────────────

    /**
     * Часы 0..24, минуты кратны шагу, и 24 часа возможны только с нулём минут:
     * 24:00 — это верхняя граница суток, а не «24 часа 5 минут».
     */
    public static function isValidWorkTime(int $hours, int $minutes): bool
    {
        if ($hours < 0 || $hours > self::HOURS_PER_DAY) {
            return false;
        }
        if ($minutes < 0 || $minutes >= self::MINUTES_PER_HOUR) {
            return false;
        }
        if ($minutes % self::MINUTE_STEP !== 0) {
            return false;
        }

        return $hours !== self::HOURS_PER_DAY || $minutes === 0;
    }

    /**
     * Время работы в минутах — то, что ложится в Занятость.Время.
     *
     * @throws InvalidArgumentException если часы или минуты вне правил
     */
    public static function workedMinutes(int $hours, int $minutes): int
    {
        if (!self::isValidWorkTime($hours, $minutes)) {
            throw new InvalidArgumentException(sprintf(
                'Недопустимое время работы: %d:%02d (часы 0..%d, минуты кратны %d, у %d часов минут 0)',
                $hours,
                $minutes,
                self::HOURS_PER_DAY,
                self::MINUTE_STEP,
                self::HOURS_PER_DAY
            ));
        }

        return $hours * self::MINUTES_PER_HOUR + $minutes;
    }

    // ─── Расчёт ───────────────────────────────────────────────────────────────────

    /**
     * Участвует ли строка в среднем: учитывается и статус «работал».
     */
    public static function counted(int $accounting, string $status): bool
    {
        return $accounting === 1 && $status === self::WORKING_STATUS;
    }

    /**
     * Н — неоплаченное время строки, минуты. Точное значение, без округления:
     * отбрасывание дробной части делается при выводе (minutesForDisplay).
     *
     * Норма NULL или ≤ 0 — оплаты нет, Н = Время. Оплата NULL — то же самое.
     */
    public static function unpaidMinutes(
        int $workedMinutes,
        int|float|null $payment,
        int|float|null $normPerHour
    ): float {
        if ($normPerHour === null || $normPerHour <= 0 || $payment === null) {
            return (float) $workedMinutes;
        }

        return max(0.0, $workedMinutes - $payment / ($normPerHour / self::MINUTES_PER_HOUR));
    }

    /**
     * Среднее неоплаченное время дня по строкам, участвующим в среднем.
     *
     * NULL — в дне нет ни одной такой строки: это «нет данных», а не «среднее равно нулю».
     *
     * Ключи строки — те же, что алиасы выборки и имена, которые принимает PointsSql:
     * worked, payment, norm, accounting, status. Словарь общий на обе стороны намеренно:
     * расхождение в именах полей — ровно тот дефект, который в v2 разошёлся молча.
     *
     * @param list<array{worked: int, payment: int|float|null, norm: int|float|null,
     *                   accounting: int, status: string}> $rows
     */
    public static function averageUnpaidMinutes(array $rows): ?float
    {
        $sum = 0.0;
        $count = 0;

        foreach ($rows as $row) {
            if (!self::counted((int) $row['accounting'], (string) $row['status'])) {
                continue;
            }
            $sum += self::unpaidMinutes(
                (int) $row['worked'],
                $row['payment'],
                $row['norm']
            );
            $count++;
        }

        return $count === 0 ? null : $sum / $count;
    }

    /**
     * Баллы строки. Вне среднего (не учитывается или статус не «ОК») — ровно ноль.
     * Сумма баллов по группе за день равна нулю по построению: это отклонения от среднего
     * одного и того же набора строк.
     */
    public static function points(float $unpaidMinutes, ?float $averageUnpaidMinutes, bool $counted): float
    {
        if (!$counted || $averageUnpaidMinutes === null) {
            return 0.0;
        }

        return ($unpaidMinutes - $averageUnpaidMinutes) / self::MINUTES_PER_HOUR;
    }

    /**
     * Колонка «Оплата» на просмотре дня: считается из нормы и неоплаченного времени,
     * дробная часть отбрасывается — ровно то число, которое заказчик видит в старой системе.
     *
     * Нормы нет — NULL: «день не оплачивался» и «оплата ноль» — разные состояния.
     */
    public static function paymentOnView(
        int $workedMinutes,
        float $unpaidMinutes,
        int|float|null $normPerHour
    ): ?int {
        if ($normPerHour === null) {
            return null;
        }

        return (int) (($workedMinutes - $unpaidMinutes) * $normPerHour / self::MINUTES_PER_HOUR);
    }

    // ─── Вывод ────────────────────────────────────────────────────────────────────

    /** Минуты на экране: отбрасывание дробной части, как CAST(... AS SIGNED). */
    public static function minutesForDisplay(float $unpaidMinutes): int
    {
        return (int) $unpaidMinutes;
    }

    /** Баллы на экране: единое округление до трёх знаков — и для таблиц, и для диаграммы. */
    public static function roundForDisplay(float $points): float
    {
        return round($points, self::DISPLAY_PRECISION);
    }
}
