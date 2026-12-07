<?php
declare(strict_types=1);

namespace App\Domain\Day;

use InvalidArgumentException;

/**
 * Ввод дня: часы, минуты и время строки в минутах — одно правило на форму и на сохранение
 * (architecture.md §7, sql-layer §10).
 *
 * Правило про час в сутках записано здесь один раз, потому что его читают трое: список часов
 * и минут в форме, перевод «часы + минуты» в минуты при сохранении и проверка того, что
 * человек прислал. В v2 это было в трёх местах и по-разному: список часов шёл циклом до 23,
 * минуты при показе округлялись до пяти, а на сервере стоял только `(int)`. Из-за первого
 * «24 часа» было не выбрать, из-за второго форма молча меняла данные, из-за третьего любое
 * присланное число попадало в базу. Здесь все три случая — одна функция.
 *
 * Что считается правильным вводом:
 *
 *   - часы — целое от 0 до 24 включительно. Двадцать четыре часа — это ровно сутки, и это
 *     определение суток, а не настройка (§16, §13 п. 28): настройкой было бы «сколько часов
 *     в сутках», а такого вопроса у заказчика нет;
 *   - минуты — от 0 до 55 шагом 5. Шаг пока зашит (в v2 тоже был зашит), в списке настроек
 *     он записан как будущая настройка «Шаг минут при вводе» (§16);
 *   - при 24 часах минут быть не может: «24 ч 30 мин» — это не время, а ошибка. Форма держит
 *     это оформлением (поле минут блокируется и обнуляется), сохранение — этой же проверкой.
 *
 * Время строки в минутах — часы × 60 + минуты; обратный перевод (hoursOf, minutesOf) нужен
 * форме: в базе время лежит одним числом, а в форме стоит двумя полями, и раскладывать его
 * должен один код, а не каждый экран по-своему.
 *
 * Значение не по правилу — исключение, а не «поправим молча»: это ошибка вызова, а не данные
 * заказчика. Проверять присланное из формы этой функцией нельзя — для этого есть isValidHours
 * и isValidMinutes, которые отвечают «да» или «нет» и не бросают ничего.
 */
final class DayInput
{
    /** Шаг минут в списке формы и в проверке (записка, §4; §16 — будущая настройка). */
    public const MINUTES_STEP = 5;

    /** Больше суток в дне не бывает: 24 часа — это ровно сутки, а не настройка (§16). */
    public const MAX_HOURS = 24;

    /**
     * Все часы, которые можно выбрать в форме.
     *
     * @return list<int>
     */
    public static function hours(): array
    {
        return range(0, self::MAX_HOURS);
    }

    /**
     * Все минуты, которые можно выбрать в форме: 0, 5, 10 … 55.
     *
     * @return list<int>
     */
    public static function minutes(): array
    {
        return range(0, 60 - self::MINUTES_STEP, self::MINUTES_STEP);
    }

    /**
     * Минуты, возможные при таких часах: при 24 часах — только ноль.
     *
     * @return list<int>
     */
    public static function minutesFor(int $hours): array
    {
        return $hours === self::MAX_HOURS ? [0] : self::minutes();
    }

    public static function isValidHours(int $hours): bool
    {
        return $hours >= 0 && $hours <= self::MAX_HOURS;
    }

    /**
     * Минуты по правилу: кратны шагу, меньше часа, и при полных сутках — только ноль.
     */
    public static function isValidMinutes(int $minutes, int $hours): bool
    {
        if ($hours === self::MAX_HOURS) {
            return $minutes === 0;
        }

        return $minutes >= 0 && $minutes < 60 && $minutes % self::MINUTES_STEP === 0;
    }

    /**
     * Время строки в минутах — то, что лежит в колонке `Занятость.Время`.
     */
    public static function time(int $hours, int $minutes): int
    {
        if (!self::isValidHours($hours) || !self::isValidMinutes($minutes, $hours)) {
            throw new InvalidArgumentException(
                'Время дня задаётся часами 0..' . self::MAX_HOURS . ' и минутами шагом '
                . self::MINUTES_STEP . ': получено ' . $hours . ' ч ' . $minutes . ' мин'
            );
        }

        return $hours * 60 + $minutes;
    }

    /**
     * Часы по времени строки в минутах: 1345 → 22.
     */
    public static function hoursOf(int $time): int
    {
        self::assertTime($time);

        return intdiv($time, 60);
    }

    /**
     * Минуты по времени строки в минутах: 1345 → 25.
     */
    public static function minutesOf(int $time): int
    {
        self::assertTime($time);

        return $time % 60;
    }

    private static function assertTime(int $time): void
    {
        if ($time < 0) {
            throw new InvalidArgumentException('Время строки — неотрицательное число минут: получено ' . $time);
        }
    }
}
