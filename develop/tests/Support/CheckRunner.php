<?php
declare(strict_types=1);

namespace App\Tests\Support;

use Throwable;

/**
 * Прогон проверок без PHPUnit.
 *
 * Composer на хосте недоступен (architecture.md §1), vendor/ туда не выгрузить,
 * а без vendor/ PHPUnit не запускается. Поэтому проверки выполняются страницей
 * /_tests (architecture.md §5, §12) — тем же набором случаев и с тем же смыслом,
 * только вместо отчёта в консоли получается таблица в браузере.
 *
 * Прогонщик ничего не печатает, не завершает работу и не знает про разметку:
 * он собирает результаты и отдаёт их вызывающему. Случаи живут в классах проверок
 * (tests/Checks), поэтому при появлении Composer их можно обернуть в PHPUnit
 * без переписывания: меняется только способ показа.
 *
 * Сюда же приходит и то, что PHP говорит мимо сверок: предупреждение или замечание
 * становится находкой прогона (решение 137, `watchPhp()`), потому что печать сообщения
 * в отчёт — это не сверка, и числа прогона такого не ловят (§12).
 *
 * Если появится PHPUnit, этот файл не придётся выбрасывать: обёртка на десять строк
 * прогоняет те же проверки и падает на первой ошибке.
 */
final class CheckRunner
{
    /**
     * Раздел отчёта для предупреждений PHP: он идёт последним (решение 137).
     */
    public const PHP_GROUP = 'Предупреждения PHP';

    /**
     * Разряды сообщений PHP, о которых прогон судит, и слова о них в отчёте.
     *
     * Смертельных разрядов (`E_USER_ERROR` и прочих) здесь нет нарочно: они останавливают
     * работу, и вести их должен сам PHP, а не отчёт. Разряд не из этого списка прогон
     * не считает и не перехватывает.
     *
     * @var array<int, string>
     */
    private const PHP_WORDS = [
        E_WARNING => 'Предупреждение PHP',
        E_NOTICE => 'Замечание PHP',
        E_USER_WARNING => 'Предупреждение PHP',
        E_USER_NOTICE => 'Замечание PHP',
        E_DEPRECATED => 'Устаревшее в PHP',
        E_USER_DEPRECATED => 'Устаревшее в PHP',
    ];

    /**
     * @var list<array{group: string, name: string, ok: bool, skipped: bool,
     *                  expected: string, actual: string}>
     */
    private array $results = [];

    private string $group = '';

    /**
     * Сказанное PHP за время прогона: слово о беде, само сообщение и место.
     *
     * @var list<array{word: string, message: string, place: string}>
     */
    private array $php = [];

    private bool $phpWatched = false;

    private bool $phpClosed = false;

    /**
     * Название раздела: следующие проверки попадут в него.
     */
    public function group(string $name): void
    {
        $this->group = $name;
    }

    // ─── Предупреждения PHP ──────────────────────────────────────────────────────

    /**
     * Считать сказанное PHP находкой прогона (решение 137).
     *
     * Заводится до первого случая: сообщение, напечатанное мимо сверок, иначе остаётся
     * незамеченным — так восемь пар предупреждений о незнакомой переменной шаблона
     * (`Undefined variable $statsLink`) прошли прогоном 25.12.2026 при нуле непройденных (§12).
     * Счёт уходит в отчёт своим разделом, последним: каждое сообщение — непройденный случай
     * с текстом беды и местом, а не отдельная строка лога.
     *
     * Берутся разряды из `PHP_WORDS` — предупреждение, замечание, устаревшее — и берутся
     * независимо от настройки хостинга: `error_reporting(E_ALL)` здесь нарочно, иначе
     * `error_reporting` из php.ini решал бы, что видит прогон. Подавленное нарочно (`@`)
     * остаётся в силе: `@` спрашивают затем, чтобы сообщение не считалось, — это довод случая,
     * а не забытое место.
     */
    public function watchPhp(): void
    {
        if ($this->phpWatched) {
            return;
        }

        $this->phpWatched = true;
        error_reporting(E_ALL);

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            $word = self::phpWord($severity);

            if ($word === '') {
                // Разряд, о котором прогон не судит: пусть PHP ведёт себя как всегда.
                return false;
            }

            if ((error_reporting() & $severity) === 0) {
                // Сказано под `@` — этого и хотели.
                return false;
            }

            $this->php[] = [
                'word' => $word,
                'message' => $message,
                'place' => self::phpPlace($file, $line),
            ];

            // Печатать нечего: сообщение уже находка, и о ней говорит отчёт — один раз.
            return true;
        });
    }

    /**
     * Слова о беде по разряду сообщения; пустая строка — «прогон об этом не судит».
     */
    public static function phpWord(int $severity): string
    {
        return self::PHP_WORDS[$severity] ?? '';
    }

    /**
     * Место находки: путь от корня приложения и номер строки — так его видно в записке.
     * Сказанное вне приложения остаётся полным путём: угадывать в нём корень нечего.
     */
    public static function phpPlace(string $file, int $line): string
    {
        if ($file === '') {
            return 'строка ' . $line;
        }

        $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;

        if (str_starts_with($file, $root)) {
            $file = substr($file, strlen($root));
        }

        return $file . ':' . $line;
    }

    /**
     * Закрывает счёт предупреждений: раздел отчёта собирается один раз, сколько бы раз ни
     * спросили итоги, и всегда последним — беду видно после работы.
     */
    private function closePhp(): void
    {
        if ($this->phpClosed || !$this->phpWatched) {
            $this->phpClosed = true;

            return;
        }

        $this->phpClosed = true;
        $group = $this->group;
        $this->group = self::PHP_GROUP;

        if ($this->php === []) {
            // Пустой раздел читается как «проверок не было»: сказано словом, а не молчанием.
            $this->record('Предупреждений PHP нет', true, 'нет', 'нет');
        } else {
            foreach ($this->php as $said) {
                $this->fail($said['word'] . ': ' . $said['place'], $said['message']);
            }
        }

        $this->group = $group;
    }

    // ─── Проверки ────────────────────────────────────────────────────────────────

    public function assertSame(mixed $expected, mixed $actual, string $name): void
    {
        $this->record($name, $expected === $actual, self::format($expected), self::format($actual));
    }

    public function assertEqualsWithDelta(float $expected, float $actual, float $delta, string $name): void
    {
        $this->record(
            $name,
            abs($expected - $actual) <= $delta,
            self::format($expected) . ' (допуск ' . self::format($delta) . ')',
            self::format($actual)
        );
    }

    public function assertTrue(bool $condition, string $name): void
    {
        $this->record($name, $condition, 'да', $condition ? 'да' : 'нет');
    }

    public function assertNull(mixed $value, string $name): void
    {
        $this->record($name, $value === null, 'NULL', self::format($value));
    }

    public function assertNotNull(mixed $value, string $name): void
    {
        $this->record($name, $value !== null, 'не NULL', self::format($value));
    }

    /**
     * Вызов должен закончиться исключением указанного класса.
     */
    public function assertThrows(string $expectedClass, callable $call, string $name): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            $this->record($name, $e instanceof $expectedClass, $expectedClass, $e::class);

            return;
        }

        $this->record($name, false, $expectedClass, 'исключения нет');
    }

    /**
     * Проверка не выполнялась. Это не ошибка: так помечается то, что нельзя
     * проверить в текущем окружении — например, согласие с базой без базы.
     */
    public function skip(string $name, string $reason): void
    {
        $this->results[] = [
            'group' => $this->group,
            'name' => $name,
            'ok' => false,
            'skipped' => true,
            'expected' => '',
            'actual' => $reason,
        ];
    }

    /**
     * Проверка не выполнена из-за сбоя, а не из-за неверного значения.
     */
    public function fail(string $name, string $reason): void
    {
        $this->results[] = [
            'group' => $this->group,
            'name' => $name,
            'ok' => false,
            'skipped' => false,
            'expected' => '',
            'actual' => $reason,
        ];
    }

    // ─── Итоги ───────────────────────────────────────────────────────────────────

    /**
     * @return list<array{group: string, name: string, ok: bool, skipped: bool,
     *                    expected: string, actual: string}>
     */
    public function results(): array
    {
        $this->closePhp();

        return $this->results;
    }

    /**
     * Результаты по разделам, в порядке появления: странице остаётся только показать.
     *
     * @return list<array{group: string, rows: list<array{name: string, ok: bool, skipped: bool,
     *                    expected: string, actual: string}>}>
     */
    public function grouped(): array
    {
        $this->closePhp();

        $groups = [];

        foreach ($this->results as $result) {
            $groups[$result['group']][] = [
                'name' => $result['name'],
                'ok' => $result['ok'],
                'skipped' => $result['skipped'],
                'expected' => $result['expected'],
                'actual' => $result['actual'],
            ];
        }

        $grouped = [];
        foreach ($groups as $name => $rows) {
            $grouped[] = ['group' => (string) $name, 'rows' => $rows];
        }

        return $grouped;
    }

    /**
     * @return array{total: int, passed: int, failed: int, skipped: int}
     */
    public function summary(): array
    {
        $this->closePhp();

        $passed = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($this->results as $result) {
            if ($result['skipped']) {
                $skipped++;
            } elseif ($result['ok']) {
                $passed++;
            } else {
                $failed++;
            }
        }

        return [
            'total' => count($this->results),
            'passed' => $passed,
            'failed' => $failed,
            'skipped' => $skipped,
        ];
    }

    // ─── Служебное ───────────────────────────────────────────────────────────────

    private function record(string $name, bool $ok, string $expected, string $actual): void
    {
        $this->results[] = [
            'group' => $this->group,
            'name' => $name,
            'ok' => $ok,
            'skipped' => false,
            'expected' => $expected,
            'actual' => $actual,
        ];
    }

    /**
     * Значение для показа. Дробные печатаются с запасом знаков: разница между
     * 449,99999999999994 и 450 — как раз то, что нужно увидеть, а не сгладить.
     */
    private static function format(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? 'да' : 'нет';
        }
        if (is_float($value)) {
            $text = rtrim(rtrim(sprintf('%.15F', $value), '0'), '.');

            return $text === '' || $text === '-' ? '0' : $text;
        }
        if (is_string($value)) {
            return $value === '' ? 'пустая строка' : $value;
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE) ?: 'массив';
        }
        if (is_object($value)) {
            // Именем класса, а не `(string)`: на объекте без `__toString` приведение — это `Error`,
            // и страница проверок отвечала 500 вместо того, чтобы показать случай (10.12.2026).
            // Проверка обязана краснеть, а не падать.
            return $value::class;
        }

        return (string) $value;
    }
}
