<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Day\CalendarNames;
use App\Domain\Day\DayState;
use App\Domain\Statistics\StatsBlocks;
use App\Domain\Statistics\StatsCell;
use App\Domain\Sum\PointsColor;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MetaRepository;
use App\Infrastructure\Database\SettingsRepository;
use App\Infrastructure\Database\SqlLog;
use App\Infrastructure\Database\StatsRepository;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\Date\DateText;
use App\Support\View\Format;
use App\Support\View\View;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Экран статистики: таблица баллов по музыкантам за периоды (записка §7).
 *
 * Что здесь показано, а что нет:
 *
 *   - три уровня показа (дни месяца, месяцы года, годы учётного периода) — уровень приходит
 *     из адреса (`?level=`), по умолчанию дни; нечитаемый уровень или дата — отказ страницы,
 *     как и у остальных экранов;
 *   - строки — все музыканты группы с «Учёт = 1», в том числе те, кто в показанных периодах
 *     не работал вовсе: их клетки помечены фиолетовым (StatsCell). В v2 такие строки исчезали
 *     из таблицы, и на вопрос «почему его нет» таблица не отвечала (§7, расхождение с v2);
 *   - столбцы — периоды, в которые работала группа (не отдельный музыкант): пустой столбец
 *     у одного человека — это фиолетовая клетка, а не пропуск столбца;
 *   - числа считает база, а не этот класс: баллы пересчитываются формулой точки
 *     (PointsFormula), а не берутся из «Занятость.Баллы», как в v2 (§7, divergence 16).
 *
 * Разметка собирается здесь, а не в шаблоне, только там, где её нельзя собрать иначе: шапка
 * каждого блока строки, частичные итоги и сводная подтаблица зависят от границ блоков, а границы
 * считает StatsBlocks. Всё, что можно посчитать один раз на экран, считается здесь; шаблон
 * печатает готовое (house style, ср. SumController::screenData).
 *
 * Чего здесь нет намеренно:
 *
 *   - столбца «корректировка». Он снят с экрана до этапа корректировок (решение 124): у групп
 *     его пока не у кого показать, а столбец, которого никто не заполнял, — только место
 *     в таблице. Матрица его по-прежнему считает, и когда корректировки дойдут (§8),
 *     столбец вернётся вместе с ними;
 *   - режима сравнения. В v2 он включался только для смотрящего своей же группы (`?compare`),
 *     а в v3 входа в систему ещё нет — сравнивать некого и не с кем (§7, §12); параметр
 *     из адреса не читается. По той же причине обычный режим не убирает из таблицы строку
 *     смотрящего: он её и не знает;
 *   - второго значения цветовой шкалы и второго числа столбцов: и то и другое — настройки
 *     (statistics.color_limit_days, statistics.color_limit_months_years, statistics.columns_per_table,
 *     §16). Экран суммы пока считает своим пределом 16 — это записанный остаток (§16).
 */
final class StatsController
{
    /**
     * Уровни показа из адреса. Ключ — то, что стоит в `?level=`, значение — уровень репозитория.
     *
     * Пустой уровень — это первый уровень: адрес без параметра открывает месяц, как в v2
     * (`Workspace::get_period_level()` возвращал 1, если уровня в адресе не было).
     */
    private const LEVELS = [
        '1' => StatsRepository::LEVEL_DAYS,
        '2' => StatsRepository::LEVEL_MONTHS,
        '3' => StatsRepository::LEVEL_YEARS,
    ];

    public function __construct(
        private readonly Config $config,
        private readonly View $view,
        private readonly SqlLog $sqlLog
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function show(array $params): void
    {
        // Адрес приходит закодированным: имя группы может быть кириллицей или с пробелом.
        $latin = rawurldecode((string) ($params['group'] ?? ''));
        $date = rawurldecode((string) ($params['date'] ?? ''));
        // Значения адреса — только строки: массив (?level[]=1) это не уровень, поэтому он
        // читается как «значения нет», а не как ошибка в нём.
        $level = self::level(is_string($_GET['level'] ?? null) ? (string) $_GET['level'] : '');

        // Соединение со счётчиком запросов (§16): время каждого запроса уходит в подвал страницы.
        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        // Настройки читаются один раз на экран: каждое обращение к ним — отдельный запрос
        // к таблице «Настройки» (§16), и на строку музыканта таких обращений быть не должно.
        $settings = new Settings($this->config, new SettingsRepository($pdo));
        // «Сегодня» — часы сервера, и нужно оно раньше группы: из него собирается ссылка
        // на статистику в списке групп при отказе. Сдвиг дня (настройка calendar.day_offset, §16)
        // читает точка входа, и им открывается пункт меню «Календарь работы» (решение 97).
        $today = DateText::today();
        $groups = new GroupRepository($pdo);
        $group = $groups->byLatin($latin) ?? $groups->byRussian($latin);

        if ($group === null || $level === null || !DayState::isDate($date)) {
            $this->notFound($groups, $today);

            return;
        }

        $instrument = $group['Инструмент'];

        $this->view->render('statistics/show.php', self::screenData(
            $group,
            $date,
            (new StatsRepository($pdo))->matrix($instrument, $level, $date),
            (new MetaRepository($pdo))->dates($instrument),
            $settings->int('statistics.columns_per_table'),
            $settings->int('statistics.color_limit_days'),
            $settings->int('statistics.color_limit_months_years'),
            $settings->int('display.precision')
        ));
    }

    /**
     * Уровень показа из адреса: 1 — дни месяца, 2 — месяцы года, 3 — годы учётного периода.
     *
     * null — уровня в адресе не понять (404), а не «какой-нибудь по умолчанию»: ошибку в адресе
     * надо видеть, а не получать вместо неё другую таблицу.
     */
    public static function level(string $raw): ?int
    {
        if (trim($raw) === '') {
            return StatsRepository::LEVEL_DAYS;
        }

        return self::LEVELS[trim($raw)] ?? null;
    }

    /**
     * Что показать на экране статистики. Метод чистый: ни базы, ни настроек — всё приходит
     * аргументами, поэтому проверяется на выдуманных числах (ср. SumController::screenData).
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param array{level: int, periods: list<array{key: string, start: string, end: string, label: string}>,
     *              rows: list<array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *                               РабочихСтрок: array<string, int>, Корректировка: float}>,
     *              from: string, to: string, correctionDays: int} $matrix
     * @param array{ПерваяДата: string|null, ПоследняяДата: string|null} $bounds
     * @param int $precision сколько знаков после запятой показывать у баллов (§16)
     *
     * @return array<string, mixed>
     */
    public static function screenData(
        array $group,
        string $date,
        array $matrix,
        array $bounds,
        int $columnsPerTable,
        int $daysLimit,
        int $monthsYearsLimit,
        int $precision
    ): array {
        $latin = (string) $group['Instrument'];
        $level = (int) $matrix['level'];

        // Предел цветовой шкалы — по уровню показа, а не по ширине таблицы: в v2 он тоже
        // выбирался по уровню периода (classStatisticsTable.php, `$period->get_period_level()`).
        $limit = (float) ($level === StatsRepository::LEVEL_DAYS ? $daysLimit : $monthsYearsLimit);

        $blocks = StatsBlocks::split($matrix['periods'], $columnsPerTable);

        // Месяц, в котором группа не работала ни дня, оставляет таблицу без столбцов. Без этой
        // заплаты от неё не осталось бы и строк: шапка с итогом и строки музыкантов живут внутри
        // блока столбцов, и пустой набор блоков не нарисовал бы ничего. Поэтому пустой набор
        // заменяется одним блоком без столбцов: «фамилия, имя, итого» и нули в клетках. Это и есть
        // «пустой месяц — не «нет данных», а таблица без столбцов» (§7): таблица должна сказать,
        // что в этом месяце не работал никто, а не молчать.
        if ($blocks === []) {
            $blocks = [['columns' => [], 'range' => '', 'padding' => 0]];
        }

        // Ширина самой широкой таблицы: по ней считаются и пустое место в узком блоке, и ширина
        // разделительной строки между блоками.
        $width = 0;

        foreach ($blocks as $block) {
            $width = max($width, count($block['columns']));
        }

        // Числа строк считаются один раз: и подтаблицы блоков, и сводная берут готовое.
        $rows = self::rows($matrix['rows'], $blocks, $limit, $precision);

        // «Нет данных» — когда группа не работала ни в одном дне учётного периода вовсе: тогда
        // у неё и столбцов не бывает. Месяц, в котором группа не работала, — не «нет данных»:
        // это честная таблица без столбцов и с нулями в итогах (§7). В v2 «Нет данных» стояло
        // вместо всего экрана, здесь — под заголовком: из него должна остаться дорога (§17).
        $empty = $matrix['rows'] === []
            || ($bounds['ПерваяДата'] === null && $bounds['ПоследняяДата'] === null);

        return [
            'group' => $group,
            'address' => self::address($latin),
            'level' => $level,
            'title' => self::title($group, $date, $level),
            'empty' => $empty,
            'corner' => self::corner($latin, $date, $level),
            'columns' => self::columns($blocks, $latin, $level),
            'separatorWidth' => $width + 3,
            'rows' => $rows,
            // Сводная — только когда подтаблиц больше одной (решение 124): у одного блока её
            // столбцы повторили бы его шапку, а «итого» уже стоит справа от него самого.
            'summary' => count($blocks) > 1 ? self::summary($rows, $blocks, $width) : null,
            'higherLink' => self::higherLink($group, $date, $level),
        ];
    }

    /**
     * Шапка подтаблицы: столбцы одного блока со ссылками и слово над правым столбцом.
     *
     * Ссылка со столбца ведёт на уровень ниже — с дня на экран дня, с месяца и года на статистику
     * по нему (v2: `$new_level = $period_level - 1`, а на дне — show_day.php). Ссылка всегда есть:
     * период, в который группа не работала, открывается пустой таблицей, а не отказом.
     *
     * Слово над правым столбцом зависит не от блока, а от числа подтаблиц (решение 124):
     * у единственного блока это «итого» — он и есть итог по строке, у нескольких все блоки
     * называются «частичный итог», а «итого» стоит в сводной подтаблице. Поэтому слово выбирается
     * здесь, где видны все блоки, а не в StatsBlocks, который видит только столбцы периода.
     *
     * @param list<array{columns: list<array{key: string, start: string, end: string, label: string}>,
     *                   range: string, padding: int}> $blocks
     *
     * @return list<array{columns: list<array{label: string, href: string}>, padding: int,
     *                    sumLabel: string}>
     */
    private static function columns(array $blocks, string $latin, int $level): array
    {
        $sumLabel = count($blocks) > 1 ? 'частичный итог' : 'итого';

        $out = [];

        foreach ($blocks as $block) {
            $columns = [];

            foreach ($block['columns'] as $period) {
                $columns[] = [
                    'label' => (string) $period['label'],
                    // С дня ссылка ведёт на экран дня (там дата — сам день), с месяца и года —
                    // на статистику уровнем ниже (там дата — начало периода).
                    'href' => self::periodHref($latin, $level, (string) $period['start']),
                ];
            }

            $out[] = [
                'columns' => $columns,
                'padding' => (int) $block['padding'],
                'sumLabel' => $sumLabel,
            ];
        }

        return $out;
    }

    /**
     * Строки таблицы: музыкант, его клетки по блокам и итоги.
     *
     * Итог блока — сумма его собственных столбцов, а не нарастающая сумма: нарастающих сумм
     * на экране больше нет, их место заняли частичные итоги в сводной подтаблице (решение 124).
     * Итог по строке — сумма всех её клеток; он складывается тем же сложением, что и частичные
     * итоги, чтобы две суммы одного и того же не могли разойтись.
     *
     * @param list<array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *                   РабочихСтрок: array<string, int>, Корректировка: float}> $matrixRows
     * @param list<array{columns: list<array{key: string, start: string, end: string, label: string}>,
     *                   range: string, padding: int}> $blocks
     * @param int $precision сколько знаков после запятой показывать у баллов (§16)
     *
     * @return list<array{Фамилия: string, Имя: string, total: string, totalColor: string,
     *                    totalWorking: int,
     *                    blocks: list<array{cells: list<array{text: string, purple: bool, color: string}>,
     *                                       blockTotal: string, blockColor: string}>}>
     */
    private static function rows(
        array $matrixRows,
        array $blocks,
        float $limit,
        int $precision
    ): array
    {
        $rows = [];

        foreach ($matrixRows as $row) {
            $total = 0.0;
            $outBlocks = [];

            foreach ($blocks as $block) {
                $cells = [];
                $blockTotal = 0.0;

                foreach ($block['columns'] as $period) {
                    $key = (string) $period['key'];
                    $points = (float) ($row['Баллы'][$key] ?? 0.0);
                    $cell = StatsCell::of(
                        $points,
                        (int) ($row['РабочихСтрок'][$key] ?? 0),
                        $limit
                    );

                    $total += $points;
                    $blockTotal += $points;
                    $cells[] = [
                        'text' => Format::points($points, $precision),
                        'purple' => $cell['purple'],
                        'color' => $cell['color'],
                    ];
                }

                $outBlocks[] = [
                    'cells' => $cells,
                    'blockTotal' => Format::points($blockTotal, $precision),
                    'blockColor' => PointsColor::of($blockTotal, $limit),
                ];
            }

            // Сумма рабочих строк музыканта за все периоды: нужна, чтобы понять,
            // ставить ли фиолетовую пометку на итого в пустом блоке (месяц без работы).
            $totalWorking = (int) array_sum($row['РабочихСтрок']);

            $rows[] = [
                'Фамилия' => (string) $row['Фамилия'],
                'Имя' => (string) $row['Имя'],
                'total' => Format::points($total, $precision),
                'totalColor' => PointsColor::of($total, $limit),
                'totalWorking' => $totalWorking,
                'blocks' => $outBlocks,
            ];
        }

        return $rows;
    }

    /**
     * Сводная подтаблица: по столбцу на блок и «итого».
     *
     * Показывается, только когда блоков больше одного (решение 124). В клетке блока — частичный
     * итог, то есть сумма его собственных столбцов: то же число, что стоит в правом столбце самой
     * подтаблицы этого блока. Нарастающих сумм нет: «итого» в сводной складывается из частичных
     * итогов так же прямо, как они сами — из баллов (в v2 в клетке стояла нарастающая сумма,
     * и по сводной нельзя было понять, сколько человек набрал в самом блоке).
     *
     * Пустое место перед «итого» — не украшение: сводная уже самого широкого блока на столько
     * столбцов, сколько блоков ей не хватает до его ширины, и без этого её правый столбец
     * не встал бы под правыми столбцами подтаблиц.
     *
     * @param list<array{Фамилия: string, Имя: string, total: string, totalColor: string,
     *                   blocks: list<array{blockTotal: string, blockColor: string}>}> $rows
     * @param list<array{columns: list<array{key: string, start: string, end: string, label: string}>,
     *                   range: string, padding: int}> $blocks
     * @param int $width ширина самого широкого блока — по ней считается пустое место
     *
     * @return array{padding: int, columns: list<string>,
     *               rows: list<array{Фамилия: string, Имя: string,
     *                                cells: list<array{text: string, color: string}>,
     *                                total: string, totalColor: string}>}
     */
    private static function summary(array $rows, array $blocks, int $width): array
    {
        $columns = [];

        foreach ($blocks as $block) {
            $columns[] = (string) $block['range'];
        }

        $out = [];

        foreach ($rows as $row) {
            $cells = [];

            foreach ($row['blocks'] as $block) {
                $cells[] = ['text' => $block['blockTotal'], 'color' => $block['blockColor']];
            }

            $out[] = [
                'Фамилия' => $row['Фамилия'],
                'Имя' => $row['Имя'],
                'cells' => $cells,
                'total' => $row['total'],
                'totalColor' => $row['totalColor'],
            ];
        }

        return [
            'padding' => $width - count($blocks),
            'columns' => $columns,
            'rows' => $out,
        ];
    }

    /**
     * Заголовок экрана словами v2 (`show_statistics.php`): группа — в «Ирм», период — по уровню.
     *
     * @param array{Ирм: string} $group
     */
    private static function title(array $group, string $date, int $level): string
    {
        return 'Статистика работы группы ' . $group['Ирм'] . ' за ' . self::periodName($date, $level);
    }

    /**
     * Название показанного периода — слова v2 (classPeriodSet.php, `get_name()`):
     * «декабрь 2026 г.», «2026 г.», «весь учётный период».
     */
    private static function periodName(string $date, int $level): string
    {
        $day = new DateTimeImmutable($date);

        return match ($level) {
            StatsRepository::LEVEL_DAYS => CalendarNames::monthNominative((int) $day->format('n'))
                . ' ' . $day->format('Y') . ' г.',
            StatsRepository::LEVEL_MONTHS => $day->format('Y') . ' г.',
            StatsRepository::LEVEL_YEARS => 'весь учётный период',
            default => throw new InvalidArgumentException(
                'Уровень показа статистики — 1, 2 или 3: получено ' . $level
            ),
        };
    }

    /**
     * Угол шапки: год и месяц сдвигаются стрелками, как в v2 (classStatisticsTable.php,
     * `$left_corner_html`).
     *
     * Год и месяц разделены стрелками: на уровне дней «2026 г. ‹‹ декабрь ››», на уровне месяцев
     * «‹‹ 2026 ››», на уровне годов — ни года, ни стрелок (сдвигать некуда: учётный период один).
     * Стрелки на уровне дней сдвигают месяц, на уровне месяцев — год.
     *
     * Стрелка за границей учёта — всё равно ссылка: в v2 она там переставала быть ссылкой, и понять
     * по ней, где граница, было нельзя, а пустой период честно открывается пустой таблицей (§7).
     *
     * @return array{before: string, middle: string, prev: string, next: string, arrows: bool}
     *               prev и next — готовые адреса: адрес собирает экран, а не шаблон
     */
    private static function corner(string $latin, string $date, int $level): array
    {
        $day = new DateTimeImmutable($date);
        $first = new DateTimeImmutable($day->format('Y-m-01'));
        $step = $level === StatsRepository::LEVEL_DAYS ? '1 month' : '1 year';
        $before = '';
        $middle = '';

        if ($level === StatsRepository::LEVEL_DAYS) {
            $before = $day->format('Y') . ' г.';
            $middle = CalendarNames::monthNominative((int) $day->format('n'));
        } elseif ($level === StatsRepository::LEVEL_MONTHS) {
            $middle = $day->format('Y');
        }

        return [
            'before' => $before,
            'middle' => $middle,
            'prev' => self::levelHref($latin, (string) $first->modify('-' . $step)->format('Y-m-d'), $level),
            'next' => self::levelHref($latin, (string) $first->modify('+' . $step)->format('Y-m-d'), $level),
            // На уровне годов стрелка ведёт в тот же учётный период: двигать нечего, и стрелок нет.
            'arrows' => $level !== StatsRepository::LEVEL_YEARS,
        ];
    }

    /**
     * Ссылка «Показать статистику за …» — на уровень выше: месяц → год → весь учётный период.
     *
     * Название уровня берётся из того же правила, что и заголовок: второго списка названий
     * периодов не будет. На верхнем уровне ссылки нет — в v2 её там тоже не было
     * (`if($level != Period::LEVEL_YEARS)`).
     *
     * @param array{Instrument: string} $group
     * @return array{href: string, text: string}|null
     */
    private static function higherLink(array $group, string $date, int $level): ?array
    {
        if ($level >= StatsRepository::LEVEL_YEARS) {
            return null;
        }

        $latin = (string) $group['Instrument'];

        return [
            'href' => self::levelHref($latin, $date, $level + 1),
            'text' => 'Показать статистику за ' . self::periodName($date, $level + 1),
        ];
    }

    /**
     * Ссылка на статистику месяца, в который попал день: слова «Показать статистику за декабрь
     * 2026 г.» — для низа экрана дня (решение 125).
     *
     * Слова те же, что у ссылок наверх на самом экране статистики (`higherLink`): название периода
     * берётся у того же правила (`periodName`), а адрес — у того же сборщика (`levelHref`). Второго
     * списка названий периодов и второго способа собрать адрес статистики в системе нет.
     *
     * Уровень показа — дни (1): месяц и открывается таблицей дней, как и по ссылке из календаря,
     * так что «статистика за декабрь 2026 г.» — это тот же экран, что и месяц календаря. Дата
     * в адресе — сам день: месяц по ней считает экран статистики, и день из адреса никуда не
     * показывается.
     *
     * Экран дня печатает эту ссылку всегда, даже у пустого дня и у дня за границей учёта: пустой
     * период честно открывается пустой таблицей (§7), а «можно ли сюда смотреть» решает право
     * «Просмотр», уже спрошенное шлюзом. В v2 условие под эту ссылку считалось
     * (`classCalendarTable::has_statistics_link()` — «в этом месяце были рабочие дни»), но сама
     * ссылка была закомментирована, и условие не сторожило ничего; пустая статистика честнее
     * пропавшей ссылки, на которую смотрят, чтобы узнать, есть ли за месяц работа.
     *
     * @return array{href: string, text: string}
     */
    public static function monthLink(string $latin, string $date): array
    {
        return [
            'href' => self::levelHref($latin, $date, StatsRepository::LEVEL_DAYS),
            'text' => 'Показать статистику за ' . self::periodName($date, StatsRepository::LEVEL_DAYS),
        ];
    }

    /** Адрес экрана статистики группы: к нему приписывается дата и уровень показа. */
    private static function address(string $latin): string
    {
        return url('/statistics/' . rawurlencode($latin));
    }

    /**
     * Адрес статистики на заданный день и уровень показа.
     *
     * Из него состоят и стрелки угла, и ссылка на уровень выше: дата в адресе — это день, который
     * приходится на показываемый период (у стрелок — начало периода), а месяц и год по этой дате
     * считает уже экран.
     */
    private static function levelHref(string $latin, string $date, int $level): string
    {
        return self::address($latin) . '/' . $date . '?level=' . $level;
    }

    /** Ссылка на период: день открывается экраном дня, месяц и год — статистикой по нему. */
    private static function periodHref(string $latin, int $level, string $start): string
    {
        if ($level === StatsRepository::LEVEL_DAYS) {
            return url('/day/' . rawurlencode($latin) . '/' . $start);
        }

        return self::address($latin) . '/' . $start . '?level=' . ($level - 1);
    }

    /**
     * Несуществующий адрес: 404 и список групп со ссылкой на статистику каждой.
     *
     * Список тот же, что у экрана дня и суммы, но ссылки ведут на статистику. Дата — сегодняшняя
     * по часам сервера: сдвиг дня (настройка calendar.day_offset, §16) читает точка входа, и им
     * открывается пункт меню «Календарь работы» (решение 97). У экрана статистики дата в адресе
     * обязательна, а «сегодня» — единственный день, который известен без чтения границ учёта
     * каждой группы (границы читаются только у той группы, которую открывают).
     *
     * @param string $today сегодняшний день — по часам сервера
     */
    private function notFound(GroupRepository $groups, string $today): void
    {
        $list = [];

        foreach ($groups->all() as $group) {
            $list[] = [
                'Название' => $group['Ирм'],
                'Ссылка' => self::address((string) $group['Instrument']) . '/' . $today,
            ];
        }

        $this->view->render('errors/404.php', [
            'title' => 'Страница не найдена',
            'path' => (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'),
            'groups' => $list,
        ], 404);
    }
}
