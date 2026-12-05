<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;
use PDOStatement;

/**
 * Соединение с секундомером: то же PDO, но каждый запрос отмечается в счётчике (SqlLog).
 *
 * Подкласс, а не обёртка вокруг PDO: соединение уходит в репозитории как PDO, и обёртка
 * потребовала бы менять подписи у всех, кто просит соединение, — при том, что сами они
 * о диагностике ничего не знают и знать не должны.
 *
 * Зачем три метода:
 *
 *   - prepare() — через него идут все запросы приложения. Каждый запрос получает секундомер
 *     в самом объекте (TimedStatement, класс задаётся ATTR_STATEMENT_CLASS): иначе было бы
 *     видно только время отправки, а не выполнения. Время подготовки прибавляется к времени
 *     запроса — это тоже обмен с базой;
 *   - query() и exec() — выполняют запрос внутри себя и объекта запроса наружу не отдают,
 *     поэтому время снимается прямо здесь. Ими пользуются служебные страницы (здоровье
 *     соединения, проверки) и настройка sql_mode при открытии соединения.
 *
 * Счётчик подключается вызовом useLog — сразу после открытия соединения и до первого запроса.
 * Без счётчика (так соединяются проверки и консоль) класс ведёт себя как обычное PDO.
 */
final class TimedPdo extends PDO
{
    private ?SqlLog $log = null;

    /**
     * Подписи как у PDO: от того, кто открывает соединение, подкласс не требует ничего нового.
     *
     * @param array<int, mixed>|null $options
     */
    public function __construct(
        string $dsn,
        ?string $username = null,
        ?string $password = null,
        ?array $options = null,
    ) {
        parent::__construct($dsn, $username, $password, $options);

        // Своими объектами запросов PDO управляет сам, поэтому класс запроса назначается
        // здесь, на соединении: другого места, где это можно сделать, нет.
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TimedStatement::class, []]);
    }

    /** Подключает счётчик. До этого вызова время не снимается: без счётчика секундомер не нужен. */
    public function useLog(SqlLog $log): void
    {
        $this->log = $log;
    }

    /**
     * @param array<int, mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $log = $this->log;

        if ($log === null) {
            return parent::prepare($query, $options);
        }

        $startedAt = hrtime(true);
        $statement = parent::prepare($query, $options);

        if ($statement instanceof TimedStatement) {
            $statement->countWith($log, SqlLog::elapsedSince($startedAt));
        }

        return $statement;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $log = $this->log;

        if ($log === null) {
            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        }

        $startedAt = hrtime(true);

        try {
            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        } finally {
            $log->add($query, SqlLog::elapsedSince($startedAt));
        }
    }

    public function exec(string $statement): int|false
    {
        $log = $this->log;

        if ($log === null) {
            return parent::exec($statement);
        }

        $startedAt = hrtime(true);

        try {
            return parent::exec($statement);
        } finally {
            $log->add($statement, SqlLog::elapsedSince($startedAt));
        }
    }
}
