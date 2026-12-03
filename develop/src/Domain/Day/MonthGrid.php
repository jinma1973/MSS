<?php
declare(strict_types=1);

namespace App\Domain\Day;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Сетка месяца для календаря: какие клетки, на какой день недели попадает первое число,
 * хвосты соседних месяцев (записка, §5).
 *
 * Здесь только арифметика календаря: ни базы, ни сегодняшней даты, ни настроек. Первый день
 * недели приходит сюда числом — его берёт из настроек экран (§16), — поэтому сетку можно
 * проверить на любом месяце любого года, включая февраль високосного года и месяцы,
 * начинающиеся с воскресенья.
 *
 * Длина сетки всегда кратна семи и никогда не больше 42 клеток: пять недель у месяцев,
 * начавшихся ровно с первого дня недели, шесть — у остальных. Соседние месяцы попадают в сетку
 * хвостами, и признак «ВМесяце» отличает своё число от хвоста: в v2 хвост помечался классом
 * another_month, и мы это повторяем (записка, §5).
 *
 * Тихих замен здесь нет: месяц и первый день недели — не данные заказчика, а вход кода, поэтому
 * неверное значение — исключение, а не пустая сетка. Значение из настроек проверено раньше
 * (Settings::check), так что мусор сюда попасть не может; если попал — это ошибка вызова.
 */
final class MonthGrid
{
    /** Первый день недели: 1 — понедельник … 7 — воскресенье (настройка calendar.week_first_day). */
    public const MIN_WEEK_FIRST_DAY = 1;
    public const MAX_WEEK_FIRST_DAY = 7;

    /** Больше 42 клеток в сетке месяца не бывает: шесть недель — предел. */
    public const MAX_CELLS = 42;

    /**
     * Месяц задан строкой ГГГГ-ММ? Тем же правилом проверяется месяц из адреса страницы, чтобы
     * «2026-1» или «декабрь» не превращались молча в другой месяц.
     */
    public static function isMonth(string $value): bool
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1;
    }

    /**
     * Клетки месяца по порядку: дата строкой ГГГГ-ММ-ДД и признак «это число нашего месяца».
     *
     * @return list<array{Дата: string, ВМесяце: bool}>
     */
    public static function cells(string $month, int $weekFirstDay): array
    {
        self::assertWeekFirstDay($weekFirstDay);

        $first = self::firstOfMonth($month);
        $days = (int) $first->format('t');
        $leading = self::leading($first, $weekFirstDay);

        // Длина добирается до целого числа недель: хвост впереди, числа месяца, хвост позади.
        $length = (int) (ceil(($leading + $days) / 7) * 7);
        $cells = [];

        for ($index = 0; $index < $length; $index++) {
            $offset = $index - $leading;
            $cells[] = [
                'Дата' => $first->modify(sprintf('%+d days', $offset))->format('Y-m-d'),
                'ВМесяце' => $index >= $leading && $index < $leading + $days,
            ];
        }

        return $cells;
    }

    private static function firstOfMonth(string $month): DateTimeImmutable
    {
        if (!self::isMonth($month)) {
            throw new InvalidArgumentException(
                'Месяц задаётся строкой ГГГГ-ММ, где месяц — две цифры от 01 до 12: получено «' . $month . '»'
            );
        }

        return new DateTimeImmutable($month . '-01');
    }

    /**
     * Сколько клеток чужого месяца стоит впереди: 0 — если первое число попало ровно на первый
     * день недели.
     */
    private static function leading(DateTimeImmutable $first, int $weekFirstDay): int
    {
        $weekday = (int) $first->format('N');

        return ($weekday - $weekFirstDay + 7) % 7;
    }

    private static function assertWeekFirstDay(int $weekFirstDay): void
    {
        if ($weekFirstDay < self::MIN_WEEK_FIRST_DAY || $weekFirstDay > self::MAX_WEEK_FIRST_DAY) {
            throw new InvalidArgumentException(
                'Первый день недели — число от 1 (понедельник) до 7 (воскресенье): получено '
                . $weekFirstDay
            );
        }
    }
}
