<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;

/**
 * Настройки из таблицы «Настройки»: пары «ключ — значение», общие для всех групп (architecture.md §16).
 *
 * Таблица отдаётся целиком и одним запросом: настроек десятки, а не тысячи, и «прочитать по имени»
 * означало бы отдельный запрос на каждое обращение, то есть десяток запросов на страницу вместо
 * одного (sql-layer §1, п. 10 — число запросов на экран часть приёмки).
 *
 * Умолчаний и проверок диапазона здесь нет намеренно: умолчания живут в config.php, а проверка —
 * одна на всё приложение, и оба этих дела решает App\Support\Config\Settings. Слой данных только
 * читает таблицу.
 *
 * Пустая таблица — это не «настроек нет», а «все по умолчанию»: восстановление настройки — удалить
 * её строку, и это же описано в architecture.md §16.
 */
final class SettingsRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Все настройки: ключ => значение.
     *
     * Значения — строки: в базе это VARCHAR(255), и приводить их к числам здесь нельзя, иначе
     * испорченное значение («пять») потеряет свой вид раньше, чем его увидит проверка.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        $statement = $this->pdo->prepare('SELECT Ключ, Значение FROM Настройки ORDER BY Ключ');
        $statement->execute();

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $settings = [];
        foreach ($rows as $row) {
            $key = (string) ($row['Ключ'] ?? '');

            if ($key === '') {
                continue;
            }

            $settings[$key] = (string) ($row['Значение'] ?? '');
        }

        return $settings;
    }
}
