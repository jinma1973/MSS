<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use App\Domain\Day\DayDraft;
use DateTimeImmutable;
use PDO;
use Throwable;

/**
 * Запись дня: одна транзакция на всю правку и явная отмена при любой беде (записка, §10).
 *
 * Порядок шагов взят у v2 (lib/classDayUpdater.php) буквально, кроме отмены, которой там
 * не было вовсе: строки занятости заменяются целиком, каждый их вариант уходит в архив, то же
 * делается со строкой дня, и последним — статус музыканта в карточке. Пишется всё одной
 * транзакцией, поэтому «полузаписанного» дня не бывает: либо день новый целиком, либо старый
 * без единого изменения. При любой ошибке — отменяем и отдаём беду наверх, в точку входа:
 * она покажет страницу ошибки и запишет причину в журнал сервера (architecture/13).
 *
 * Проверок ввода здесь нет и быть не должно: их делает DaySave до вызова, а сюда приходит
 * разобранная форма (DayDraft). Здесь только запись. Единственное, что этот слой решает сам, —
 * что писать в служебные колонки архива: отметку о редакторе и время правки.
 *
 * Два случая, которые надо различать (записка, §10 п. 9):
 *   - кто-то работал — живые строки дня и строка в `Дни` пишутся заново;
 *   - не работал никто — строки дня удаляются, строка в `Дни` не пишется, и в архиве остаётся
 *     версия дня без единой строки занятости. Это и есть «день обнулён»: по архиву он
 *     отличается от «дня не было» именно так (sql-layer/09).
 */
final class DayWriter
{
    /**
     * Колонки редактора: они есть и у живой строки дня, и у обеих архивных, поэтому список
     * один на все три вставки.
     */
    private const EDITOR_COLUMNS = [
        'ФамилияРедактора',
        'ИмяРедактора',
        'ИнструментРедактора',
        'EditorIP',
        'EditorUserAgent',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Записать день.
     *
     * `$editor` — кто правит, — собирает контроллер из вошедшего (п. 19, DayController::editor):
     * сам DayWriter про вход не знает. Пустые строки в отметке значат «редактор неизвестен» — так
     * бывает там, где контроллер звали без шлюза (прогон, выдуманные случаи). Адрес берётся из
     * заголовка обратного прокси, а не из `REMOTE_ADDR` (sql-layer/10, п. 6).
     *
     * @param string $instrument русское имя группы — так оно записано в «Группы» и во всех строках
     * @param string $date дата дня в виде ГГГГ-ММ-ДД
     * @param array{Фамилия: string, Имя: string, Инструмент: string, Адрес: string, Браузер: string} $editor
     *
     * @throws Throwable запись не состоялась: транзакция отменена, база осталась прежней
     */
    public function write(string $instrument, string $date, DayDraft $draft, array $editor): void
    {
        $moment = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        // Ключ версии — микросекунды числом, как в v2: строка дня и строки занятости одной
        // правки обязаны нести одно и то же значение, иначе версия в архиве рассыплется.
        $timestamp = microtime(true);
        $names = $this->editorNames($editor);

        $this->pdo->beginTransaction();

        try {
            // 1. Строки занятости: прежний вариант уходит целиком, новый встаёт на его место
            //    вместе со своей архивной копией.
            $this->run(
                'DELETE FROM Занятость WHERE Дата = ? AND Инструмент = ?',
                [$date, $instrument]
            );

            foreach ($draft->writeRows() as $row) {
                $this->insertEmployment($instrument, $date, $row);
                $this->insertEmploymentArchive($instrument, $date, $row, $names, $timestamp);
            }

            // 2. Строка дня. Архивная копия пишется всегда — и когда день обнуляют тоже:
            //    без неё от «дня не было» ничего не отличить.
            $this->insertDayArchive($instrument, $date, $draft, $names, $moment, $timestamp);
            $this->run(
                'DELETE FROM Дни WHERE Дата = ? AND Инструмент = ?',
                [$date, $instrument]
            );

            if ($draft->worked()) {
                $this->insertDay($instrument, $date, $draft, $names, $moment, $timestamp);
                // 3. Статус в карточке музыканта — тот, что вписан за этот день (sql-layer/10, п. 5).
                $this->updateCards($instrument, $draft);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            // Отмена — единственное, что здесь можно сделать: причину покажет точка входа.
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Строка занятости на запись.
     *
     * `Время1` — колонка мёртвая: старый код её не заполнял, а нестрогий режим подставлял ноль.
     * Пишем ноль явно: колонка обязательна и умолчания не имеет, а полагаться на настройки
     * сервера нельзя (sql-layer/10, п. 4). `Ставка`, `Баллы` и `Среднее` наоборот остаются
     * на умолчаниях базы: значения для них у нас нет вовсе, и выдуманный ноль испортил бы
     * данные, которые мы не читаем.
     *
     * @param array{Фамилия: string, Имя: string, Статус: string, Время: int, Оплата: int} $row
     */
    private function insertEmployment(string $instrument, string $date, array $row): void
    {
        $this->run(
            'INSERT INTO Занятость (Дата, Фамилия, Имя, Инструмент, Время1, Время, Статус, Оплата)'
            . ' VALUES (?, ?, ?, ?, 0, ?, ?, ?)',
            [$date, $row['Фамилия'], $row['Имя'], $instrument, $row['Время'], $row['Статус'], $row['Оплата']]
        );
    }

    /**
     * Та же строка — в архив, со сведениями о редакторе.
     *
     * @param array{Фамилия: string, Имя: string, Статус: string, Время: int, Оплата: int} $row
     * @param array<string, string> $names
     */
    private function insertEmploymentArchive(
        string $instrument,
        string $date,
        array $row,
        array $names,
        float $timestamp
    ): void {
        $this->run(
            'INSERT INTO АрхивЗанятости (Дата, Фамилия, Имя, Инструмент, Время1, Время, Статус, Оплата,'
            . ' ФамилияРедактора, ИмяРедактора, ИнструментРедактора, Timestamp)'
            . ' VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?)',
            [
                $date, $row['Фамилия'], $row['Имя'], $instrument, $row['Время'], $row['Статус'], $row['Оплата'],
                $names['ФамилияРедактора'], $names['ИмяРедактора'], $names['ИнструментРедактора'], $timestamp,
            ]
        );
    }

    /**
     * Строка дня — живая версия: норма оплаты, комментарий и сведения о правке.
     *
     * @param array<string, string> $names
     */
    private function insertDay(
        string $instrument,
        string $date,
        DayDraft $draft,
        array $names,
        string $moment,
        float $timestamp
    ): void {
        $this->run(
            'INSERT INTO Дни (Дата, Инструмент, НормаОплаты, Комментарий, ФамилияРедактора,'
            . ' ИмяРедактора, ИнструментРедактора, МоментИзменения, Timestamp, EditorIP, EditorUserAgent)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $date, $instrument, $draft->norm(), self::comment($draft->comment()),
                $names['ФамилияРедактора'], $names['ИмяРедактора'], $names['ИнструментРедактора'],
                $moment, $timestamp, $names['EditorIP'], $names['EditorUserAgent'],
            ]
        );
    }

    /**
     * Та же строка дня — в архив. Отличается только именем таблицы: колонки у них одни и те же.
     *
     * @param array<string, string> $names
     */
    private function insertDayArchive(
        string $instrument,
        string $date,
        DayDraft $draft,
        array $names,
        string $moment,
        float $timestamp
    ): void {
        $this->run(
            'INSERT INTO АрхивДней (Дата, Инструмент, НормаОплаты, Комментарий, ФамилияРедактора,'
            . ' ИмяРедактора, ИнструментРедактора, МоментИзменения, Timestamp, EditorIP, EditorUserAgent)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $date, $instrument, $draft->norm(), self::comment($draft->comment()),
                $names['ФамилияРедактора'], $names['ИмяРедактора'], $names['ИнструментРедактора'],
                $moment, $timestamp, $names['EditorIP'], $names['EditorUserAgent'],
            ]
        );
    }

    /**
     * Статус в карточке музыканта: за этот день он у каждого свой, поэтому запрос — на статус,
     * а не на человека (в v2 их было по одному на строку, sql-layer/10 п. 5). Строка дня без
     * работы сюда не доходит: список строк пуст, и менять нечего.
     */
    private function updateCards(string $instrument, DayDraft $draft): void
    {
        /** @var array<string, list<array{0: string, 1: string}>> $byStatus */
        $byStatus = [];

        foreach ($draft->writeRows() as $row) {
            $byStatus[$row['Статус']][] = [$row['Фамилия'], $row['Имя']];
        }

        foreach ($byStatus as $status => $people) {
            $params = [$status, $instrument];
            foreach ($people as $person) {
                $params[] = $person[0];
                $params[] = $person[1];
            }

            $this->run(
                'UPDATE Музыканты SET Статус = ? WHERE Инструмент = ? AND (Фамилия, Имя) IN ('
                . implode(', ', array_fill(0, count($people), '(?, ?)'))
                . ')',
                $params
            );
        }
    }

    /**
     * Сведения о редакторе, готовые к записи.
     *
     * Одно и то же значение уезжает в три таблицы, поэтому подрезается по самой узкой из колонок:
     * это отметка «кто и откуда», и её потеря при подрезке ничего не значит — браузер и адрес
     * узнаются по началу строки. Слова человека так подрезать нельзя, и это правило здесь
     * не нарушается: комментарий под эту подрезку не попадает вовсе — его длину проверяет DaySave
     * и отвергает с понятной ошибкой (sql-layer/10, п. 7).
     *
     * @param array{Фамилия: string, Имя: string, Инструмент: string, Адрес: string, Браузер: string} $editor
     *
     * @return array<string, string>
     */
    private function editorNames(array $editor): array
    {
        $limits = $this->editorLimits();

        $names = [
            'ФамилияРедактора' => $editor['Фамилия'],
            'ИмяРедактора' => $editor['Имя'],
            'ИнструментРедактора' => $editor['Инструмент'],
            'EditorIP' => $editor['Адрес'],
            'EditorUserAgent' => $editor['Браузер'],
        ];

        foreach ($names as $column => $value) {
            $names[$column] = self::fit($value, $limits[$column] ?? null);
        }

        return $names;
    }

    /**
     * Длины колонок редактора — спрошенные у самой базы, а не записанные в коде.
     *
     * Колонки эти старые, их ширину выбирали не мы, а числа в коде рано или поздно разошлись бы
     * с настоящими. Берём меньшую из трёх длин: влезать значение обязано в каждую таблицу.
     * NULL в ответе значит «длина неизвестна» (например, колонка не строковая), и тогда значение
     * пишется как есть.
     *
     * @return array<string, int> имя колонки → длина
     */
    private function editorLimits(): array
    {
        $columns = self::EDITOR_COLUMNS;

        $statement = $this->pdo->prepare(
            'SELECT COLUMN_NAME AS Колонка, MIN(CHARACTER_MAXIMUM_LENGTH) AS Предел'
            . ' FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE()'
            . " AND TABLE_NAME IN ('Дни', 'АрхивДней', 'АрхивЗанятости')"
            . ' AND COLUMN_NAME IN (' . implode(', ', array_fill(0, count($columns), '?')) . ')'
            . ' GROUP BY COLUMN_NAME'
        );
        $statement->execute($columns);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $limits = [];
        foreach ($rows as $row) {
            $limit = $row['Предел'] ?? null;

            if (is_numeric($limit)) {
                $limits[(string) $row['Колонка']] = (int) $limit;
            }
        }

        return $limits;
    }

    /**
     * Значение, влезающее в колонку.
     *
     * @param int|null $limit null — длину узнать не удалось: пишем как есть, пусть решает база
     */
    private static function fit(string $value, ?int $limit): string
    {
        return $limit === null || mb_strlen($value) <= $limit
            ? $value
            : mb_substr($value, 0, $limit);
    }

    /**
     * Комментарий для базы: пустая строка значит «комментария нет», и это NULL, а не ноль знаков
     * — ровно так писал v2, и так различаются «день не оплачивался» и «оплата равна нулю».
     */
    private static function comment(string $comment): ?string
    {
        return $comment === '' ? null : $comment;
    }

    /**
     * @param list<mixed> $params
     */
    private function run(string $sql, array $params): void
    {
        $this->pdo->prepare($sql)->execute($params);
    }
}
