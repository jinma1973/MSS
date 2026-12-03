<?php
declare(strict_types=1);

namespace App\Domain\Day;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Состояние дня: одно правило на календарь месяца и на экран дня (записка, §4 и §5).
 *
 * В v2 это правило было записано дважды и по-разному: календарь смотрел только строку таблицы
 * «Дни», не глядя на занятость, а экран дня соединял день с занятостью и выводил «Выходной»
 * или «Нет данных» по возрасту даты. Отсюда состояния календаря и экрана могли расходиться.
 * Здесь правило одно, и потому оно вынесено из обоих экранов в домен.
 *
 * Состояний пять: оплаченный рабочий день, рабочий день, выходной день, «данных нет»
 * и «вне учётного периода». Решают их три вещи:
 *
 *   1. Работа — есть ли в этот день строки занятости (считанные тем же соединением, что
 *      и таблица дня на просмотре). Работающий день не бывает выходным, норма при этом не нужна.
 *   2. Норма оплаты из строки дня: больше нуля — день оплаченный.
 *   3. Возраст даты и границы учёта группы — для дня без работы.
 *
 * Границы учёта: дата раньше первой даты группы — «вне учёта» (в клетке календаря приглушена
 * и слова не получает, на экране дня читается как «Данных нет»). У группы без дней границ нет
 * вовсе, поэтому «вне учёта» не наступает никогда: пустая группа — это не группа со странными
 * датами, а группа, у которой учёт ещё не начат (architecture.md, §13, п. 47).
 *
 * Возраст даты: пустой день старше порога «нет данных» — выходной. Порог — настройка, по умолчанию
 * пять дней, и граница считается в точности как в v2: выходным становится день, для которого
 * «сегодня минус порог >= дата», то есть пятый день назад и старше. Ровно на границе — уже
 * выходной; это проверяется отдельным случаем, потому что на единицу тут ошибиться проще всего.
 *
 * Состояния «работа» и «вне учёта» не пересекаются по построению: работа требует строки в таблице
 * «Дни», а первая дата группы — это MIN по той же таблице. Будущая дата отдельного состояния
 * не имеет: без записей это «Данных нет», с записями — обычный рабочий день (решено заказчиком
 * 02.12.2026).
 *
 * Ничего не подставляется молча: дата не в формате, несуществующая дата (30 февраля) или
 * отрицательный порог — исключение. Это ошибка вызова, а не данные заказчика.
 */
final class DayState
{
    /** Есть работа и норма оплаты больше нуля. */
    public const PAID = 'paid';

    /** Есть работа, нормы оплаты нет (или она нулевая). */
    public const WORKING = 'working';

    /** Работы нет, дата не младше порога «нет данных». */
    public const DAY_OFF = 'day_off';

    /** Работы нет, дата младше порога «нет данных». */
    public const NO_DATA = 'no_data';

    /** Работы нет, дата раньше первой даты группы. */
    public const OUT_OF_RANGE = 'out_of_range';

    /**
     * Состояние дня.
     *
     * @param bool        $worked      есть ли в этот день строки занятости (то, что покажет экран дня)
     * @param float|null  $norm        норма оплаты из строки дня, NULL — если нормы нет
     * @param string      $date        дата дня, ГГГГ-ММ-ДД
     * @param string      $today       сегодняшняя дата, ГГГГ-ММ-ДД
     * @param int         $noDataDays  порог «нет данных» из настроек
     * @param string|null $firstDate   первая дата группы, NULL — если у группы нет дней
     */
    public static function of(
        bool $worked,
        ?float $norm,
        string $date,
        string $today,
        int $noDataDays,
        ?string $firstDate
    ): string {
        self::assertDate($date, 'дата дня');
        self::assertDate($today, 'сегодняшняя дата');

        if ($firstDate !== null) {
            self::assertDate($firstDate, 'первая дата группы');
        }

        if ($noDataDays < 0) {
            throw new InvalidArgumentException('Порог «нет данных» не может быть отрицательным: ' . $noDataDays);
        }

        if ($worked) {
            return $norm !== null && $norm > 0.0 ? self::PAID : self::WORKING;
        }

        if ($firstDate !== null && $date < $firstDate) {
            return self::OUT_OF_RANGE;
        }

        // Даты в формате ГГГГ-ММ-ДД сравниваются посимвольно так же, как идут по календарю.
        $boundary = (new DateTimeImmutable($today))->modify('-' . $noDataDays . ' days')->format('Y-m-d');

        return $date <= $boundary ? self::DAY_OFF : self::NO_DATA;
    }

    /**
     * Подпись состояния для клетки календаря (записка, §5). У даты вне учёта подписи нет:
     * она приглушена и словом не подписана — как в v2.
     */
    public static function label(string $state): ?string
    {
        return match ($state) {
            self::PAID, self::WORKING => 'Рабочий день',
            self::DAY_OFF => 'Выходной день',
            self::NO_DATA => 'Данных нет',
            self::OUT_OF_RANGE => null,
            default => throw new InvalidArgumentException('Неизвестное состояние дня: «' . $state . '»'),
        };
    }

    /**
     * Слово о состоянии на экране дня (записка, §4). Рабочий день слова не получает — он виден
     * по таблице, как и в v2. Дата вне учёта читается здесь как «Данных нет»: слова «вне периода»
     * заказчик на экране дня не видел.
     */
    public static function screenLabel(string $state): ?string
    {
        return match ($state) {
            self::PAID, self::WORKING => null,
            self::DAY_OFF => 'Выходной день',
            self::NO_DATA, self::OUT_OF_RANGE => 'Данных нет',
            default => throw new InvalidArgumentException('Неизвестное состояние дня: «' . $state . '»'),
        };
    }

    /**
     * Класс слова о состоянии на экране дня (записка, §4): им красится абзац вместо таблицы.
     *
     * Класс отдельный от cssClass, и это не дублирование: в v2 абзац красился классами
     * `day_off` и `no_data` (show_day.php, classShowDayTable.php), а приглушённый
     * `out_of_range_date` был правилом только для ссылок календаря, и на абзаце он не значил
     * бы ничего. У рабочего дня слова нет, поэтому и класса нет.
     */
    public static function wordClass(string $state): ?string
    {
        return match ($state) {
            self::PAID, self::WORKING => null,
            self::DAY_OFF => 'day_off',
            self::NO_DATA, self::OUT_OF_RANGE => 'no_data',
            default => throw new InvalidArgumentException('Неизвестное состояние дня: «' . $state . '»'),
        };
    }

    /**
     * Класс клетки календаря: цвета и подписи взяты из v2 (записка, §5). У рабочего дня класса нет —
     * в v2 он тоже ничем не выделялся.
     */
    public static function cssClass(string $state): string
    {
        return match ($state) {
            self::PAID => 'day_paid',
            self::WORKING => '',
            self::DAY_OFF => 'day_off',
            self::NO_DATA => 'no_data',
            self::OUT_OF_RANGE => 'out_of_range_date',
            default => throw new InvalidArgumentException('Неизвестное состояние дня: «' . $state . '»'),
        };
    }

    /**
     * Существующая дата в формате ГГГГ-ММ-ДД?
     *
     * Разбор с проверкой обратным переводом: 30 февраля PHP молча переносит на 2 марта, поэтому
     * «2026-02-30» ловится сравнением с тем же форматом, а не только разбором.
     *
     * Нужна тем, кому нужен не исключение, а ответ: дата и месяц из адреса страницы приходят
     * от человека, и чужое значение — это 404 со списком групп, а не ошибка кода. Пятьсотую
     * за опечатку в адресе экран дня не показывает.
     */
    public static function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function assertDate(string $value, string $what): void
    {
        if (!self::isDate($value)) {
            throw new InvalidArgumentException($what . ' задаётся строкой ГГГГ-ММ-ДД: получено «' . $value . '»');
        }
    }
}
