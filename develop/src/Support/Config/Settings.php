<?php
declare(strict_types=1);

namespace App\Support\Config;

use App\Infrastructure\Database\SettingsRepository;
use InvalidArgumentException;
use RuntimeException;

/**
 * Настройки-правила: значение из таблицы «Настройки», а если его там нет — умолчание из config.php.
 *
 * Зачем отдельный класс. Число-правило (порог «нет данных», окно правки, шаг минут) не должно
 * стоять в тексте запроса или в шаблоне (sql-layer §1, п. 11), и у каждой такой настройки обязано
 * быть ровно одно значение по умолчанию и ровно одна проверка допустимости (architecture.md §16;
 * вопрос 5 в sql-layer/12). Поэтому описание настройки — её границы и подпись для человека — лежит
 * в одном месте, в RULES, а значение ищется в двух: сначала строка в таблице «Настройки», потом
 * `settings.<ключ>` в config.php. Ключ один и тот же во всех трёх местах: настройка
 * `calendar.no_data_days` — это строка таблицы с ключом `calendar.no_data_days` и умолчание
 * `settings.calendar.no_data_days`.
 *
 * Что ошибка, а что нет:
 *
 *   - значение в базе недопустимо (слово вместо числа, число вне границ) — ошибка пользователя:
 *     пишем в журнал ошибок и работаем на умолчании, страница открывается;
 *   - умолчание в config.php недопустимо или его нет — ошибка выкладки: исключение, потому что
 *     молча работать «как получится» здесь нельзя, а видно её сразу, на первой же странице;
 *   - ключа нет в описании — ошибка кода (опечатка в имени): исключение.
 *
 * Пустое значение в базе — то же, что отсутствие строки: «настройка не задана». Так восстановление
 * настройки остаётся одним действием — удалить строку.
 *
 * Проверка допустимости открыта наружу (check) и статическая: тот же метод будет проверять ввод на
 * экране настроек, и вторая проверка рядом с ним не заведётся.
 */
final class Settings
{
    /**
     * Описание настроек: ключ => [левая граница, правая граница, подпись для человека].
     *
     * Подпись попадает в сообщение об ошибке и на экран настроек, поэтому говорит словами, а не
     * «неверный формат». Границы — часть описания: у порога «нет данных» ноль допустим (тогда
     * граница уже пройдена для любого дня), у дня недели ноль и восемь — нет. Верхняя граница
     * порога в десять лет — не правило системы, а защита от опечатки: 36500 вместо 3650 выглядит
     * так же невинно, а делает выходным днём всё. Границы статистики — та же защита: больше
     * тридцати одного столбца в таблице не бывает (в месяце столько рабочих дней не наберётся,
     * а месяц — самый длинный из показываемых периодов), а предел шкалы в сто баллов за день
     * оставляет место для любого реального дня: в v2 он был шесть.
     *
     * @var array<string, array{int, int, string}>
     */
    private const RULES = [
        'calendar.no_data_days' => [0, 3650, 'целое число дней от 0 до 3650'],
        'calendar.week_first_day' => [1, 7, 'номер дня недели: 1 — понедельник, 7 — воскресенье'],
        'statistics.columns_per_table' => [1, 31, 'целое число столбцов от 1 до 31'],
        'statistics.color_limit_days' => [1, 100, 'целое число баллов от 1 до 100'],
        'statistics.color_limit_months_years' => [1, 1000, 'целое число баллов от 1 до 1000'],
    ];

    /** @var array<string, string>|null значения из базы: читаются один раз на страницу */
    private ?array $stored = null;

    /**
     * Второй аргумент не обязателен: без базы значения берутся из config.php. Так этот класс
     * проверяется прогоном без соединения и так же он ведёт себя, если таблица настроек пуста.
     */
    public function __construct(
        private readonly Config $config,
        private readonly ?SettingsRepository $repository = null,
    ) {
    }

    /**
     * Ключи всех описанных настроек — в том порядке, в каком они описаны.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::RULES);
    }

    /**
     * Значение настройки целым числом.
     *
     * Недопустимое значение из базы не роняет страницу: оно попадает в журнал ошибок, а настройка
     * берётся по умолчанию. Значение показывается в сообщении как есть — иначе по журналу нельзя
     * понять, что именно вписали в таблицу.
     */
    public function int(string $key): int
    {
        $value = $this->value($key);
        $problem = self::check($key, $value);

        if ($problem !== null) {
            error_log(
                '[СУЗМ] настройка ' . $key . ': значение «' . $value . '» — ' . $problem
                . ', беру умолчание ' . $this->default($key)
            );

            $value = $this->default($key);
        }

        return (int) $value;
    }

    /**
     * Проверка значения: null — значение допустимо, иначе описание того, чем оно плохо.
     *
     * Пробелы вокруг значения не считаются ошибкой: их легко получить копированием, а смысла они
     * не меняют. Пустое значение — ошибка: это «настройка не задана», и на экране настроек так
     * и должно быть сказано.
     */
    public static function check(string $key, string $value): ?string
    {
        self::assertKnown($key);

        [$min, $max, $title] = self::RULES[$key];
        $value = trim($value);

        if ($value === '') {
            return 'пустое значение: настройка не задана, а ожидается ' . $title;
        }

        if (preg_match('/^-?\d+$/', $value) !== 1) {
            return 'не целое число: «' . self::short($value) . '», а ожидается ' . $title;
        }

        $number = (int) $value;

        if ($number < $min || $number > $max) {
            return 'вне границ ' . $min . '..' . $max . ': ' . $number . ', а ожидается ' . $title;
        }

        return null;
    }

    /**
     * Значение настройки строкой: строка из базы, иначе умолчание из config.php.
     */
    private function value(string $key): string
    {
        self::assertKnown($key);

        if ($this->stored === null) {
            $this->stored = $this->repository === null ? [] : $this->repository->all();
        }

        $stored = $this->stored[$key] ?? '';

        return trim($stored) === '' ? $this->default($key) : $stored;
    }

    /**
     * Умолчание настройки из config.php — единственное место, где оно записано.
     */
    private function default(string $key): string
    {
        self::assertKnown($key);
        $value = $this->config->get('settings.' . $key);

        if (!is_int($value) && !is_string($value)) {
            throw new RuntimeException(
                'В config.php нет значения по умолчанию для настройки ' . $key
                . ' (ожидалось settings.' . $key . ')'
            );
        }

        $text = trim((string) $value);
        $problem = self::check($key, $text);

        if ($problem !== null) {
            throw new RuntimeException(
                'Умолчание настройки ' . $key . ' в config.php недопустимо: ' . $problem
            );
        }

        return $text;
    }

    private static function assertKnown(string $key): void
    {
        if (!array_key_exists($key, self::RULES)) {
            throw new InvalidArgumentException('Настройка не описана: ' . $key);
        }
    }

    /**
     * Значение для сообщения об ошибке: в таблице это VARCHAR(255), и целиком в текст не влезает.
     */
    private static function short(string $value): string
    {
        return mb_substr($value, 0, 40);
    }
}
