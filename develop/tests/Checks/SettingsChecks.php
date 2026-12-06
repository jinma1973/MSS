<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Infrastructure\Database\SettingsRepository;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Tests\Support\CheckRunner;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Проверки настроек-правил: шаг 4 плана (sql-layer/11), architecture.md §16 и вопрос 5 в sql-layer/12.
 *
 * Настройка — это число, от которого зависит поведение экрана: порог «нет данных» (сколько дней
 * назад пустой день ещё «Данных нет») и первый день недели в календаре. Такое число нельзя ни
 * держать в тексте запроса, ни оставлять без границ: «порог = пять» вместо 5 или «первый день
 * недели = 0» должны быть отклонены словами, а не падением страницы.
 *
 * Проверяется три вещи, и все три — без выдумывания данных:
 *
 *   1. умолчания из config.php: они есть, они допустимы и равны задокументированным (5 дней и
 *      понедельник). Если config.php на сервер не выложили или выложили старый, видно сразу;
 *   2. границы значений: ноль у порога допустим (граница уже пройдена для любого дня), ноль и
 *      восемь у дня недели — нет; слово вместо числа и пустое значение — нет;
 *   3. значение из базы, если оно там есть: оно попадает в те же границы. Недопустимое значение
 *      при этом не роняет страницу — настройка берётся по умолчанию, и это тоже проверяется:
 *      проверка «значение на выходе допустимо» проходит и на испорченной строке в таблице.
 *
 * База нужна только третьей части: первые две выполняются и без неё, поэтому пропуска здесь нет.
 * Config приходит аргументом: умолчания живут в нём, и подменять их копией в проверках значило бы
 * проверять копию.
 */
final class SettingsChecks
{
    /** Сколько дней — умолчание порога «нет данных» (architecture.md §16). */
    private const DEFAULT_NO_DATA_DAYS = 5;

    /** Первый день недели по умолчанию: 1 — понедельник, как в заголовке календаря v2. */
    private const DEFAULT_WEEK_FIRST_DAY = 1;

    /** Столбцов в таблице по умолчанию: v2 classStatisticsTable.php, $maximum_columns = 8. */
    private const DEFAULT_COLUMNS_PER_TABLE = 8;

    /** Предел цветовой шкалы для дней (§16, решение 45): в v2 был 6. */
    private const DEFAULT_COLOR_LIMIT_DAYS = 6;

    /** Предел цветовой шкалы для месяцев и годов: в v2 был 16. */
    private const DEFAULT_COLOR_LIMIT_MONTHS_YEARS = 16;

    public static function run(CheckRunner $runner, ?PDO $pdo, Config $config): void
    {
        $runner->group('Настройки: умолчания и границы');

        try {
            self::defaults($runner, $config);
            self::rules($runner);
            self::stored($runner, $pdo, $config);
        } catch (Throwable $e) {
            $runner->fail('Настройки', 'проверить не удалось: ' . $e->getMessage());
        }
    }

    /**
     * Умолчания из config.php. Без базы: SettingsRepository не передан, значения берутся из файла —
     * так этот класс и ведёт себя, когда таблица настроек пуста.
     */
    private static function defaults(CheckRunner $runner, Config $config): void
    {
        $settings = new Settings($config);

        $runner->assertSame(
            self::DEFAULT_NO_DATA_DAYS,
            $settings->int('calendar.no_data_days'),
            'умолчание порога «нет данных» — 5 дней (config.php)'
        );
        $runner->assertSame(
            self::DEFAULT_WEEK_FIRST_DAY,
            $settings->int('calendar.week_first_day'),
            'умолчание первого дня недели — понедельник (config.php)'
        );
        $runner->assertSame(
            self::DEFAULT_COLUMNS_PER_TABLE,
            $settings->int('statistics.columns_per_table'),
            'умолчание числа столбцов в блоке — 8 (config.php)'
        );
        $runner->assertSame(
            self::DEFAULT_COLOR_LIMIT_DAYS,
            $settings->int('statistics.color_limit_days'),
            'умолчание предела шкалы для дней — 6 (config.php)'
        );
        $runner->assertSame(
            self::DEFAULT_COLOR_LIMIT_MONTHS_YEARS,
            $settings->int('statistics.color_limit_months_years'),
            'умолчание предела шкалы для месяцев и годов — 16 (config.php)'
        );

        foreach (Settings::keys() as $key) {
            $problem = Settings::check($key, (string) $settings->int($key));
            $runner->assertNull($problem, 'умолчание допустимо: ' . $key);
        }
    }

    /**
     * Границы значений. Случаи выбраны по границам, а не по названиям: по обе стороны от каждой.
     */
    private static function rules(CheckRunner $runner): void
    {
        $runner->assertNull(
            Settings::check('calendar.no_data_days', '0'),
            'порог 0 допустим: граница пройдена для любого дня'
        );
        $runner->assertNull(
            Settings::check('calendar.week_first_day', '7'),
            'первый день недели 7 (воскресенье) допустим'
        );
        $runner->assertNull(
            Settings::check('calendar.no_data_days', ' 5 '),
            'пробелы вокруг значения не мешают'
        );

        $runner->assertTrue(
            Settings::check('calendar.no_data_days', '-1') !== null,
            'отрицательный порог отклоняется'
        );
        $runner->assertTrue(
            Settings::check('calendar.no_data_days', '3651') !== null,
            'порог больше десяти лет отклоняется: похоже на опечатку'
        );
        $runner->assertTrue(
            Settings::check('calendar.week_first_day', '0') !== null,
            'нулевого дня недели нет'
        );
        $runner->assertTrue(
            Settings::check('calendar.week_first_day', '8') !== null,
            'восьмого дня недели нет'
        );
        $runner->assertTrue(
            Settings::check('calendar.no_data_days', 'пять') !== null,
            'слово вместо числа отклоняется'
        );
        $runner->assertTrue(
            Settings::check('calendar.no_data_days', '5.0') !== null,
            'дробное число отклоняется: порог — целое число дней'
        );
        $runner->assertTrue(
            Settings::check('calendar.no_data_days', '') !== null,
            'пустое значение отклоняется: это «настройка не задана»'
        );

        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn () => Settings::check('calendar.нет-такой', '1'),
            'неизвестный ключ — ошибка кода, а не пользователя'
        );

        // Статистика: столбцов в таблице — от 1 до 31.
        $runner->assertNull(
            Settings::check('statistics.columns_per_table', '1'),
            'один столбец в таблице допустим'
        );
        $runner->assertNull(
            Settings::check('statistics.columns_per_table', '31'),
            '31 столбец допустим: больше в одном месяце не бывает'
        );
        $runner->assertTrue(
            Settings::check('statistics.columns_per_table', '0') !== null,
            'ноль столбцов отклоняется'
        );
        $runner->assertTrue(
            Settings::check('statistics.columns_per_table', '32') !== null,
            '32 столбца в таблице отклоняются: больше 31 в календарном месяце не помещается'
        );

        // Статистика: предел шкалы для дней — от 1 до 100.
        $runner->assertNull(
            Settings::check('statistics.color_limit_days', '1'),
            'предел шкалы дней 1 допустим'
        );
        $runner->assertTrue(
            Settings::check('statistics.color_limit_days', '0') !== null,
            'нулевой предел шкалы дней отклоняется: деление на ноль'
        );
        $runner->assertTrue(
            Settings::check('statistics.color_limit_days', '101') !== null,
            'предел 101 за день отклоняется: больше ста баллов в день не набирается'
        );

        // Статистика: предел шкалы для месяцев и годов — от 1 до 1000.
        $runner->assertNull(
            Settings::check('statistics.color_limit_months_years', '1'),
            'предел шкалы месяцев 1 допустим'
        );
        $runner->assertTrue(
            Settings::check('statistics.color_limit_months_years', '1001') !== null,
            'предел 1001 за месяц/год отклоняется: больше тысячи баллов не набирается'
        );
    }

    /**
     * Значения из базы: настройка читается оттуда, но остаётся в границах. Проверка проходит и
     * тогда, когда таблица пуста (значения берутся из config.php), и тогда, когда в ней лежит
     * мусор — испорченное значение заменяется умолчанием, о чём пишется в журнал ошибок.
     */
    private static function stored(CheckRunner $runner, ?PDO $pdo, Config $config): void
    {
        // Таблица «Настройки» — новая (architecture.md §9) и на копии может появиться позже кода:
        // до этого настройки читаются из config.php, а не из базы. Спрашивать таблицу надо ДО чтения:
        // иначе отсутствие таблицы вылетит исключением, и вместо понятной пометки в отчёте будет сбой.
        // Проверено прогоном 02.12.2026 — первый прогон падал именно здесь.
        $repository = null;
        if ($pdo !== null && self::hasTable($pdo, 'Настройки')) {
            $repository = new SettingsRepository($pdo);
        }

        $settings = new Settings($config, $repository);

        foreach (Settings::keys() as $key) {
            $value = $settings->int($key);
            $runner->assertNull(
                Settings::check($key, (string) $value),
                'значение на выходе допустимо: ' . $key
            );
        }

        if ($pdo === null) {
            return;
        }

        // Читать из базы нечего, пока таблицы нет. Это не ошибка кода и не ошибка данных:
        // значения берутся из config.php, и это проверено выше. Поэтому случай помечается
        // пропущенным с причиной, по которой сразу ясно, что сделать.
        if ($repository === null) {
            $runner->skip(
                'Настройки в базе',
                'таблицы «Настройки» в базе ещё нет: создаётся правкой из architecture.md §9, '
                . 'до этого значения берутся из config.php (проверено выше)'
            );

            return;
        }

        // Строка с ключом, которого нет в описании, — это настройка, которая молча ничего не делает.
        // Такая строка либо опечатка в ключе, либо настройка, забытая в описании: и то и другое
        // видно здесь одной строкой отчёта.
        $stored = $repository->all();
        $unknown = array_diff(array_keys($stored), Settings::keys());
        $runner->assertSame(
            '',
            implode(' | ', $unknown),
            'в таблице Настройки нет строк с ключами вне описания (' . count($stored) . ' строк)'
        );
    }

    /**
     * Есть ли таблица в текущей базе.
     *
     * Спрашивается через information_schema, а не через `SHOW TABLES LIKE ?`: в SHOW-запросах
     * MariaDB подстановку не принимает и отвечает «syntax error near '?'» — на этом прогон
     * 03.12.2026 и остановился. Обычный SELECT с параметром работает везде и ничего не пишет.
     */
    private static function hasTable(PDO $pdo, string $table): bool
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $statement->execute([$table]);

        return (int) $statement->fetchColumn() > 0;
    }
}
