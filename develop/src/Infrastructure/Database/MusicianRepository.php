<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;

/**
 * Музыканты группы и словарь статусов (записка, §2).
 *
 * Два чтения, и оба нужны форме правки, а не экрану дня:
 *
 *   - all()       — музыканты группы: фамилия, имя, статус из карточки и признак «считается
 *                   в среднем». По этому списку собирается форма пустого дня: когда в дне
 *                   строк ещё нет, форма показывает всех, кого можно записать;
 *   - statuses()  — статусы из таблицы «Статусы». Не зашиты в код: новый статус добавляется
 *                   правкой схемы, а не правкой кода (sql-layer §1, п. 8). В v2 список был
 *                   зашит массивом в форме, и это расходилось с таблицей.
 *
 * Права (Просмотр, Изменение, Администрирование, Техобслуживание) здесь не читаются: вход
 * и права — шаг 7 плана, и до него им нечего делать в форме правки.
 *
 * Порядок строк задан явно (sql-layer §1, п. 9): по фамилии и имени. Он же — порядок ключа
 * карточки, поэтому порядок устойчив и совпадает с порядком строк дня.
 */
final class MusicianRepository
{
    /** Столбцы таблицы «Музыканты», которые читает форма правки. */
    private const COLUMNS = 'Фамилия, Имя, Статус, Учёт';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Музыканты группы — все, без отсева по учёту: отсев делает форма, и он виден в проверках.
     *
     * @return list<array{Фамилия: string, Имя: string, Статус: string, Учёт: int}>
     */
    public function all(string $instrument): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM Музыканты WHERE Инструмент = ? ORDER BY Фамилия, Имя'
        );
        $statement->execute([$instrument]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $musicians = [];
        foreach ($rows as $row) {
            $musicians[] = [
                'Фамилия' => (string) $row['Фамилия'],
                'Имя' => (string) $row['Имя'],
                'Статус' => (string) $row['Статус'],
                'Учёт' => (int) ($row['Учёт'] ?? 0),
            ];
        }

        return $musicians;
    }

    /**
     * Статусы из таблицы «Статусы» — то, из чего собирается список в форме.
     *
     * Порядок — по алфавиту, как его отдаёт база. Выбранное значение подставляется явно,
     * поэтому порядок списка виден только при раскрытии. Значение по умолчанию («ОК») стоит
     * в списке последним: в v2 он стоял первым, и это было делом зашитого массива, а не правила.
     *
     * @return list<string>
     */
    public function statuses(): array
    {
        $statement = $this->pdo->prepare('SELECT Статус FROM Статусы ORDER BY Статус');
        $statement->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $statuses = [];
        foreach ($rows as $row) {
            $statuses[] = (string) $row['Статус'];
        }

        return $statuses;
    }
}