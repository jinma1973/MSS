<?php
declare(strict_types=1);

namespace App\Domain\Sum;

use InvalidArgumentException;

/**
 * Диаграмма баллов: геометрия картинки (записка, §6; в v2 — lib/classSummaryTableSVG.php).
 *
 * Числа взяты из v2 буквально и остаются зашитыми: это не настройки заказчика, а размеры
 * картинки, как шрифт или толщина линии. Пятьдесят полос по тридцать пять пикселей — то, что
 * заказчик видел, и менять это без его слова нельзя. Ни одно из этих чисел не должно переехать
 * в таблицу настроек (§16): заказчик не просил крутить высоту полосы.
 *
 * Как устроена картинка (в v2 и здесь): на каждого музыканта полоса высотой 35 пикселей и отступ
 * 5 пикселей, то есть 40 на строку. Внутри полосы — имя из фамилии и имени, растянутое на ширину
 * полосы и потому полупрозрачное (это подпись «на фоне», а не текст), и кружок-указатель, место
 * которого по горизонтали зависит от баллов; баллы напечатаны внутри кружка. Полосы разделены
 * белыми градиентами: указатель и подпись видны только внутри своей полосы, а не поверх соседней.
 *
 * Место указателя считается от минимума и максимума по всем строкам: это не столбики от нуля,
 * а разброс значений. Если все баллы равны, разброс не определён, и v2 брала −1 и 1 — здесь так
 * же (`bounds`): делить на ноль нельзя, а рисовать всем одну и ту же точку бессмысленно.
 *
 * Ширина картинки — 35 пикселей на музыканта: полоса не должна быть длиннее, чем разброс, который
 * на ней показан. При малом числе строк картинка выходит узкой — так было и в v2.
 */
final class PointsDiagram
{
    /** Высота полосы: 35 пикселей работы и 5 пикселей отступа — как в v2. */
    private const ROW_HEIGHT = 35.0;
    private const ROW_MARGIN = 5.0;

    /** Толщина обводки указателя. */
    private const POINTER_WIDTH = 4.0;

    /** Прозрачность подписи с именем: сквозь неё видно полосу. */
    public const NAME_OPACITY = 0.2;

    /** Шрифт подписи и баллов. */
    public const FONT_SIZE = '21pt';

    /** Высота строки с отступом: 40. */
    public static function rowHeight(): float
    {
        return self::ROW_HEIGHT + self::ROW_MARGIN;
    }

    /** Высота самой полосы без отступа: 35 — столько занимает фон строки в разметке. */
    public static function stripHeight(): float
    {
        return self::ROW_HEIGHT;
    }

    /** Полуось кружка по вертикали: (35 − 4) / 2 = 15.5. */
    public static function pointerRadiusY(): float
    {
        return (self::ROW_HEIGHT - self::POINTER_WIDTH) / 2;
    }

    /** Полуось кружка по горизонтали: вдвое больше вертикальной (v2). */
    public static function pointerRadiusX(): float
    {
        return self::pointerRadiusY() * 2;
    }

    /** Ширина кружка: полторы полуоси (v2) — под неё растянуты напечатанные баллы. */
    public static function pointerWidth(): float
    {
        return self::pointerRadiusX() * 1.5;
    }

    /**
     * Толщина обводки кружка: белый контур, которым баллы отделены от полосы. Число нужно
     * разметке (stroke-width), и оно не то же самое, что ширина кружка, под которую растянуты
     * цифры, — в v2 это были две разные величины ($ptr_width и $ptr_w).
     */
    public static function pointerStroke(): float
    {
        return self::POINTER_WIDTH;
    }

    /** Ширина картинки: 35 пикселей на музыканта. */
    public static function width(int $count): float
    {
        return self::ROW_HEIGHT * $count;
    }

    /** Высота картинки: по 40 на строку минус нижний отступ. */
    public static function height(int $count): float
    {
        return max(0.0, $count * self::rowHeight() - self::ROW_MARGIN);
    }

    /** Верх полосы строки. */
    public static function rowTop(int $index): float
    {
        return $index * self::rowHeight();
    }

    /** Середина полосы — центр кружка. */
    public static function centreY(int $index): float
    {
        return self::rowTop($index) + self::ROW_HEIGHT / 2;
    }

    /** Низ полосы: там стоит подпись с именем. */
    public static function nameY(int $index): float
    {
        return self::rowTop($index) + self::ROW_HEIGHT;
    }

    /**
     * Где стоит подпись с баллами: в середине кружка, но ниже его центра — базовой линии отступает
     * от центра на полуось кружка, и цифры встают внутри. В v2 то же число считалось на месте
     * ($ptr_yt в classSummaryTableSVG.php); в v3 это отдельная величина, потому что она нужна
     * разметке: центр кружка для цифр не годится.
     */
    public static function pointsY(int $index): float
    {
        return self::centreY($index) + self::pointerRadiusY();
    }

    /**
     * Разброс значений по строкам.
     *
     * Пустой список — разброса нет вовсе, и границы те же, что у одинаковых значений: картинки
     * на пустом списке не будет (экран печатает слово о пустой группе), но определённый ответ
     * лучше исключения.
     *
     * @param list<float> $points
     * @return array{min: float, max: float}
     */
    public static function bounds(array $points): array
    {
        if ($points === []) {
            return ['min' => -1.0, 'max' => 1.0];
        }

        $min = min($points);
        $max = max($points);

        return $max === $min
            ? ['min' => -1.0, 'max' => 1.0]
            : ['min' => $min, 'max' => $max];
    }

    /**
     * Место указателя строки по горизонтали: от левого края полосы (минимум) до правого
     * (максимум). Формула v2 — ширина полосы без двух полуосей и толщины, умноженная на долю
     * значения в разбросе, плюс полуось и половина толщины: так кружок целиком остаётся внутри
     * полосы, даже когда значение стоит на самом краю.
     *
     * @param array{min: float, max: float} $bounds
     */
    public static function pointerX(int $count, float $points, array $bounds): float
    {
        if ($bounds['max'] === $bounds['min']) {
            throw new InvalidArgumentException(
                'Разброс значений не может быть нулевым: это границы одного значения'
            );
        }

        return (self::width($count) - 2 * self::pointerRadiusX() - self::POINTER_WIDTH)
            * ($points - $bounds['min']) / ($bounds['max'] - $bounds['min'])
            + self::pointerRadiusX() + self::POINTER_WIDTH / 2;
    }

    /** Координата для разметки — два знака: точнее разметка не читается, а файл короче. */
    public static function num(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
