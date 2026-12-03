<?php
declare(strict_types=1);

namespace App\Support\View;

use App\Domain\Points\PointsFormula;
use InvalidArgumentException;

/**
 * Числа на экране: время словами, баллы и рубли (§4, §16).
 *
 * В v2 это было рассыпано по шаблонам: баллы форматировались в одном месте, рубли — в другом,
 * время — через NumeralCase, а кое-где в разметку попадал сырой ответ базы. Итог известен:
 * на экране дня и на графике одно и то же число печаталось по-разному (расхождение 39).
 * Здесь у каждого числа один адрес, и шаблон не решает ничего сам.
 *
 * Округление — не здесь. Сколько знаков показывать, решает PointsFormula
 * (DISPLAY_PRECISION, «Знаков после запятой при выводе» — §16), а целые — запрос
 * (журнал 29: целые числа приходят из базы уже округлёнными). Здесь только запись:
 * запятая как разделитель и знак рубля.
 */
final class Format
{
    /**
     * Время словами, как в v2 (NumeralCase + minutes_to_hours_and_minutes): «2 часа 5 минут».
     * Часы печатаются всегда, даже нулевые, — так было в v2, и «0 часов 15 минут» читается
     * лучше, чем «15 минут» рядом со столбцом часов.
     */
    public static function minutes(int $minutes): string
    {
        if ($minutes < 0) {
            throw new InvalidArgumentException(
                'Время на экране — неотрицательное число минут: получено ' . $minutes
            );
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        $text = self::numeral($hours, 'час', 'часа', 'часов');

        if ($rest > 0) {
            $text .= ' ' . self::numeral($rest, 'минута', 'минуты', 'минут');
        }

        return $text;
    }

    /** Баллы: «1,063». Знаков столько, сколько решил PointsFormula. */
    public static function points(float $points): string
    {
        return number_format(
            PointsFormula::roundForDisplay($points),
            PointsFormula::DISPLAY_PRECISION,
            ',',
            ''
        );
    }

    /**
     * Рубли: «1234₽». Число уже целое по построению (CAST в запросе — журнал 29),
     * поэтому здесь только знак рубля, без второго округления.
     */
    public static function payment(int|float|string|null $rubles): string
    {
        if ($rubles === null || $rubles === '') {
            return '';
        }

        return (int) $rubles . '₽';
    }

    /**
     * Ставка без знака рубля: «Норма оплаты: 1000 ₽/час» — так печатал v2, и знак здесь
     * отдельный, потому что за ним идёт «/час».
     *
     * Отдельный метод, а не payment() без хвоста: у ставки нет случая «оплаты нет» (строка
     * печатается только когда норма больше нуля), зато ставка бывает дробной, а рубли столбца
     * «Оплата» — целые по построению (CAST в запросе — журнал 29). Дробную часть показываем как
     * есть: округлить ставку значило бы показать не ту норму.
     */
    public static function rate(int|float|string|null $rubles): string
    {
        if ($rubles === null || $rubles === '') {
            return '';
        }

        $value = (float) $rubles;

        if ($value === floor($value)) {
            return (string) (int) $value;
        }

        return rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    }

    /** Склонение по русскому правилу v2 (NumeralCase): 1 час, 2 часа, 11 часов, 21 час. */
    private static function numeral(int $count, string $one, string $few, string $many): string
    {
        $rest = $count % 100;

        if ($rest >= 10 && $rest < 20) {
            return $count . ' ' . $many;
        }

        return match ($rest % 10) {
            1 => $count . ' ' . $one,
            2, 3, 4 => $count . ' ' . $few,
            default => $count . ' ' . $many,
        };
    }
}
