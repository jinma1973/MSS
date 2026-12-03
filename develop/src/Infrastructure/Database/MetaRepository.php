<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;

/**
 * Границы учёта группы: первая и последняя дата её дней (записка, §2).
 *
 * Оба числа берутся по таблице «Дни»: архив читает только экран истории, и границы учёта по нему
 * не считаются. Запрос один — MIN и MAX одной строкой.
 *
 * Если у группы нет ни одной строки в «Дни», обе даты — NULL. В v2 в этом случае подставлялся
 * сегодняшний день (Workspace::get_base_first_date, get_base_last_date), и выходило, что у группы
 * без данных все дни «вне учёта». Пустая группа — это отсутствие границы, а не сегодняшняя дата:
 * решать, что показать человеку, должен экран, а не запрос (sql-layer §1, п. 11).
 *
 * Режима техобслуживания здесь пока нет: он нужен административным экранам (шаг 8 плана), и метод
 * появится вместе с первым экраном, который его спрашивает. В v2 это был SELECT Maintenance
 * FROM Maintenance.
 */
final class MetaRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Границы учёта группы.
     *
     * Оговорки к запросу: GROUP BY не нужен — агрегат без группировки всегда возвращает одну строку,
     * а отличие «строк нет вовсе» от «дата пустая» здесь неразличимо и не требуется: и то и другое
     * значит «границы нет». Даты приходят строками вида ГГГГ-ММ-ДД, и сравнивать их между собой
     * можно как строки — так же, как это делается в базе.
     *
     * @return array{ПерваяДата: string|null, ПоследняяДата: string|null}
     */
    public function dates(string $instrument): array
    {
        $statement = $this->pdo->prepare(
            'SELECT MIN(Дата) AS ПерваяДата, MAX(Дата) AS ПоследняяДата'
            . ' FROM Дни WHERE Инструмент = ?'
        );
        $statement->execute([$instrument]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        if ($row === false) {
            return ['ПерваяДата' => null, 'ПоследняяДата' => null];
        }

        return [
            'ПерваяДата' => self::date($row['ПерваяДата'] ?? null),
            'ПоследняяДата' => self::date($row['ПоследняяДата'] ?? null),
        ];
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
