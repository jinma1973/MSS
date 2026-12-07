<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;
use RuntimeException;

/**
 * День: чтение для просмотра и для правки (записка, §2 и §4).
 *
 * Слой возвращает простые массивы строк — никакой вёрстки внутри. Отсюда четыре чтения:
 *
 *   - dayRow()     — строка таблицы Дни: норма оплаты, комментарий, кто и когда правил;
 *   - dayForView() — строки дня так, как их видит заказчик: оплата считается из нормы;
 *   - dayForEdit() — те же строки, но оплата показана сырой, как её ввёл человек;
 *   - calendar()   — месяц для календаря: есть ли в дне работа и какая в нём норма (§5).
 *
 * Кроме чтений, здесь одна справка о схеме — `commentLimit()`: сколько знаков помещается
 * в комментарий дня. Её спрашивает сборка записи (DaySave), чтобы длинное слово человека
 * отвергалось с понятной ошибкой, а не сбоем вставки.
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
     * Календарь месяца: строки «Дни» и занятость по дням — два чтения на весь месяц (записка, §5).
     *
     * Возвращаются факты по каждому дню диапазона, а не картинка и не состояние: норма оплаты,
     * если строка в «Дни» есть, и число строк занятости. Состояние (рабочий, выходной, «данных
     * нет») считает DayState: оно зависит от сегодняшней даты, от порога «нет данных» и от границ
     * учёта группы, которых этот слой не знает — и знать не должен (architecture.md §13, п. 47).
     *
     * Занятость считается тем же соединением, что и день на просмотре (занятость → музыканты →
     * день). Иначе календарь мог бы назвать рабочим день, которого экран дня не покажет, — ровно
     * то расхождение, которое было в v2, где календарь занятость не смотрел вовсе.
     *
     * Диапазон — от первой до последней клетки сетки месяца, то есть до 42 дней: хвосты соседних
     * месяцев читаются вместе с числами месяца, потому что клетка есть клетка. Дней, которых нет
     * в «Дни», в ответе не будет: строки занятости без строки дня отсекает соединение.
     *
     * @return array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}> ключ — дата ГГГГ-ММ-ДД, по возрастанию
     */
    public function calendar(string $instrument, string $from, string $to): array
    {
        $days = [];

        $statement = $this->pdo->prepare(
            'SELECT Дата, НормаОплаты FROM Дни WHERE Инструмент = ? AND Дата BETWEEN ? AND ?'
        );
        $statement->execute([$instrument, $from, $to]);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        foreach ($rows as $row) {
            $date = (string) $row['Дата'];
            $days[$date] = [
                'Дата' => $date,
                'НормаОплаты' => self::norm($row['НормаОплаты'] ?? null),
                'Строк' => 0,
            ];
        }

        $statement = $this->pdo->prepare(
            'SELECT z.Дата AS Дата, COUNT(*) AS Строк FROM Занятость z'
            . ' JOIN Музыканты m'
            . ' ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE z.Инструмент = ? AND z.Дата BETWEEN ? AND ?'
            . ' GROUP BY z.Дата ORDER BY z.Дата'
        );
        $statement->execute([$instrument, $from, $to]);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        foreach ($rows as $row) {
            $date = (string) $row['Дата'];
            $days[$date] = [
                'Дата' => $date,
                'НормаОплаты' => $days[$date]['НормаОплаты'] ?? null,
                'Строк' => (int) $row['Строк'],
            ];
        }

        // Даты в формате ГГГГ-ММ-ДД сортируются строками так же, как идут по календарю.
        ksort($days);

        return $days;
    }

    /**
     * Сколько знаков помещается в комментарий дня.
     *
     * Предел спрашивается у базы, а не пишется числом в коде: колонка `Комментарий` заведена
     * ещё в v2, и угаданное число рано или поздно разошлось бы с настоящим. У `Дни` и `АрхивДней`
     * колонка своя, поэтому берём меньшую из двух длин: одно и то же слово уезжает в обе
     * (DayWriter), а влезать обязано в каждую.
     *
     * Знаков, а не байтов: длина колонки в символах, и русская буква — один знак, сколько бы
     * байтов она ни занимала (sql-layer/10, п. 7).
     *
     * @throws RuntimeException колонки в базе нет: предела не узнать, а запись дня без него
     *                            упала бы уже на вставке, без понятного слова человеку
     */
    public function commentLimit(): int
    {
        $statement = $this->pdo->prepare(
            'SELECT MIN(CHARACTER_MAXIMUM_LENGTH) AS Предел, COUNT(*) AS Колонок'
            . ' FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE()'
            . " AND TABLE_NAME IN ('Дни', 'АрхивДней')"
            . " AND COLUMN_NAME = 'Комментарий'"
        );
        $statement->execute();

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        if ($row === false || (int) $row['Колонок'] !== 2 || !is_numeric($row['Предел'])) {
            throw new RuntimeException('Не найти длину колонки «Комментарий» — проверьте схему базы.');
        }

        return (int) $row['Предел'];
    }

    private static function norm(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : (float) $value;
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
