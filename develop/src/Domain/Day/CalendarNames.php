<?php
declare(strict_types=1);

namespace App\Domain\Day;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Русские названия месяцев и дней недели: подписи календаря и заголовок экрана дня (§4 и §5).
 *
 * Список слов — данные, а не правило, и потому он живёт в одном месте: подписи нужны и клетке
 * календаря («Пн»), и строке навигации по месяцам («октябрь»), и заголовку дня
 * («в понедельник, 7 октября 2019 г.»). В v2 это лежало в двух статических массивах
 * DateTimeFunctions — и первое, что приходилось делать в новом экране, это искать, где же
 * какой падеж. Здесь у падежа своё имя: именительный — для шапки месяца, родительный —
 * для даты, «в понедельник» — для заголовка дня.
 *
 * Слова взяты из v2 буквально (DateTimeFunctions::$month_names_nominative, $month_names_genitive,
 * $days_of_week) — заказчик видит те же подписи, что и в старой системе; меняется только первый
 * день недели, и он в шапке календаря считается по настройке, а не по зашитому «Пн».
 *
 * Дату здесь разбирает не этот класс: правило «дата задана строкой ГГГГ-ММ-ДД» одно на всё
 * приложение и живёт в DayState::isDate. Второй такой проверки рядом с этими словами не будет.
 *
 * Неверный номер месяца или дня недели — исключение, а не пустая строка: это ошибка вызова,
 * а не данные заказчика (даты из адреса проверяются раньше).
 */
final class CalendarNames
{
    /** 1 — январь … 12 — декабрь. Для шапки месяца. */
    public const MONTHS_NOMINATIVE = [
        1 => 'январь',
        2 => 'февраль',
        3 => 'март',
        4 => 'апрель',
        5 => 'май',
        6 => 'июнь',
        7 => 'июль',
        8 => 'август',
        9 => 'сентябрь',
        10 => 'октябрь',
        11 => 'ноябрь',
        12 => 'декабрь',
    ];

    /** Для даты: «7 октября 2019 г.». */
    public const MONTHS_GENITIVE = [
        1 => 'января',
        2 => 'февраля',
        3 => 'марта',
        4 => 'апреля',
        5 => 'мая',
        6 => 'июня',
        7 => 'июля',
        8 => 'августа',
        9 => 'сентября',
        10 => 'октября',
        11 => 'ноября',
        12 => 'декабря',
    ];

    /** 1 — понедельник … 7 — воскресенье, как format('N'). Для шапки календаря. */
    public const WEEKDAYS_SHORT = [
        1 => 'Пн',
        2 => 'Вт',
        3 => 'Ср',
        4 => 'Чт',
        5 => 'Пт',
        6 => 'Сб',
        7 => 'Вс',
    ];

    /** Для заголовка дня: «Работа группы вторых скрипок в понедельник, 7 октября 2019 г.». */
    public const WEEKDAYS_PHRASE = [
        1 => 'в понедельник',
        2 => 'во вторник',
        3 => 'в среду',
        4 => 'в четверг',
        5 => 'в пятницу',
        6 => 'в субботу',
        7 => 'в воскресенье',
    ];

    /** Название месяца для шапки календаря: «октябрь». */
    public static function monthNominative(int $month): string
    {
        return self::MONTHS_NOMINATIVE[$month] ?? throw new InvalidArgumentException(
            'Номер месяца — число от 1 до 12: получено ' . $month
        );
    }

    /** Название месяца для даты: «октября». */
    public static function monthGenitive(int $month): string
    {
        return self::MONTHS_GENITIVE[$month] ?? throw new InvalidArgumentException(
            'Номер месяца — число от 1 до 12: получено ' . $month
        );
    }

    /** Сокращённое название дня недели: «Пн». */
    public static function weekdayShort(int $weekday): string
    {
        return self::WEEKDAYS_SHORT[$weekday] ?? throw self::badWeekday($weekday);
    }

    /** День недели словами: «в понедельник». */
    public static function weekdayPhrase(int $weekday): string
    {
        return self::WEEKDAYS_PHRASE[$weekday] ?? throw self::badWeekday($weekday);
    }

    private static function badWeekday(int $weekday): InvalidArgumentException
    {
        return new InvalidArgumentException(
            'Номер дня недели — число от 1 (понедельник) до 7 (воскресенье): получено ' . $weekday
        );
    }

    /**
     * Форматы даты на экране: слово из настроек → шаблон PHP (§16).
     *
     * Это закрытый список, а не шаблон заказчика: в настройке «Формат даты» выбирают слово
     * из списка, и оно должно читаться человеком («дд.мм.гггг»), а не быть строкой для
     * `DateTime::format` — иначе однажды набранное `Y-m-d` в поле «Формат даты» стало бы кодом.
     * Пара «слово → шаблон» живёт здесь одна, и потому у вопроса «как печатается эта дата?»
     * один ответ на всё приложение (в v2 формат был разным в разных местах).
     */
    private const DATE_FORMATS = [
        'дд.мм.гггг' => 'd.m.Y',
        'дд.мм.ггг' => 'd.m.y',
        'гггг-мм-дд' => 'Y-m-d',
    ];

    /**
     * Дата словами, как в v2 (DateTimeFunctions::date_to_locale_string): «7 октября 2019 г.».
     * День без ведущего нуля — печатался format('j'), и мы это повторяем.
     */
    public static function dateText(string $date): string
    {
        $parsed = self::parse($date);

        return (int) $parsed->format('j')
            . ' ' . self::monthGenitive((int) $parsed->format('n'))
            . ' ' . $parsed->format('Y')
            . ' г.';
    }

    /**
     * Дата числом: «01.01.2026» — формат даты на экране (§16).
     *
     * Формат приходит словом из списка: это выбор из закрытого списка, а не шаблон заказчика
     * (почему так — написано у самой таблицы слов). Это не замена dateText: там дата-фраза
     * с днём недели («7 октября 2019 г.»), здесь — дата в строке периода. Обе записи взяты
     * из v2 буквально: на экране суммы период печатался именно так (`show_sum.php`).
     */
    public static function dateNumeric(string $date, string $format): string
    {
        if (!isset(self::DATE_FORMATS[$format])) {
            throw new InvalidArgumentException(
                'Формат даты — слово из списка («' . implode('», «', array_keys(self::DATE_FORMATS))
                . '»): получено «' . $format . '»'
            );
        }

        return self::parse($date)->format(self::DATE_FORMATS[$format]);
    }

    /** День недели этой даты словами: «в понедельник». */
    public static function dateWeekdayPhrase(string $date): string
    {
        return self::weekdayPhrase((int) self::parse($date)->format('N'));
    }

    private static function parse(string $date): DateTimeImmutable
    {
        // «30 февраля» PHP молча переносит на 2 марта, поэтому проверка — по DayState::isDate,
        // а не по одному разбору строки.
        if (!DayState::isDate($date)) {
            throw new InvalidArgumentException(
                'Дата задаётся строкой ГГГГ-ММ-ДД: получено «' . $date . '»'
            );
        }

        return new DateTimeImmutable($date);
    }
}
