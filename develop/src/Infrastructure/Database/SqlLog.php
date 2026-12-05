<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

/**
 * Счётчик запросов к базе: сколько их было, сколько занял каждый и сколько все вместе
 * (architecture.md §16, «Показ запросов внизу страницы»).
 *
 * Счётчик один на страницу. Его создаёт точка входа (index.php) и отдаёт в две руки:
 * соединению — чтобы было куда записывать, и шаблону каркаса — чтобы было что показать.
 * Тем же классом пользуются проверки (tests/Checks/SqlLogChecks.php).
 *
 * Что именно показывать, решает конфигурация, а не шаблон: две части счётчика независимы.
 *
 *   diagnostics.sql_time    — итог: «Запросов к базе: N, время: X,XXX мс»;
 *   diagnostics.sql_queries — список запросов: текст, как он ушёл в базу, и время каждого.
 *
 * Включённый список не включает итог: это два разных вопроса («сколько всего» и «что именно»),
 * и отвечать на второй, не отвечая на первый, — законное состояние.
 *
 * Когда выключены оба, счётчик не работает вовсе: Connection::create отдаёт обычное соединение,
 * и в пути нет ни этого класса, ни секундомера. Цена выключенной диагностики — ноль.
 *
 * Время складывается только здесь: у каждой записи одно место, где она появляется, и одно место,
 * где считается сумма, — второго итога не бывает (как и второго места, где считается время:
 * секундомер — метод elapsedSince, и им пользуются и соединение, и объект запроса).
 */
final class SqlLog
{
    /** @var list<array{sql: string, ms: float}> записи в порядке выполнения */
    private array $entries = [];

    private float $totalMs = 0.0;

    public function __construct(
        private readonly bool $showTotal = false,
        private readonly bool $showQueries = false,
    ) {
    }

    /** Счётчик работает, когда включён хотя бы один из двух выключателей. */
    public function on(): bool
    {
        return $this->showTotal || $this->showQueries;
    }

    public function showTotal(): bool
    {
        return $this->showTotal;
    }

    public function showQueries(): bool
    {
        return $this->showQueries;
    }

    /**
     * Запись о запросе: текст в том виде, в каком он ушёл в базу (со знаками «?» вместо значений),
     * и время в миллисекундах.
     */
    public function add(string $sql, float $ms): void
    {
        $this->entries[] = ['sql' => $sql, 'ms' => $ms];
        $this->totalMs += $ms;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** Суммарное время всех запросов, миллисекунды. */
    public function totalMs(): float
    {
        return $this->totalMs;
    }

    /**
     * @return list<array{sql: string, ms: float}>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Сколько миллисекунд прошло от метки, взятой hrtime(true).
     *
     * Часы монотонны: перевод системного времени на замер не влияет. Место одно на всё
     * приложение — время снимают и соединение (query, exec, prepare), и объект запроса
     * (execute), а «сколько прошло» должно считаться у них одинаково.
     */
    public static function elapsedSince(int $startedAt): float
    {
        return (hrtime(true) - $startedAt) / 1_000_000;
    }
}
