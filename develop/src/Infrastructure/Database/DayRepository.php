<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;

/**
 * День: чтение для просмотра и для правки (записка, §2 и §4).
 *
 * Слой возвращает простые массивы строк — никакой вёрстки внутри. Отсюда три чтения:
 *
 *   - dayRow()     — строка таблицы Дни: норма оплаты, комментарий, кто и когда правил;
 *   - dayForView() — строки дня так, как их видит заказчик: оплата считается из нормы;
 *   - dayForEdit() — те же строки, но оплата показана сырой, как её ввёл человек.
 *
 * Оплата на двух экранах намеренно разная (architecture.md §7, подтверждено заказчиком):
 * просмотр показывает норму за оплаченные часы, правка — то, что человек ввёл. Обе колонки
 * выводятся одной формулой снизу (PointsSql::paymentOnView), чтобы расхождение не выглядело
 * случайным.
 *
 * Формула не повторяется здесь текстом: Н, среднее, баллы и оплата на просмотре берутся
 * из PointsSql — единственного места, где они записаны. Порядок строк задан явно (записка, §1,
 * п. 9): по фамилии и имени.
 */
final class DayRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Строка дня из таблицы Дни.
     *
     * NULL — строки за этот день нет вовсе: это и «выходной», и «нет данных»; различить их
     * помогает календарь (записка, §5), а не этот метод.
     *
     * @return array<string, mixed>|null
     */
    public function dayRow(string $instrument, string $date): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT Дата, Инструмент, НормаОплаты, Комментарий,'
            . ' ФамилияРедактора, ИмяРедактора, ИнструментРедактора, МоментИзменения, Timestamp'
            . ' FROM Дни WHERE Дата = ? AND Инструмент = ? LIMIT 1'
        );
        $statement->execute([$date, $instrument]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * День на просмотре: строки дня с неоплаченным временем, средним, баллами и оплатой из нормы.
     *
     * @return list<array<string, mixed>>
     */
    public function dayForView(string $instrument, string $date): array
    {
        return $this->dayRows($instrument, $date, false);
    }

    /**
     * День на правке: те же строки, но оплата — сырая из базы, без пересчёта.
     *
     * @return list<array<string, mixed>>
     */
    public function dayForEdit(string $instrument, string $date): array
    {
        return $this->dayRows($instrument, $date, true);
    }

    /**
     * Строки дня одним запросом: Н и среднее считаются во внутренней выборке, а оплата и баллы —
     * во внешней, потому что псевдоним Н в том же списке столбцов уже не виден.
     *
     * Среднее — оконное (ROUND(AVG(...) OVER (PARTITION BY z.Дата), 6)): один запрос вместо
     * временной таблицы с отдельным проходом по дню. Оконную форму собирает PointsSql::averageOver.
     *
     * Баллы отдаются как есть, без округления: округляет показ, в PHP (PointsFormula::roundForDisplay).
     * Округлять их в запросе нельзя — ROUND(x, 3) в MariaDB для чисел с плавающей точкой берёт
     * правило из библиотеки C («к чётному») и на ровно половине третьего знака даёт 1,062 там,
     * где PHP и v2 дают 1,063.
     *
     * @return list<array<string, mixed>>
     */
    private function dayRows(string $instrument, string $date, bool $rawPayment): array
    {
        $unpaid = PointsSql::unpaidMinutes('z.Время', 'z.Оплата', 'd.НормаОплаты');
        $average = PointsSql::averageOver(
            'z.Время',
            'z.Оплата',
            'd.НормаОплаты',
            'm.Учёт',
            'z.Статус',
            'z.Дата'
        );
        $payment = $rawPayment
            ? 'ВведённаяОплата'
            : PointsSql::paymentOnView('Время', 'Н', 'НормаОплаты');

        $sql = 'SELECT Фамилия, Имя, Учёт, Статус, Время,'
            . ' ' . $payment . ' AS Оплата,'
            . ' ' . PointsSql::minutesForDisplay('Н') . ' AS НеоплаченноеВремя,'
            . ' ' . PointsSql::points('Н', 'Среднее', 'Учёт', 'Статус')
            . ' AS Баллы'
            . ' FROM (SELECT z.Фамилия AS Фамилия, z.Имя AS Имя, m.Учёт AS Учёт,'
            . ' z.Статус AS Статус, z.Время AS Время, z.Оплата AS ВведённаяОплата,'
            . ' d.НормаОплаты AS НормаОплаты,'
            . ' ' . $unpaid . ' AS Н,'
            . ' ' . $average . ' AS Среднее'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m'
            . ' ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE z.Дата = ? AND z.Инструмент = ?) t'
            . ' ORDER BY Фамилия, Имя';

        $statement = $this->pdo->prepare($sql);
        $statement->execute([$date, $instrument]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }
}
