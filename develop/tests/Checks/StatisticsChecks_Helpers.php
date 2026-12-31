<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Statistics\StatsBlocks;
use App\Domain\Sum\PointsColor;
use App\Http\Controller\StatsController;
use App\Support\View\Format;
use App\Support\View\View;
use DateTimeImmutable;

/**
 * Генераторы данных, построители экрана и помощники чтения для StatisticsChecks.
 *
 * Вынесены в trait, потому что полный файл проверки превышает предел инструмента записи.
 * Все методы, вызываемые из StatisticsChecks (и только они) — здесь.
 *
 * Главное правило: self::screen() вызывает НАСТОЯЩИЙ StatsController::screenData(),
 * и все помощники чтения работают с его выходным форматом. Никакого второго формата.
 */
trait StatisticsChecks_Helpers
{
    // ─── Данные выдуманных случаев ───────────────────────────────────────────────────────────

    /**
     * Столбцы первого уровня: подряд идущие дни месяца от заданной даты.
     *
     * @return list<array{'key': string, 'start': string, 'end': string, 'label': string}>
     */
    private static function days(int $count, string $first = '2026-10-01'): array
    {
        $start = new DateTimeImmutable($first);
        $periods = [];

        for ($index = 0; $index < $count; $index++) {
            $date = $start->modify('+' . $index . ' day')->format('Y-m-d');
            $periods[] = [
                'key' => $date,
                'start' => $date,
                'end' => $date,
                'label' => (string) (int) substr($date, 8, 2),
            ];
        }

        return $periods;
    }

    /**
     * Столбцы второго уровня: месяцы одного года первыми числами.
     *
     * @return list<array{'key': string, 'start': string, 'end': string, 'label': string}>
     */
    private static function months(int $count, int $year = 2026): array
    {
        $periods = [];

        for ($month = 1; $month <= $count; $month++) {
            $start = sprintf('%04d-%02d-01', $year, $month);
            $day = new DateTimeImmutable($start);
            $periods[] = [
                'key' => $start,
                'start' => $start,
                'end' => $day->format('Y-m-t'),
                'label' => self::MONTH_LABELS[$month],
            ];
        }

        return $periods;
    }

    /**
     * Столбцы третьего уровня: годы учётного периода первыми январями.
     *
     * @return list<array{'key': string, 'start': string, 'end': string, 'label': string}>
     */
    private static function years(int $count, int $firstYear = 2019): array
    {
        $periods = [];

        for ($index = 0; $index < $count; $index++) {
            $year = $firstYear + $index;
            $start = $year . '-01-01';
            $periods[] = [
                'key' => $start,
                'start' => $start,
                'end' => $year . '-12-31',
                'label' => (string) $year,
            ];
        }

        return $periods;
    }

    /**
     * Строки музыкантов на выдуманных столбцах: трое, у каждого свой нрав.
     *
     * @param list<array{'key': string, 'start': string, 'end': string, 'label': string}> $periods
     *
     * @return list<array{'Фамилия': string, 'Имя': string, 'Баллы': array<string, float>,
     *                    'РабочихСтрок': array<string, int>, 'Корректировка': float}>
     */
    private static function people(array $periods, float $correction = 0.0): array
    {
        $who = [
            ['Фамилия' => 'Иванов', 'Имя' => 'Пётр'],
            ['Фамилия' => 'Петров', 'Имя' => 'Илья'],
            ['Фамилия' => 'Сидоров', 'Имя' => 'Анна'],
        ];

        $rows = [];

        foreach ($who as $person => $name) {
            $points = [];
            $working = [];

            foreach ($periods as $index => $period) {
                $key = (string) $period['key'];
                $points[$key] = self::samplePoints($person, $index);
                $working[$key] = self::sampleWorking($person, $index);
            }

            $rows[] = [
                'Фамилия' => $name['Фамилия'],
                'Имя' => $name['Имя'],
                'Баллы' => $points,
                'РабочихСтрок' => $working,
                'Корректировка' => $person === 0 ? $correction : 0.0,
            ];
        }

        return $rows;
    }

    /** Баллы выдуманной клетки: кратные восьмой — binary-safe. */
    private static function samplePoints(int $person, int $period): float
    {
        return ($person + 1) * ($period + 1) / 8;
    }

    /** Работал ли человек в этом столбце. Иванов — всегда, Петров — никогда, Сидоров — через день. */
    private static function sampleWorking(int $person, int $period): int
    {
        return match ($person) {
            0 => 1,
            1 => 0,
            default => $period % 2 === 0 ? 1 : 0,
        };
    }

    /** Сумма баллов от столбца $from до $to включительно. */
    private static function sampleSum(int $person, int $from, int $to): float
    {
        $sum = 0.0;

        for ($period = $from; $period <= $to; $period++) {
            $sum += self::samplePoints($person, $period);
        }

        return $sum;
    }

    // ─── Построение матрицы и экрана ─────────────────────────────────────────────────────────

    /**
     * Матрица в том виде, в каком её отдаёт StatsRepository::matrix().
     *
     * @param list<array{'key': string, 'start': string, 'end': string, 'label': string}> $periods
     * @param list<array{'Фамилия': string, 'Имя': string, 'Баллы': array<string, float>,
     *                   'РабочихСтрок': array<string, int>, 'Корректировка': float}> $people
     *
     * @return array{'level': int,
     *               'periods': list<array{'key': string, 'start': string, 'end': string, 'label': string}>,
     *               'rows': list<array{'Фамилия': string, 'Имя': string, 'Баллы': array<string, float>,
     *                                  'РабочихСтрок': array<string, int>, 'Корректировка': float}>,
     *               'from': string, 'to': string, 'correctionDays': int}
     */
    private static function matrix(int $level, array $periods, array $people, int $correctionDays = 0): array
    {
        return [
            'level' => $level,
            'periods' => $periods,
            'rows' => $people,
            'from' => $periods === [] ? '' : (string) $periods[0]['start'],
            'to' => $periods === [] ? '' : (string) $periods[count($periods) - 1]['end'],
            'correctionDays' => $correctionDays,
        ];
    }

    /**
     * Экран статистики — честный вызов StatsController::screenData().
     *
     * Для выдуманных случаев используются значения по умолчанию (COLUMNS=5, пределы шкалы
     * дней=6 и месяцев=16, знаков у баллов=3, границы учёта из константы BOUNDS). Для базы —
     * параметры передаются из database().
     *
     * Смотрящий и просьба о режиме сравнения — последние два довода, как у самого screenData:
     * без них экран — обычный показ, которому о смотрящем знать нечего.
     *
     * Знаки у баллов — умолчание настройки display.precision (§16). Число стоит значением
     * по умолчанию, а не константой: у trait констант нет, а настройку проверка не читает —
     * экрану она уходит этим самым числом, как на самой странице.
     *
     * @param array{'level': int,
     *              'periods': list<array{'key': string, 'start': string, 'end': string, 'label': string}>,
     *              'rows': list<array{'Фамилия': string, 'Имя': string, 'Баллы': array<string, float>,
     *                                 'РабочихСтрок': array<string, int>, 'Корректировка': float}>,
     *              'from': string, 'to': string, 'correctionDays': int} $matrix
     * @param array{'Инструмент': string, 'Instrument': string, 'Ирм': string,
     *              'НормаОплаты': float|null}|null $group
     * @param array{'ПерваяДата': string|null, 'ПоследняяДата': string|null}|null $bounds
     * @param int $precision знаки после запятой у баллов на экране: умолчание настройки §16
     * @param array{'Фамилия': string, 'Имя': string, 'Группа': string}|null $viewer смотрящий
     * @param bool $compare просили ли режим в адресе (`?compare`)
     *
     * @return array<string, mixed>
     */
    private static function screen(
        array $matrix,
        string $date,
        int $columns = 5,
        ?array $group = null,
        ?array $bounds = null,
        int $daysLimit = 6,
        int $monthsYearsLimit = 16,
        int $precision = 3,
        ?array $viewer = null,
        bool $compare = false
    ): array {
        $group = $group ?? [
            'Инструмент' => 'test_group',
            'Instrument' => 'test_group',
            'Ирм' => 'Икс',
            'НормаОплаты' => null,
        ];
        $bounds = $bounds ?? self::BOUNDS;

        return StatsController::screenData(
            $group,
            $date,
            $matrix,
            $bounds,
            $columns,
            $daysLimit,
            $monthsYearsLimit,
            $precision,
            $viewer,
            $compare
        );
    }

    /**
     * Смотрящий в той записи, в какой его отдаёт точка входа: фамилия, имя и русское имя своей группы.
     *
     * @return array{'Фамилия': string, 'Имя': string, 'Группа': string}
     */
    private static function viewer(
        string $group = 'test_group',
        string $surname = 'Иванов',
        string $name = 'Пётр'
    ): array {
        return ['Фамилия' => $surname, 'Имя' => $name, 'Группа' => $group];
    }

    /**
     * Экран, открытый смотрящему этой группы в режиме сравнения: две последние настройки показа
     * он и составляют — что видно смотрящему и что он просил в адресе.
     *
     * @param array{'level': int, 'periods': list<array{'key': string, 'start': string, 'end': string,
     *              'label': string}>, 'rows': list<array{'Фамилия': string, 'Имя': string,
     *              'Баллы': array<string, float>, 'РабочихСтрок': array<string, int>,
     *              'Корректировка': float}>, 'from': string, 'to': string,
     *              'correctionDays': int} $matrix
     * @param array{'Фамилия': string, 'Имя': string, 'Группа': string}|null $viewer — null значит
     *        «взяли умолчание»: Иванов из test_group
     * @param array{'Инструмент': string, 'Instrument': string, 'Ирм': string,
     *              'НормаОплаты': float|null}|null $group группа экрана — null значит выдуманная,
     *        test_group
     *
     * Группа здесь довод, а не умолчание: режим открывается только тому, кто смотрит **свою**
     * группу, а группу экрана сравнивает со своей группой смотрящего; без неё живой случай
     * на копии сравнивал бы свою группу с выдуманной и режим молча выключался бы.
     *
     * @return array<string, mixed>
     */
    private static function compared(
        array $matrix,
        string $date,
        ?array $viewer = null,
        int $columns = 5,
        ?array $group = null
    ): array {
        return self::screen(
            $matrix,
            $date,
            $columns,
            $group,
            null,
            6,
            16,
            3,
            $viewer ?? self::viewer(),
            true
        );
    }

    // ─── Помощники для чтения ответа экрана ──────────────────────────────────────────────────

    /**
     * Подписи столбцов одного блока.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function labelsOf(array $data, int $block): array
    {
        $labels = [];

        foreach (($data['columns'][$block]['columns'] ?? []) as $col) {
            $labels[] = (string) $col['label'];
        }

        return $labels;
    }

    /**
     * Все подписи столбцов подряд — для сравнения с ожидаемыми именами месяцев.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function allLabelsOf(array $data): array
    {
        $labels = [];

        foreach ($data['columns'] as $block) {
            foreach ($block['columns'] as $col) {
                $labels[] = (string) $col['label'];
            }
        }

        return $labels;
    }

    /**
     * Блоки столбцов — «headers» в терминах v2.
     *
     * @param array<string, mixed> $data
     * @return list<array{'columns': list<array{'label': string, 'href': string}>, 'padding': int, 'sumLabel': string}>
     */
    private static function headersOf(array $data): array
    {
        return $data['columns'];
    }

    /**
     * Границы блоков по столбцам: для каждого блока — его первый и последний столбец, с нуля.
     *
     * Считаются по ответу экрана, а не по COLUMNS: блок бывает и уже предела (последний из
     * двадцати столбцов при пределе восемь — шесть), и «пятый столбец второго блока» тогда ошибка.
     *
     * @param array<string, mixed> $data
     * @return list<array{0: int, 1: int}>
     */
    private static function blockBounds(array $data): array
    {
        $bounds = [];
        $first = 0;

        foreach ($data['columns'] as $block) {
            $count = count($block['columns']);

            if ($count > 0) {
                $bounds[] = [$first, $first + $count - 1];
            }

            $first += $count;
        }

        return $bounds;
    }

    /**
     * Строки таблицы.
     *
     * @param array<string, mixed> $data
     * @return list<array{'Фамилия': string, 'Имя': string, 'total': string, 'totalColor': string,
     *                    'blocks': list<array{'cells': list<array{'text': string, 'purple': bool, 'color': string}>,
     *                                         'blockTotal': string, 'blockColor': string,
     *                                         'blockPurple': bool}>}>
     */
    private static function rowsOf(array $data): array
    {
        return $data['rows'];
    }

    /**
     * Сводная подтаблица — null, когда блок один: её столбцы повторили бы его собственную шапку.
     *
     * @param array<string, mixed> $data
     * @return array{'padding': int, 'columns': list<string>,
     *              'rows': list<array{'Фамилия': string, 'Имя': string,
     *                                 'cells': list<array{'text': string, 'color': string}>,
     *                                 'total': string, 'totalColor': string}>}|null
     */
    private static function summaryOf(array $data): ?array
    {
        return $data['summary'] ?? null;
    }

    /**
     * Угол шапки: год, месяц, стрелки.
     *
     * @param array<string, mixed> $data
     * @return array{'before': string, 'middle': string, 'prev': string, 'next': string, 'arrows': bool}
     */
    private static function cornerOf(array $data): array
    {
        return $data['corner'];
    }

    /**
     * Дорога наверх: ссылка и текст — или null на третьем уровне.
     *
     * @param array<string, mixed> $data
     * @return array{'href': string, 'text': string}|null
     */
    private static function higherOf(array $data): ?array
    {
        return $data['higherLink'] ?? null;
    }

    // ─── Помощники для StatsBlocks::split() ──────────────────────────────────────────────────

    /**
     * Ширины блоков: сколько столбцов в каждом.
     *
     * Годится и для сырых блоков StatsBlocks::split(), и для блоков экрана: у обоих столбцы — ключ
     * 'columns'.
     *
     * @param list<array{'columns': list<array>, 'range': string, 'padding': int}> $blocks
     *
     * @return list<int>
     */
    private static function widthsOf(array $blocks): array
    {
        return array_map(static fn (array $b): int => count($b['columns']), $blocks);
    }

    /**
     * Пустое место в каждом блоке: сколько клеток добить до ширины самого широкого.
     *
     * @param list<array{'columns': list<array>, 'range': string, 'padding': int}> $blocks
     *
     * @return list<int>
     */
    private static function paddingsOf(array $blocks): array
    {
        return array_map(static fn (array $b): int => $b['padding'], $blocks);
    }

    /**
     * Слова над правым столбцом подтаблиц.
     *
     * Читаются с экрана: это выбор экрана, а не свойство блоков. Их всего два — «частичный итог»,
     * когда подтаблиц больше одной, и «итого», когда она одна (решение 124).
     *
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private static function sumLabelsOf(array $data): array
    {
        return array_map(
            static fn (array $b): string => (string) $b['sumLabel'],
            $data['columns']
        );
    }

    /**
     * Подписи блоков для сводной таблицы: «1—5», «янв—авг».
     *
     * @param list<array{'range': string}> $blocks
     *
     * @return list<string>
     */
    private static function rangesOf(array $blocks): array
    {
        return array_map(static fn (array $b): string => $b['range'], $blocks);
    }

    // ─── Ссылки ─────────────────────────────────────────────────────────────────────────────

    /** Ссылка на день из столбца статистики.
     * @param array<string, mixed> $data */
    private static function columnHref(array $data, int $block, int $cell): string
    {
        return (string) ($data['columns'][$block]['columns'][$cell]['href'] ?? '');
    }

    /**
     * Адрес статистики на заданный день и уровень (только для выдуманных данных — группа test_group).
     *
     * Складывается тем же помощником, что и остальные адреса: базовый путь у статистики такой же,
     * как у экрана дня и суммы, — это вход среды, а не свойство уровня показа.
     *
     * Признак сравнения приписывается последним — так же, как его приписывает экран (`&compare`):
     * проверка адреса должна повторять экран, а не догадываться о нём.
     */
    private static function levelHref(string $date, int $level, bool $compare = false): string
    {
        return self::url('/statistics/test_group/' . $date . '?level=' . $level . ($compare ? '&compare' : ''));
    }

    /** Ширина разделителя между блоками: из ответа экрана.
     * @param array<string, mixed> $data */
    private static function separatorWidth(array $data): int
    {
        return (int) ($data['separatorWidth'] ?? 0);
    }

    /** Даты столбцов экрана — ключи периодов.
     * @param array<string, mixed> $data
     * @return list<string> */
    private static function shownDates(array $data): array
    {
        $dates = [];

        foreach ($data['columns'] as $block) {
            foreach ($block['columns'] as $col) {
                // В столбце экрана ключ не хранится; берём из href (там дата в конце).
                $href = (string) ($col['href'] ?? '');
                // Отрезаем query-параметры (?level=...).
                $pos = strpos($href, '?');
                $clean = $pos !== false ? substr($href, 0, $pos) : $href;
                $parts = explode('/', $clean);
                $last = $parts[count($parts) - 1] ?? '';

                if ($last !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $last)) {
                    $dates[] = $last;
                }
            }
        }

        return $dates;
    }

    /** Короткие имена месяцев для списка дат.
     * @param list<string> $dates
     * @return list<string> */
    private static function monthLabelsOf(array $dates): array
    {
        $labels = [];

        foreach ($dates as $d) {
            $m = (int) substr($d, 5, 2);
            $labels[] = self::MONTH_LABELS[$m] ?? (string) $m;
        }

        return $labels;
    }

    // ─── Числа и цвета ──────────────────────────────────────────────────────────────────────

    /** Подпись баллов: три знака (умолчание настройки display.precision, §16) и запятая. */
    private static function pointsText(float $value, int $precision = 3): string
    {
        return Format::points($value, $precision);
    }

    /** Цвет клетки: PointsColor::of возвращает без '#', и здесь тоже без '#'. */
    private static function colour(float $points, float $limit): string
    {
        return PointsColor::of($points, $limit);
    }

    /** Сколько фиолетовых клеток на выдуманных данных (10 столбцов, 3 человека). */
    private static function purpleCount(): int
    {
        // Петров — всегда фиолетовый: 10. Сидоров — через день: 5. Иванов: 0. Итого 15.
        return 15;
    }

    /**
     * Ожидаемая клетка: пометка и цвет (текст добавляет rows()).
     *
     * Правило то же, что в StatsCell: цвет считается от числа в клетке и гасится только пометкой.
     * В режиме сравнения число в клетке — разность, а пометки там нет вовсе, поэтому цвет у такой
     * клетки есть и считается он от разности: ноль — серый («работали одинаково»), минус — красный.
     *
     * @return array{'purple': bool, 'color': string}
     */
    private static function cell(bool $purple, float $points, float $limit): array
    {
        return [
            'purple' => $purple,
            'color' => $purple ? '' : self::colour($points, $limit),
        ];
    }

    /**
     * Пометки и цвета клеток — без напечатанного числа.
     *
     * Число в клетке проверяется текстом отдельно, а случай про шкалу говорит о цвете: сравнивать
     * клетку целиком значило бы требовать от случая ещё и числа, которого он не называет.
     *
     * @param list<array{'text': string, 'purple': bool, 'color': string}> $cells
     *
     * @return list<array{'purple': bool, 'color': string}>
     */
    private static function marksOf(array $cells): array
    {
        return array_map(
            static fn (array $cell): array => [
                'purple' => (bool) $cell['purple'],
                'color' => (string) $cell['color'],
            ],
            $cells
        );
    }

    /**
     * Адрес страницы — как его читает url() из helpers.php.
     *
     * Адрес страницы — не свойство показа, а вход среды: развёртывание под шлюзом разработки живёт
     * в /develop/, и адреса там начинаются с /develop, а консольный прогон базового пути не объявляет
     * и видит те же ссылки без него (решение 20). Поэтому путь здесь складывается с базовым путём,
     * а не подставляется готовым: проверка, вписанная без базового пути, краснеет только на
     * веб-прогоне — то есть на том развёртывании, которое открывает заказчик (решение 46, §12).
     * Так же построены ожидания экрана дня (DayScreenChecks::address).
     */
    private static function url(string $path): string
    {
        $base = defined('APP_BASE') ? (string) APP_BASE : '';

        return $base . '/' . ltrim($path, '/');
    }

    // ─── Разметка ────────────────────────────────────────────────────────────────────────────

    /** Рендерит шаблон в строку, как SumScreenChecks::render.
     * @param array<string, mixed> $data */
    private static function render(array $data): string
    {
        static $view = null;

        if ($view === null) {
            $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);
        }

        return $view->renderPartial('statistics/show.php', $data);
    }

    /** Убирает из разметки пробелы между тегами. */
    private static function flatten(string $html): string
    {
        return (string) preg_replace('/>\s+</', '><', trim($html));
    }
}
