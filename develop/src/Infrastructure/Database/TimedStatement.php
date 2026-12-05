<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDOStatement;

/**
 * Запрос с секундомером: время выполнения уходит в счётчик (SqlLog).
 *
 * Класс назначает соединение (PDO::ATTR_STATEMENT_CLASS), а не создаёт его само: объекты
 * запросов PDO делает внутри себя, и подменить их можно только так. По той же причине
 * счётчик и время подготовки приходят сюда от соединения (countWith) — конструктор этого
 * класса не наш, и передать в него аргументы нечем.
 *
 * Время запроса — это «подготовка + выполнение». У native prepares (ATTR_EMULATE_PREPARES
 * выключен) подготовка — отдельный обмен с базой, и пропустить её значит показать не полную
 * цену запроса, а половину. Запрос, выполненный повторно, отмечается второй раз: время
 * подготовки к нему уже не прибавляется (подготовка была одна).
 */
final class TimedStatement extends PDOStatement
{
    private ?SqlLog $log = null;
    private float $prepareMs = 0.0;

    /** Подключает счётчик. До этого вызова время не снимается. */
    public function countWith(SqlLog $log, float $prepareMs): void
    {
        $this->log = $log;
        $this->prepareMs = $prepareMs;
    }

    /**
     * @param array<int|string, mixed>|null $params
     */
    public function execute(?array $params = null): bool
    {
        $log = $this->log;

        if ($log === null) {
            return parent::execute($params);
        }

        $startedAt = hrtime(true);

        // Время снимается и у запроса, который закончился ошибкой: иначе самый дорогой запрос
        // страницы — тот, на котором она упала, — оказался бы единственным невидимым.
        try {
            return parent::execute($params);
        } finally {
            $log->add($this->queryString, $this->prepareMs + SqlLog::elapsedSince($startedAt));
            $this->prepareMs = 0.0;
        }
    }
}
