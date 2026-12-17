<?php
declare(strict_types=1);

namespace App\Domain\Day;

use App\Support\Date\DateText;

/**
 * Окно правки дня: сколько дней назад ещё можно править (architecture.md §7).
 *
 * Правило простое и в v2 было записано в `Workspace::edit_expired()`: править можно сегодня
 * и несколько предыдущих дней. Сколько именно — решает настройка «Дней в окне правки» (§16),
 * и приходит она аргументом: в v2 число стояло зашитым в двух местах. Дальше день «давно прошёл»,
 * и человеку это говорится словами, но **не блокируется**: страница правки работает всё равно.
 * Почему не блокируется — заказчик решил давно (решение 15): пусть лучше день будет
 * исправлен с предупреждением, чем останется неверным.
 *
 * В v2 это же правило стояло в `lib.php` и в `edit_day.php` двумя копиями — здесь один раз.
 *
 * Окно считается в календарных днях, а не в рабочих: «предыдущие» — это страницы календаря,
 * и в v2 было так же (`+P5D` без оглядки на выходные).
 */
final class EditWindow
{
    /** Слово о дне вне окна — словами v2 (`edit_day.php`), дословно. */
    public const MESSAGE = 'Этот день давно прошёл!';

    /**
     * День вне окна правки? Дней в окне — из настройки: сегодня и предыдущие.
     */
    public static function expired(string $date, string $today, int $days): bool
    {
        if (!DateText::isDate($date) || !DateText::isDate($today)) {
            throw new \InvalidArgumentException('Окно правки считается по датам: получено ' . $date . ' и ' . $today);
        }

        return $date < self::firstEditable($today, $days);
    }

    /**
     * Первый день, который ещё можно править: сегодня − (дней в окне − 1).
     */
    public static function firstEditable(string $today, int $days): string
    {
        if (!DateText::isDate($today)) {
            throw new \InvalidArgumentException('Окно правки считается по дате: получено ' . $today);
        }

        return (new \DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
    }

    /**
     * Слово, которое показывается над формой правки, или null — когда день в окне.
     */
    public static function warning(string $date, string $today, int $days): ?string
    {
        return self::expired($date, $today, $days) ? self::MESSAGE : null;
    }
}