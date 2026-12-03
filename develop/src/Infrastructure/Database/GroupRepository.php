<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;

/**
 * Группы: три имени одной группы и норма оплаты по умолчанию (записка, §2).
 *
 * Имена полей — те же, что в таблице «Группы», и это намеренно: у группы их три, и придумывать
 * им четвёртое название в коде значит завести второй словарь, в котором легко перепутать русское
 * имя с латиницей. Разница между ними (architecture.md §9):
 *
 *   Инструмент  — русское имя; по нему связаны дни, занятость и музыканты (первичный ключ);
 *   Instrument  — латиница; попадает в адрес страницы, /day/{Instrument}/{date};
 *   Ирм         — родительный падеж множественного числа («скрипок») — для заголовков;
 *   НормаОплаты — норма оплаты группы; NULL и 0 — разные вещи (sql-layer §1, п. 5).
 *
 * Значения приводятся к строке и к float сразу: PDO отдаёт DECIMAL строкой, а строка в арифметике
 * ведёт себя как число только до первой ошибки. NULL нормы остаётся NULL — это не ноль.
 *
 * Поиск идёт по правилам сравнения самой базы (utf8_general_ci): регистр не важен, как и в v2
 * (Instrument::create_from_en искал запросом по Instrument). Адрес с заглавной буквой работал,
 * и ломать это незачем.
 *
 * «Такой группы нет» — здесь не исключение, а null: что сказать человеку, решает контроллер.
 * В v2 на этом месте было исключение InvalidInstrumentEnNameException.
 *
 * Порядок строк задан явно (sql-layer §1, п. 9): по русскому имени. Оно первичный ключ, поэтому
 * порядок устойчив, а экран списка групп при необходимости пересортирует его сам.
 */
final class GroupRepository
{
    /** Столбцы таблицы «Группы» — одни и те же во всех запросах класса. */
    private const COLUMNS = 'Инструмент, Instrument, Ирм, НормаОплаты';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Все группы.
     *
     * @return list<array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}>
     */
    public function all(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM Группы ORDER BY Инструмент'
        );
        $statement->execute();

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $groups = [];
        foreach ($rows as $row) {
            $groups[] = self::group($row);
        }

        return $groups;
    }

    /**
     * Группа по латинице — то, что стоит в адресе страницы.
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    public function byLatin(string $latin): ?array
    {
        return $this->one(
            'SELECT ' . self::COLUMNS . ' FROM Группы WHERE Instrument = ? LIMIT 1',
            $latin
        );
    }

    /**
     * Группа по русскому имени — по нему связаны дни и занятость.
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    public function byRussian(string $russian): ?array
    {
        return $this->one(
            'SELECT ' . self::COLUMNS . ' FROM Группы WHERE Инструмент = ? LIMIT 1',
            $russian
        );
    }

    /**
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    private function one(string $sql, string $name): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$name]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return $row === false ? null : self::group($row);
    }

    /**
     * Строка базы в том виде, в каком её отдаёт слой: строки — строками, норма — числом или NULL.
     *
     * @param array<string, mixed> $row
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}
     */
    private static function group(array $row): array
    {
        $norm = $row['НормаОплаты'] ?? null;

        return [
            'Инструмент' => (string) ($row['Инструмент'] ?? ''),
            'Instrument' => (string) ($row['Instrument'] ?? ''),
            'Ирм' => (string) ($row['Ирм'] ?? ''),
            'НормаОплаты' => $norm === null ? null : (float) $norm,
        ];
    }
}
