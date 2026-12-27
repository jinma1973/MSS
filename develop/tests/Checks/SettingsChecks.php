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
 * Проверки настроек-правил: шаг 4 плана (sql-layer/11), architecture.md §16 и вопрос 5
 * в sql-layer/12.
 *
 * Настройка — это правило, от которого зависит поведение экрана: порог «нет данных» (сколько дней
 * назад пустой день ещё «Нет данных»), первый день недели в календаре, шаг минут, окно правки,
 * знаков после запятой, сдвиг дня и запись даты на экране. Такое правило нельзя ни держать
 * в тексте запроса, ни оставлять без границ: «порог = пять» вместо 5, «первый день недели = 0»
 * или шаг минут 7 должны быть отклонены словами, а не падением страницы.
 *
 * Настройки бывают двух видов, и проверяются оба: число с границами — и, у шага минут, с
 * делимостью часа — и слово из закрытого списка (запись даты на экране). Вид настройки — её место
 * в описании (§16), и здесь он не переписывается, а спрашивается у описания: choices().
 *
 * Проверяется четыре вещи, и все четыре — без выдумывания данных:
 *
 *   1. умолчания из config.php: они есть, они допустимы и равны задокументированным (5 минут шага,
 *      5 дней окна правки, предел денег 10000, 3 знака у баллов и 1 у суммы, 5 дней порога,
 *      понедельник, 12 часов сдвига дня, дд.мм.гггг).
 *      Если config.php на сервер не выложили или выложили старый, видно сразу;
 *   2. границы значений: ноль у порога допустим (граница уже пройдена для любого дня), ноль и
 *      восемь у дня недели — нет; слово вместо числа и пустое значение — нет; шаг минут обязан
 *      делить час без остатка;
 *   3. список допустимых слов у настройки-списка: «дд.мм.гггг» принимается, шаблон PHP («Y-m-d») —
 *      нет: шаблон, набранный в настройке, стал бы кодом, а пишет его человек;
 *   4. значение из базы, если оно там есть: оно попадает в те же границы. Недопустимое значение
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

    /** Шаг минут по умолчанию (config.php, §16): в v2 — 5, и он же стоял зашитым в списке минут. */
    private const DEFAULT_MINUTE_STEP = 5;

    /** Окно правки по умолчанию: сегодня и четыре предыдущих дня (§7, в v2 — 5). */
    private const DEFAULT_EDIT_WINDOW_DAYS = 5;

    /**
     * Предел денег по умолчанию: столько рублей — граница оплаты строки дня и обеих норм
     * (§16, решение 122). Число задано нарочно: копия здесь ловит и потерянный ключ в config.php.
     */
    private const DEFAULT_MONEY_LIMIT = 10000;

    /** Знаков после запятой при выводе баллов (§16, в v2 — 3). */
    private const DEFAULT_PRECISION = 3;

    /**
     * Знаков после запятой при выводе суммы за период (§16, решение 127). В v2 у таблицы суммы
     * было три знака, а у диаграммы — один; заказчик захотел у обоих видов одно число, и оно
     * короткое — один знак.
     */
    private const DEFAULT_SUM_PRECISION = 1;

    /** Сдвиг дня по умолчанию: правило v2 «сегодня минус 12 часов» (расхождение 19, §16). */
    private const DEFAULT_DAY_OFFSET = 12;

    /** Запись даты на экране по умолчанию — как в v2: дд.мм.гггг. */
    private const DEFAULT_DATE_FORMAT = 'дд.мм.гггг';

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
        $runner->assertSame(
            self::DEFAULT_MINUTE_STEP,
            $settings->int('input.minute_step'),
            'умолчание шага минут — 5 (config.php)'
        );
        $runner->assertSame(
            self::DEFAULT_EDIT_WINDOW_DAYS,
            $settings->int('input.edit_window_days'),
            'умолчание окна правки — 5 дней (config.php)'
        );
        $runner->assertSame(
            self::DEFAULT_MONEY_LIMIT,
            $settings->int('input.money_limit'),
            'умолчание предела денег — 10000 рублей, и оно одно для оплаты и обеих норм (решение 122)'
        );
        $runner->assertSame(
            self::DEFAULT_PRECISION,
            $settings->int('display.precision'),
            'умолчание знаков после запятой — 3 (config.php)'
        );
        $runner->assertSame(
            self::DEFAULT_SUM_PRECISION,
            $settings->int('display.sum_precision'),
            'умолчание знаков после запятой у суммы за период — 1: одно число на таблицу и диаграмму (решение 127)'
        );
        $runner->assertSame(
            self::DEFAULT_DAY_OFFSET,
            $settings->int('calendar.day_offset'),
            'умолчание сдвига дня — 12 часов, как в v2 (config.php)'
        );
        $runner->assertSame(
            self::DEFAULT_DATE_FORMAT,
            $settings->text('calendar.date_format'),
            'умолчание записи даты — дд.мм.гггг (config.php)'
        );

        // Значение читается словом (text), а не числом: среди настроек есть выбор из списка —
        // запись даты, — и перевод её в число дал бы ноль и «не из списка» на исправной настройке.
        foreach (Settings::keys() as $key) {
            $problem = Settings::check($key, $settings->text($key));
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

        // Шаг минут обязан делить час без остатка: из шага 7 выходят минуты 0, 7, … 56, и ни один
        // час целиком ими не записать — форма предлагала бы время, которого не бывает.
        $runner->assertNull(
            Settings::check('input.minute_step', '60'),
            'шаг 60 допустим: тогда минуты всегда ноль'
        );
        $runner->assertTrue(
            Settings::check('input.minute_step', '7') !== null,
            'шаг 7 отклоняется: он не делит час без остатка'
        );
        $runner->assertTrue(
            Settings::check('input.minute_step', '0') !== null,
            'нулевой шаг отклоняется: списка минут из него не выйдет'
        );
        $runner->assertTrue(
            Settings::check('input.minute_step', '61') !== null,
            'шаг больше часа отклоняется'
        );

        // Окно правки: ноль — «править можно только сегодня» (§16).
        $runner->assertNull(
            Settings::check('input.edit_window_days', '0'),
            'окно правки 0 допустимо: правится только сегодняшний день'
        );
        $runner->assertTrue(
            Settings::check('input.edit_window_days', '-1') !== null,
            'отрицательное окно правки отклоняется'
        );

        // Предел денег: целое от 2 до 999999. Левая граница не единица: предел 1 запретил бы
        // всякую оплату вообще — поле стало бы бесполезным, а не строгим. Правая — не больше
        // миллиона: столько рублей за час не берут, и опечатка с лишним нулём должна быть видна
        // сразу, а не на экране дня.
        $runner->assertNull(
            Settings::check('input.money_limit', '2'),
            'предел 2 допустим: наименьшее число, за которым ещё стоит выбор'
        );
        $runner->assertNull(
            Settings::check('input.money_limit', '999999'),
            'предел 999999 допустим: граница включена'
        );
        $runner->assertTrue(
            Settings::check('input.money_limit', '1') !== null,
            'предел 1 отклоняется: он запретил бы всякую оплату'
        );
        $runner->assertTrue(
            Settings::check('input.money_limit', '1000000') !== null,
            'предел больше миллиона отклоняется: похоже на опечатку'
        );
        $runner->assertTrue(
            Settings::check('input.money_limit', '0') !== null,
            'нулевой предел отклоняется: тогда не проходит ни одна оплата'
        );
        $runner->assertTrue(
            Settings::check('input.money_limit', '10000.5') !== null,
            'дробный предел отклоняется: предел — целое число рублей'
        );

        // Знаков после запятой: от 0 до 6 — ровно до шести округляется среднее, по которому
        // считаются баллы (PointsFormula::AVERAGE_PRECISION), и седьмой знак не показывал бы
        // нового.
        $runner->assertNull(
            Settings::check('display.precision', '0'),
            'ноль знаков допустим: баллы печатаются целыми'
        );
        $runner->assertNull(
            Settings::check('display.precision', '6'),
            'шесть знаков допустимы'
        );
        $runner->assertTrue(
            Settings::check('display.precision', '7') !== null,
            'седьмой знак отклоняется'
        );

        // У суммы за период своё число знаков, и границы у него те же (решение 127): правило
        // «до шести знаков» — про округление среднего, а оно одно и для суммы с периодом.
        $runner->assertNull(
            Settings::check('display.sum_precision', '0'),
            'ноль знаков у суммы допустим: сумма печатается целой'
        );
        $runner->assertNull(
            Settings::check('display.sum_precision', '6'),
            'шесть знаков у суммы допустимы'
        );
        $runner->assertTrue(
            Settings::check('display.sum_precision', '7') !== null,
            'седьмой знак у суммы отклоняется'
        );
        $runner->assertSame(
            Settings::title('display.precision'),
            Settings::title('display.sum_precision'),
            'границы у обеих настроек знаков описаны одинаково: правило у них одно'
        );

        // Сдвиг дня: от 0 (сутки начинаются в полночь) до 23 — сутки целиком назад не сдвигаются.
        $runner->assertNull(
            Settings::check('calendar.day_offset', '0'),
            'нулевой сдвиг дня допустим: сутки начинаются в полночь'
        );
        $runner->assertNull(
            Settings::check('calendar.day_offset', '23'),
            'сдвиг 23 часа допустим'
        );
        $runner->assertTrue(
            Settings::check('calendar.day_offset', '24') !== null,
            'сдвиг в сутки и больше отклоняется: тогда «сегодня» — это всегда вчера'
        );

        // Настройка-список: принимается слово из перечня, а не шаблон PHP. Шаблон, набранный
        // в настройке, стал бы кодом, а набирает его человек: «Y» дало бы вместо даты год.
        $runner->assertNull(
            Settings::check('calendar.date_format', 'дд.мм.гггг'),
            'запись даты из списка принимается'
        );
        $runner->assertNull(
            Settings::check('calendar.date_format', 'гггг-мм-дд'),
            'третья запись даты из списка принимается'
        );
        $runner->assertTrue(
            Settings::check('calendar.date_format', 'Y-m-d') !== null,
            'шаблон PHP вместо слова из списка отклоняется'
        );
        $runner->assertSame(
            'дд.мм.гггг, дд.мм.ггг, гггг-мм-дд',
            implode(', ', Settings::choices('calendar.date_format') ?? []),
            'слова для выбора берутся из описания настройки, а не из шаблона экрана'
        );
        $runner->assertNull(
            Settings::choices('calendar.no_data_days'),
            'у числовой настройки списка слов нет'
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
        // до этого настройки читаются из config.php, а не из базы. Спрашивать таблицу надо ДО
        // чтения: иначе отсутствие таблицы вылетит исключением, и вместо понятной пометки
        // в отчёте будет сбой. Первый прогон падал именно здесь.
        $repository = null;
        if ($pdo !== null && self::hasTable($pdo, 'Настройки')) {
            $repository = new SettingsRepository($pdo);
        }

        $settings = new Settings($config, $repository);

        // Читается словом по той же причине, что и в умолчаниях: среди настроек есть выбор
        // из списка, и числом его значение не прочитать.
        foreach (Settings::keys() as $key) {
            $value = $settings->text($key);
            $runner->assertNull(
                Settings::check($key, $value),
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

        // Строка с ключом, которого нет в описании, — это настройка, которая молча ничего
        // не делает.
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
