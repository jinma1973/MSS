<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\User;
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
 *     из таблицы, и на вопрос «почему его нет» таблица не отвечала (§7, расхождение с v2).
 *     Одно исключение — режим сравнения: строки смотрящего там нет, потому что все числа
 *     в таблице — разности с ним (о нём ниже);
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
 *   - второго значения цветовой шкалы и второго числа столбцов: и то и другое — настройки
 *     (statistics.color_limit_days, statistics.color_limit_months_years, statistics.columns_per_table,
 *     §16). Экран суммы пока считает своим пределом 16 — это записанный остаток (§16).
 *
 * Режим сравнения собирается здесь же, и правила у него не свои, а v2 (`show_statistics.php`):
 * признак `?compare` в адресе, открывается только смотрящему своей же группы и только когда
 * у него в этой группе есть своя строка («Учёт = 1», решение 90): сравнивать себя можно только
 * с теми, среди кого стоишь сам. В таблице тогда нет строки смотрящего, а в чужих клетках стоит
 * разность «другой минус мой»; фиолетовых пометок нет вовсе — ноль там значит «работали
 * одинаково» (StatsCell). Считает это показ, а не репозиторий: отбор зрителя — это про то, кто
 * смотрит, а не про то, что лежит в базе (решение 34), поэтому StatsRepository о смотрящем не знает
 * и знать не должен. Смотрящего знает точка входа: она кладёт его общим значением вида, а контроллер
 * берёт его оттуда (`shared('user')`).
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

    /**
     * Слова v2 над таблицей в режиме сравнения (`show_statistics.php`): без них числа в клетках —
     * просто числа, и то, что это разность с тобой, из таблицы не видно. Живут здесь, а не
     * в шаблоне, по тому же правилу, что и заголовок: слова собирает экран, шаблон печатает готовое.
     */
    private const COMPARE_NOTE = 'В этом режиме отображается разность между баллами других'
        . ' музыкантов группы и вашими баллами';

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
        // Смотрящий — общее значение вида; его кладёт точка входа, и так же берут его экран дня
        // и настройки. Права уже спросил шлюз, а здесь он нужен для другого: чью строку убрать
        // из таблицы и что вычесть из чужих баллов.
        $user = $this->view->shared('user');
        $viewer = $user instanceof User
            ? ['Фамилия' => $user->surname(), 'Имя' => $user->name(), 'Группа' => $user->group()]
            : null;
        // Признак сравнения — по наличию параметра, как в v2 (`isset($_GET['compare'])`): `?compare`
        // и `?compare=0` значат одно и то же — «включить». Открывать ли его этому человеку, решает
        // не адрес, а смотрящий и его строка в группе (screenData).
        $compare = isset($_GET['compare']);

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
            $settings->int('display.precision'),
            $viewer,
            $compare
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
     * @param array{Фамилия: string, Имя: string, Группа: string}|null $viewer смотрящий: своя фамилия
     *        и имя (строку смотрящего надо убрать, а его баллы вычесть) и русское имя своей группы
     *        (по нему решается, своя ли это группа) — без него режим сравнения не открывается
     * @param bool $compareAsked просили ли режим сравнения в адресе (`?compare`)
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
        int $precision,
        ?array $viewer = null,
        bool $compareAsked = false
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

        // Режим сравнения: просили ли его и можно ли его открыть этому смотрящему (§7, решение 90).
        // Открывается он только в своей группе и только когда у смотрящего в ней есть своя строка:
        // режим — это «я среди них», а не «покажите мне чужую группу разностями».
        $allowed = self::compareAllowed($group, $viewer, $matrix['rows']);
        $compare = $compareAsked && $allowed;

        // Числа строк считаются один раз: и подтаблицы блоков, и сводная берут готовое. В сравнении
        // числа другие: из чужих баллов вычтены мои, а моей строки в таблице нет — разность с самой
        // собой была бы нулём в каждой клетке (в v2 её вырезал запрос; здесь — показ, решение 34).
        $shown = $viewer !== null && $compare
            ? self::compared($matrix['rows'], $viewer)
            : $matrix['rows'];
        $rows = self::rows($shown, $blocks, $limit, $precision, $compare);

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
            'title' => self::title($group, $date, $level, $compare),
            'empty' => $empty,
            // Режим и его слова: в самом режиме над таблицей стоит пояснение и ссылка «выйти»,
            // а вне его — ссылка «включить», и только тому, кому режим открыт. У v2 было так же;
            // ссылки несут тот же день и уровень — включение режима не уводит с экрана.
            'compare' => $compare,
            'compareNote' => self::COMPARE_NOTE,
            'compareEnter' => $allowed && !$compare
                ? [
                    'href' => self::levelHref($latin, $date, $level, true),
                    'text' => 'Включить режим сравнения',
                ]
                : null,
            'compareExit' => $compare
                ? [
                    'href' => self::levelHref($latin, $date, $level, false),
                    'text' => 'Выйти из режима сравнения',
                ]
                : null,
            'corner' => self::corner($latin, $date, $level, $compare),
            'columns' => self::columns($blocks, $latin, $level, $compare),
            'separatorWidth' => $width + 3,
            'rows' => $rows,
            // Сводная — только когда подтаблиц больше одной (решение 124): у одного блока её
            // столбцы повторили бы его шапку, а «итого» уже стоит справа от него самого.
            'summary' => count($blocks) > 1 ? self::summary($rows, $blocks, $width) : null,
            'higherLink' => self::higherLink($group, $date, $level, $compare),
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
     * @param bool $compare режим сравнения: адреса столбцов несут тот же признак, что и сам экран
     *
     * @return list<array{columns: list<array{label: string, href: string}>, padding: int,
     *                    sumLabel: string}>
     */
    private static function columns(array $blocks, string $latin, int $level, bool $compare = false): array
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
                    'href' => self::periodHref($latin, $level, (string) $period['start'], $compare),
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
     * @param bool $compare  режим сравнения: пометок нет, числа — уже разности (или их суммы)
     *
     * @return list<array{Фамилия: string, Имя: string, total: string, totalColor: string,
     *                    blocks: list<array{cells: list<array{text: string, purple: bool, color: string}>,
     *                                       blockTotal: string, blockColor: string,
     *                                       blockPurple: bool}>}>
     */
    private static function rows(
        array $matrixRows,
        array $blocks,
        float $limit,
        int $precision,
        bool $compare = false
    ): array
    {
        $rows = [];

        foreach ($matrixRows as $row) {
            $total = 0.0;
            $outBlocks = [];

            // Сумма рабочих строк музыканта за все периоды: нужна, чтобы понять,
            // ставить ли фиолетовую пометку на итого в пустом блоке (месяц без работы).
            $totalWorking = (int) array_sum($row['РабочихСтрок']);

            foreach ($blocks as $block) {
                $cells = [];
                $blockTotal = 0.0;

                foreach ($block['columns'] as $period) {
                    $key = (string) $period['key'];
                    $points = (float) ($row['Баллы'][$key] ?? 0.0);
                    $cell = StatsCell::of(
                        $points,
                        (int) ($row['РабочихСтрок'][$key] ?? 0),
                        $limit,
                        $compare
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
                    // У блока без столбцов (месяц без работы) итог — единственная клетка строки,
                    // и пометка ставится ему, а не клетке. В сравнении пометки нет: там и ноль —
                    // число («работали одинаково»), а не «не работал» (StatsCell).
                    'blockPurple' => $cells === [] && $totalWorking === 0 && !$compare,
                ];
            }

            $rows[] = [
                'Фамилия' => (string) $row['Фамилия'],
                'Имя' => (string) $row['Имя'],
                'total' => Format::points($total, $precision),
                'totalColor' => PointsColor::of($total, $limit),
                'blocks' => $outBlocks,
            ];
        }

        return $rows;
    }

    /**
     * Открыт ли режим сравнения этому смотрящему (§7, решение 90).
     *
     * Два условия, и оба — про него самого, а не про адрес: смотрит свою же группу (в чужой
     * своей строки у него нет — сравнивать не с чем), и в этой группе у него есть своя строка.
     * Репозиторий отдаёт только музыкантов с «Учёт = 1», так что совпадения фамилии и имени
     * хватает: человек, которого в таблице нет, себя ни с кем не сравнивает.
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param array{Фамилия: string, Имя: string, Группа: string}|null $viewer
     * @param list<array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *                  РабочихСтрок: array<string, int>, Корректировка: float}> $matrixRows
     */
    private static function compareAllowed(array $group, ?array $viewer, array $matrixRows): bool
    {
        if ($viewer === null || $viewer['Группа'] !== (string) $group['Инструмент']) {
            return false;
        }

        return self::ownRow($matrixRows, $viewer) !== null;
    }

    /**
     * Матрица в том виде, в каком её показывает режим сравнения: без строки смотрящего, а числа
     * в чужих клетках — разность «другой минус мой», как в v2 (`Period::compare_points()`).
     *
     * Разность считается по всем периодам, какие есть хотя бы у одного из двоих: столбец, в который
     * работал только смотрящий, — это его баллы со знаком минус, и потерять его из-за того, что
     * у другого такого ключа нет, нельзя. Нет ключа у обоих — нет и столбца.
     *
     * Строка смотрящего уходит из таблицы целиком: разность с самим собой — ноль в каждой клетке,
     * а своего места в таком сравнении не ищут (в v2 её вырезал запрос).
     *
     * @param list<array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *                  РабочихСтрок: array<string, int>, Корректировка: float}> $matrixRows
     * @param array{Фамилия: string, Имя: string, Группа: string} $viewer
     *
     * @return list<array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *                   РабочихСтрок: array<string, int>, Корректировка: float}>
     */
    private static function compared(array $matrixRows, array $viewer): array
    {
        $mine = self::ownRow($matrixRows, $viewer);

        if ($mine === null) {
            return $matrixRows;
        }

        $out = [];

        foreach ($matrixRows as $row) {
            if (self::isViewer($row, $viewer)) {
                continue;
            }

            $points = [];
            $keys = array_unique(array_merge(array_keys($row['Баллы']), array_keys($mine['Баллы'])));

            foreach ($keys as $key) {
                $points[(string) $key] = (float) ($row['Баллы'][$key] ?? 0.0)
                    - (float) ($mine['Баллы'][$key] ?? 0.0);
            }

            $out[] = [
                'Фамилия' => (string) $row['Фамилия'],
                'Имя' => (string) $row['Имя'],
                'Баллы' => $points,
                'РабочихСтрок' => $row['РабочихСтрок'],
                'Корректировка' => (float) $row['Корректировка'],
            ];
        }

        return $out;
    }

    /**
     * Своя строка смотрящего в матрице — или null, если её там нет.
     *
     * @param list<array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *                  РабочихСтрок: array<string, int>, Корректировка: float}> $matrixRows
     * @param array{Фамилия: string, Имя: string} $viewer
     *
     * @return array{Фамилия: string, Имя: string, Баллы: array<string, float>,
     *               РабочихСтрок: array<string, int>, Корректировка: float}|null
     */
    private static function ownRow(array $matrixRows, array $viewer): ?array
    {
        foreach ($matrixRows as $row) {
            if (self::isViewer($row, $viewer)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Та ли это строка: сравниваются фамилия и имя, как их отдала база.
     *
     * По ним же ищет и v2 (`Музыканты` ищутся по фамилии и имени, а не по номеру строки), а пробелы
     * по краям не в счёт: в базе они могут быть, а в подписи смотрящего — уже нет. Регистр не важен
     * по той же причине, по какой он не важен в базе (`utf8_general_ci`).
     *
     * @param array{Фамилия: string, Имя: string} $row
     * @param array{Фамилия: string, Имя: string} $viewer
     */
    private static function isViewer(array $row, array $viewer): bool
    {
        return mb_strtolower(trim((string) $row['Фамилия'])) === mb_strtolower(trim($viewer['Фамилия']))
            && mb_strtolower(trim((string) $row['Имя'])) === mb_strtolower(trim($viewer['Имя']));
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
     * В режиме сравнения к заголовку приписано « (Режим сравнения)» — тоже слова v2
     * (`$mode_str`): признак живёт в адресе, а не в оформлении, и потерять его из виду нельзя.
     *
     * @param array{Ирм: string} $group
     * @param bool $compare режим сравнения
     */
    private static function title(array $group, string $date, int $level, bool $compare = false): string
    {
        return 'Статистика работы группы ' . $group['Ирм'] . ' за ' . self::periodName($date, $level)
            . ($compare ? ' (Режим сравнения)' : '');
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
     * @param bool $compare режим сравнения: стрелки несут тот же признак, что и сам экран
     *
     * @return array{before: string, middle: string, prev: string, next: string, arrows: bool}
     *               prev и next — готовые адреса: адрес собирает экран, а не шаблон
     */
    private static function corner(string $latin, string $date, int $level, bool $compare = false): array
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
            'prev' => self::levelHref($latin, (string) $first->modify('-' . $step)->format('Y-m-d'), $level, $compare),
            'next' => self::levelHref($latin, (string) $first->modify('+' . $step)->format('Y-m-d'), $level, $compare),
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
     * @param bool $compare режим сравнения: ссылка наверх его сохраняет — уровень меняется, а
     *                       режим нет
     * @return array{href: string, text: string}|null
     */
    private static function higherLink(array $group, string $date, int $level, bool $compare = false): ?array
    {
        if ($level >= StatsRepository::LEVEL_YEARS) {
            return null;
        }

        $latin = (string) $group['Instrument'];

        return [
            'href' => self::levelHref($latin, $date, $level + 1, $compare),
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
     * Адрес статистики на заданный день и уровень показа — и, если режим включён, с его признаком.
     *
     * Из него состоят и стрелки угла, и ссылка на уровень выше, и вход в режим сравнения с выходом
     * из него: дата в адресе — это день, который приходится на показываемый период (у стрелок —
     * начало периода), а месяц и год по этой дате считает уже экран.
     *
     * Признак сравнения едет по всем ссылкам экрана, потому что живёт он в адресе, а не в сессии:
     * в v2 признак был ровно таким же (`$url_postfix = "&amp;compare"` у всех адресов экрана),
     * и, уйдя с экрана на экран дня и вернувшись, режим теряется — это его обычное поведение,
     * показывать его сохранённым негде (решение 94).
     */
    private static function levelHref(string $latin, string $date, int $level, bool $compare = false): string
    {
        return self::address($latin) . '/' . $date . '?level=' . $level . ($compare ? '&compare' : '');
    }

    /**
     * Ссылка на период: день открывается экраном дня, месяц и год — статистикой по нему.
     *
     * Ссылка на экран дня признак сравнения не несёт: тот экран про день, а не про сравнение
     * музыкантов между собой, и открывать его в чужом режиме незачем (в v2 — так же).
     */
    private static function periodHref(string $latin, int $level, string $start, bool $compare = false): string
    {
        if ($level === StatsRepository::LEVEL_DAYS) {
            return url('/day/' . rawurlencode($latin) . '/' . $start);
        }

        return self::address($latin) . '/' . $start . '?level=' . ($level - 1) . ($compare ? '&compare' : '');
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
