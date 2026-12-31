<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Statistics\StatsBlocks;
use App\Domain\Statistics\StatsCell;
use App\Http\Controller\StatsController;
use App\Infrastructure\Database\StatsRepository;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Экран статистики: нарезка столбцов, клетки, числа, уровни показа и разметка (записка §7, §16).
 *
 * Проверка идёт в два слоя, как и у остальных экранов:
 *
 *   - на выдуманных данных — правила, которые видно без базы: как столбцы делятся на таблицы, что
 *     стоит в клетке, как складываются частичные итоги, что печатает шаблон. Матрицу здесь
 *     собирает сама проверка: она вызывает настоящий `StatsController::screenData` — тот самый
 *     код, который работает на странице, — и настоящий шаблон через `View`. Числа и цвета
 *     проверка считает своим счётом: формулу баллов и цветовую шкалу она повторяет текстом
 *     (как в SumScreenChecks), чтобы совпадение было доводом, а не отражением;
 *   - на копии базы — то, что видно только на настоящих данных: столбцы совпадают с рабочими
 *     днями группы, строки — со считаемыми музыкантами, клетки — с матрицей, а месяц без работы
 *     даёт таблицу без столбцов, а не «Нет данных». Группу проверка выбирает по данным, а не по
 *     имени (решение 32).
 *
 * Случаи выбраны по записке, а не по коду: пустая группа, месяц без работы, один блок столбцов
 * и несколько, сводная подтаблица частичных итогов, оба предела цветовой шкалы (шесть у дней,
 * шестнадцать у месяцев и годов), обе границы уровня (1 и 3), фиолетовая пометка клетки.
 *
 * Расхождение с v2, которое здесь закреплено: подпись дня — число без ведущего нуля («5»), а
 * в v2 `classPeriodDay` отдавала `format('d')`, то есть «05». Записано расхождением при сверке
 * записок; на числа и итоги оно не влияет.
 */
final class StatisticsChecks
{
    /** Дата внутри показанного месяца: адрес экрана статистики — группа и любая дата периода. */
    private const DAY = '2026-10-15';

    /** Столбцов в таблице у выдуманных случаев: предел из настройки — не тот, что в базе, чтобы видеть правило. */
    private const COLUMNS = 5;

    /** Пределы цветовой шкалы: у дней шесть, у месяцев и годов шестнадцать (§16, решение 45). */
    private const LIMIT_DAYS = 6.0;
    private const LIMIT_MONTHS_YEARS = 16.0;

    /** Сколько задач о расхождении показывать: одна ошибка в клетке — это ещё сотня таких же. */
    private const SHOWN_PROBLEMS = 5;

    /** Границы учётного периода группы: нужны экрану, чтобы отличить пустую группу от пустого месяца. */
    private const BOUNDS = ['ПерваяДата' => '2019-10-07', 'ПоследняяДата' => '2026-12-10'];

    /** Короткие имена месяцев: проверка подписывает столбцы сама, по правилу из StatsRepository. */
    private const MONTH_LABELS = [
        1 => 'янв',
        2 => 'фев',
        3 => 'мар',
        4 => 'апр',
        5 => 'май',
        6 => 'июн',
        7 => 'июл',
        8 => 'авг',
        9 => 'сен',
        10 => 'окт',
        11 => 'ноя',
        12 => 'дек',
    ];

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        self::levelWords($runner);
        self::columnBlocks($runner);
        self::cellMark($runner);
        self::tableNumbers($runner);
        self::levelViews($runner);
        self::markup($runner);
        self::compareMode($runner);

        $runner->group('Экран статистики в базе');

        if ($pdo === null) {
            $runner->skip(
                'Экран статистики из базы',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        try {
            self::database($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Экран статистики из базы', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    // ─── Уровень показа из адреса ────────────────────────────────────────────────────────────

    /**
     * Уровень приходит из адреса: без него — дни, «1», «2», «3» — месяцы, годы и весь учётный
     * период. Всё прочее — не «показать как получится», а ошибка: адрес с опечаткой не должен
     * молча показывать не тот период.
     */
    private static function levelWords(CheckRunner $runner): void
    {
        $runner->group('Статистика: уровень из адреса');

        $runner->assertSame(1, StatsController::level(''), 'пустой level — дни: так открывают статистику из списка групп');
        $runner->assertSame(1, StatsController::level('   '), 'пробелы вместо уровня — тоже дни');
        $runner->assertSame(1, StatsController::level('1'), '«1» — дни');
        $runner->assertSame(2, StatsController::level('2'), '«2» — месяцы года');
        $runner->assertSame(3, StatsController::level('3'), '«3» — годы учётного периода');
        $runner->assertSame(2, StatsController::level(' 2 '), 'лишние пробелы уровню не мешают');
        $runner->assertSame(null, StatsController::level('4'), 'четвёртого уровня нет: выше учётного периода некуда');
        $runner->assertSame(null, StatsController::level('0'), 'нулевого уровня нет');
        $runner->assertSame(null, StatsController::level('дни'), 'слово вместо числа — не уровень');
        $runner->assertSame(null, StatsController::level('2.0'), 'дробное число — не уровень');
        $runner->assertSame(null, StatsController::level('-1'), 'отрицательный уровень — не уровень');
    }

    // ─── Столбцы и блоки таблиц ──────────────────────────────────────────────────────────────

    /**
     * Столбцов в таблице не больше предела (настройка `statistics.columns_per_table`), но и не
     * меньше: обрывка из одного столбца не бывает, а узкий последний блок добивается пустым
     * местом, чтобы строка музыканта осталась ровной (правило `$maximum_columns` из v2,
     * `classStatisticsTable.php`).
     */
    private static function columnBlocks(CheckRunner $runner): void
    {
        $runner->group('Статистика: блоки столбцов');

        $ten = StatsBlocks::split(self::days(10), self::COLUMNS);
        $runner->assertSame([5, 5], self::widthsOf($ten), 'десять столбцов при пределе пять — два блока по пять');
        $runner->assertSame([0, 0], self::paddingsOf($ten), 'ровные блоки пустым местом не добиваются');
        $runner->assertSame(['1—5', '6—10'], self::rangesOf($ten), 'подпись блока — его первый и последний столбцы');

        $twenty = StatsBlocks::split(self::days(20), 8);
        $runner->assertSame([7, 7, 6], self::widthsOf($twenty), 'двадцать столбцов при пределе восемь — 7, 7 и 6, а не 8, 8 и 4');
        $runner->assertSame([0, 0, 1], self::paddingsOf($twenty), 'узкий последний блок добивается пустым местом');
        $runner->assertSame(['1—7', '8—14', '15—20'], self::rangesOf($twenty), 'подписи блоков идут по столбцам без пропусков и повторов');

        $month = StatsBlocks::split(self::days(31), self::COLUMNS);
        $runner->assertSame([5, 5, 5, 5, 5, 5, 1], self::widthsOf($month), 'месяц из тридцати одного дня — семь блоков');
        $runner->assertSame([0, 0, 0, 0, 0, 0, 4], self::paddingsOf($month), 'у блока из одного столбца пустого места четыре клетки');
        $runner->assertSame('31', self::rangesOf($month)[6], 'подпись блока из одного столбца не удваивается');

        $six = StatsBlocks::split(self::days(6), self::COLUMNS);
        $runner->assertSame([3, 3], self::widthsOf($six), 'шесть столбцов при пределе пять — два блока по три: обрывка из одного столбца не бывает');

        $one = StatsBlocks::split(self::days(1), self::COLUMNS);
        $runner->assertSame([1], self::widthsOf($one), 'один столбец — один блок');

        $runner->assertSame([], StatsBlocks::split([], self::COLUMNS), 'без столбцов блоков нет: пустой набор достраивает экран');

        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): array => StatsBlocks::split(self::days(5), 0),
            'предел столбцов меньше одного — ошибка настройки, а не таблица без столбцов'
        );

        // Экран на десяти днях: подписи столбцов, слова в шапке и ширина разделителя.
        $days = self::days(10);
        $data = self::screen(self::matrix(StatsRepository::LEVEL_DAYS, $days, self::people($days)), self::DAY);

        $runner->assertSame(['1', '2', '3', '4', '5'], self::labelsOf($data, 0), 'первый блок — первые пять чисел месяца');
        $runner->assertSame(['6', '7', '8', '9', '10'], self::labelsOf($data, 1), 'второй блок — следующие пять');
        $runner->assertSame(2, count(self::headersOf($data)), 'блоков на экране столько же, сколько нарезал разбор');
        $runner->assertSame(
            self::url('/day/test_group/2026-10-01'),
            self::columnHref($data, 0, 0),
            'столбец дня ведёт на страницу этого дня: со статистики видно сам день'
        );
        $runner->assertSame(
            8,
            self::separatorWidth($data),
            'разделитель шире блока на два имени и итог: пустая строка на всю таблицу'
        );

        // Слова над правым столбцом выбираются по числу подтаблиц, а не по номеру блока
        // (решение 124): у нескольких блоков все они «частичный итог», а «итого» стоит
        // в сводной подтаблице.
        $runner->assertSame(
            ['частичный итог', 'частичный итог'],
            self::sumLabelsOf($data),
            'у двух блоков оба правых столбца — «частичный итог»: итог по строке стоит в сводной'
        );

        $oneDay = self::days(1);
        $single = self::screen(self::matrix(StatsRepository::LEVEL_DAYS, $oneDay, self::people($oneDay)), self::DAY);

        $runner->assertSame(
            ['итого'],
            self::sumLabelsOf($single),
            'у единственного блока «итого»: он и есть итог по строке'
        );
        $runner->assertSame(
            null,
            self::summaryOf($single),
            'из одного блока сводной подтаблицы нет: её столбцы повторили бы его шапку'
        );
    }

    // ─── Клетка: пометка и цвет ──────────────────────────────────────────────────────────────

    /**
     * Клетка отвечает на два вопроса сразу: работал ли человек в этом периоде (фиолетовая пометка)
     * и сколько он заработал (цвет по баллам). Пометка ставится на клетку, а не на строку, —
     * в одной строке соседствуют цветные периоды и фиолетовые.
     */
    private static function cellMark(CheckRunner $runner): void
    {
        $runner->group('Статистика: пометка и цвет клетки');

        $runner->assertSame(
            self::cell(true, 0.0, self::LIMIT_DAYS),
            StatsCell::of(0.0, 0, self::LIMIT_DAYS),
            'ни одной рабочей строки за период — клетка фиолетовая, и число в ней печатается'
        );
        $runner->assertSame(
            self::cell(false, 0.0, self::LIMIT_DAYS),
            StatsCell::of(0.0, 1, self::LIMIT_DAYS),
            'работал, а баллов не заработал — клетка не фиолетовая: ноль честный, а не «не работал»'
        );
        $runner->assertSame(
            self::cell(true, 4.5, self::LIMIT_DAYS),
            StatsCell::of(4.5, 0, self::LIMIT_DAYS),
            'пометка говорит про строки со статусом «ОК», а не про ноль баллов'
        );
        $runner->assertSame(
            self::cell(false, 0.0, self::LIMIT_DAYS),
            StatsCell::of(0.0, 0, self::LIMIT_DAYS, true),
            'в режиме сравнения фиолетовых клеток нет: там ноль значит «работали одинаково»'
        );
        $runner->assertSame(
            'e0e0e0',
            StatsCell::of(0.0, 0, self::LIMIT_DAYS, true)['color'],
            'и цвет у такой клетки есть: ноль разности — серый цвет той же шкалы, а не пустая клетка'
        );
        $runner->assertSame(
            'efd1d1',
            StatsCell::of(-8.0, 0, self::LIMIT_MONTHS_YEARS, true)['color'],
            'разность в минус («я заработал больше») уходит в красную сторону так же, как баллы'
        );
        $runner->assertSame(
            false,
            StatsCell::purple(0, true),
            'в режиме сравнения пометки нет и тогда, когда рабочих строк нет вовсе: спрашивается то же правило'
        );

        // Цвет — по числу баллов и пределу шкалы: шесть у дней, шестнадцать у месяцев и годов.
        $runner->assertSame(
            self::colour(6.0, self::LIMIT_DAYS),
            StatsCell::of(6.0, 1, self::LIMIT_DAYS)['color'],
            'цвет клетки считается той же шкалой, что у суммы за период'
        );
        $runner->assertSame(
            'c1ffc1',
            StatsCell::of(6.0, 1, self::LIMIT_DAYS)['color'],
            'шесть баллов при пределе шесть — конец шкалы дней'
        );
        $runner->assertSame(
            'd1efd1',
            StatsCell::of(8.0, 1, self::LIMIT_MONTHS_YEARS)['color'],
            'восемь баллов при пределе шестнадцать — та же шкала, но бледнее'
        );
        $runner->assertSame(
            'e0e0e0',
            StatsCell::of(0.0, 1, self::LIMIT_DAYS)['color'],
            'ноль баллов — серый цвет шкалы, а не белый и не пустой'
        );
        $runner->assertSame(
            'efd1d1',
            StatsCell::of(-8.0, 1, self::LIMIT_MONTHS_YEARS)['color'],
            'отрицательные баллы уходят в красную сторону шкалы'
        );
        $runner->assertSame(
            '',
            StatsCell::of(2.0, 0, self::LIMIT_DAYS)['color'],
            'у фиолетовой клетки цвета нет: под фоном класса он всё равно не виден'
        );

        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): array => StatsCell::of(1.0, 1, 0.0),
            'предел шкалы меньше нуля — ошибка настройки, а не клетка без цвета'
        );
    }

    // ─── Числа в таблице: клетки, частичные итоги, цвета ─────────────────────────────────────

    /**
     * Правый столбец подтаблицы блока — частичный итог, то есть сумма собственных столбцов блока;
     * в сводной подтаблице те же числа стоят по столбцам блоков, а справа — итог по строке.
     * Нарастающих сумм на экране нет (решение 124): по сводной должно быть видно, сколько человек
     * набрал в самом блоке, а не сколько он набрал к его концу. Цвет и у частичного итога, и у итога
     * считается той же шкалой, что у клеток, — по тому числу, которое напечатано.
     */
    private static function tableNumbers(CheckRunner $runner): void
    {
        $runner->group('Статистика: числа в таблице');

        $days = self::days(10);
        $data = self::screen(self::matrix(StatsRepository::LEVEL_DAYS, $days, self::people($days)), self::DAY);
        $rows = self::rowsOf($data);

        $runner->assertSame(3, count($rows), 'строка на каждого музыканта, никто не потерян');
        $runner->assertSame(['1—5', '6—10'], (self::summaryOf($data) ?? [])['columns'] ?? null, 'из двух блоков сводная таблица есть: два диапазона по блокам');
        $runner->assertSame(
            3,
            (self::summaryOf($data) ?? [])['padding'] ?? null,
            'в сводной два столбца из пяти столбцов блока: три клетки перед «итого» пустые'
        );

        // Клетки: число баллов с тремя знаками и запятой, пометка — по числу рабочих строк.
        $problems = [];
        $purple = 0;

        foreach ($rows as $person => $row) {
            $cell = 0;

            foreach ($row['blocks'] as $block) {
                foreach ($block['cells'] as $index => $shown) {
                    $period = $cell;
                    $expected = self::pointsText(self::samplePoints($person, $period));
                    $worked = self::sampleWorking($person, $period) > 0;

                    if ($shown['text'] !== $expected) {
                        $problems[] = $row['Фамилия'] . ': столбец ' . ($period + 1) . ' — «'
                            . $shown['text'] . '», а по баллам — «' . $expected . '»';
                    }

                    if ($shown['purple'] !== !$worked) {
                        $problems[] = $row['Фамилия'] . ': столбец ' . ($period + 1) . ' — пометка '
                            . ($shown['purple'] ? 'стоит' : 'не стоит') . ' при ' . self::sampleWorking($person, $period)
                            . ' рабочих строках';
                    }

                    if ($shown['purple']) {
                        $purple++;
                    }

                    if (!$shown['purple'] && $shown['color'] !== self::colour(self::samplePoints($person, $period), self::LIMIT_DAYS)) {
                        $problems[] = $row['Фамилия'] . ': столбец ' . ($period + 1) . ' — цвет #' . $shown['color']
                            . ' вместо #' . self::colour(self::samplePoints($person, $period), self::LIMIT_DAYS);
                    }

                    $cell++;
                }
            }
        }

        $runner->assertSame([], self::first($problems), 'клетки: баллы, пометки и цвета — по своим числам');
        $runner->assertSame(
            self::purpleCount(),
            $purple,
            'фиолетовых клеток ровно столько, сколько периодов человек не работал'
        );

        // Частичные итоги блоков: каждый — сумма собственных столбцов блока, и цвет — по ней же.
        // Границы берутся у ответа экрана, а не считаются по COLUMNS: блок бывает и уже предела.
        $bounds = self::blockBounds($data);
        $problems = [];

        foreach ($rows as $person => $row) {
            foreach ($row['blocks'] as $block => $shown) {
                [$from, $to] = $bounds[$block] ?? [0, -1];
                $partial = self::sampleSum($person, $from, $to);

                if ($shown['blockTotal'] !== self::pointsText($partial)) {
                    $problems[] = $row['Фамилия'] . ': частичный итог блока ' . ($block + 1) . ' — «'
                        . $shown['blockTotal'] . '», а по его столбцам — «' . self::pointsText($partial) . '»';
                }

                if ($shown['blockColor'] !== self::colour($partial, self::LIMIT_DAYS)) {
                    $problems[] = $row['Фамилия'] . ': цвет частичного итога блока ' . ($block + 1) . ' — #'
                        . $shown['blockColor'] . ' вместо #' . self::colour($partial, self::LIMIT_DAYS);
                }
            }

            $total = self::sampleSum($person, 0, count($days) - 1);

            if ($row['total'] !== self::pointsText($total)) {
                $problems[] = $row['Фамилия'] . ': итог строки — «' . $row['total'] . '», а по столбцам — «'
                    . self::pointsText($total) . '»';
            }

            if ($row['totalColor'] !== self::colour($total, self::LIMIT_DAYS)) {
                $problems[] = $row['Фамилия'] . ': цвет итога строки — #' . $row['totalColor']
                    . ' вместо #' . self::colour($total, self::LIMIT_DAYS);
            }
        }

        $runner->assertSame([], self::first($problems), 'частичные итоги — суммы своих столбцов, итог строки — сумма всех');

        // Корректировка: столбца нет ни на одном уровне и ни при каких днях корректировок (решение 124).
        // Напечатанный столбец сторожат случаи разметки: они читают текст страницы, а здесь — ответ.
        $years = self::years(2);
        $withCorrections = self::screen(
            self::matrix(StatsRepository::LEVEL_YEARS, $years, self::people($years, 7.0), 2),
            self::DAY
        );

        $runner->assertTrue(
            !array_key_exists('showCorrection', $withCorrections),
            'дни корректировок в матрице есть, а столбца корректировки на экране нет'
        );
        $runner->assertSame(
            self::pointsText(self::sampleSum(0, 0, 1)),
            self::rowsOf($withCorrections)[0]['total'],
            'итог — это баллы столбцов, и только они: корректировка в него не входит'
        );

        // Сводная подтаблица: у двух и более блоков столбцами становятся сами блоки, справа — «итого».
        $month = self::days(16);
        $many = self::screen(self::matrix(StatsRepository::LEVEL_DAYS, $month, self::people($month)), self::DAY);
        $summary = self::summaryOf($many);

        $runner->assertSame(4, count(self::headersOf($many)), 'шестнадцать столбцов при пределе пять — четыре блока');
        $runner->assertSame(
            ['частичный итог', 'частичный итог', 'частичный итог', 'частичный итог'],
            self::sumLabelsOf($many),
            'у нескольких блоков все правые столбцы — «частичный итог»: «итого» стоит в сводной'
        );
        $runner->assertSame(3, count($summary['rows'] ?? []), 'в сводной таблице строка на каждого музыканта');
        $runner->assertSame(
            ['1—4', '5—8', '9—12', '13—16'],
            $summary['columns'] ?? null,
            'столбцы сводной подписаны диапазонами блоков'
        );
        $runner->assertSame(
            0,
            $summary['padding'] ?? null,
            'здесь сводная по ширине равна блоку: четыре блока — четыре столбца, добивать нечем'
        );
        $runner->assertSame(
            self::rowsOf($many)[0]['blocks'][2]['blockTotal'],
            $summary['rows'][0]['cells'][2]['text'] ?? null,
            'частичный итог блока — то же число, что в правом столбце самой подтаблицы этого блока'
        );

        $problems = [];
        $bounds = self::blockBounds($many);

        foreach ($summary['rows'] ?? [] as $person => $row) {
            $total = self::sampleSum($person, 0, count($month) - 1);

            if ($row['total'] !== self::pointsText($total)) {
                $problems[] = $row['Фамилия'] . ': итог в сводной таблице — «' . $row['total'] . '», а по столбцам — «'
                    . self::pointsText($total) . '»';
            }

            if ($row['totalColor'] !== self::colour($total, self::LIMIT_DAYS)) {
                $problems[] = $row['Фамилия'] . ': цвет итога в сводной таблице — #' . $row['totalColor']
                    . ' вместо #' . self::colour($total, self::LIMIT_DAYS);
            }

            foreach ($row['cells'] as $block => $shown) {
                [$from, $to] = $bounds[$block] ?? [0, -1];
                $partial = self::sampleSum($person, $from, $to);

                if ($shown['text'] !== self::pointsText($partial)) {
                    $problems[] = $row['Фамилия'] . ': частичный итог ' . ($block + 1) . ' в сводной таблице — «'
                        . $shown['text'] . '», а по столбцам блока — «' . self::pointsText($partial) . '»';
                }

                if ($shown['color'] !== self::colour($partial, self::LIMIT_DAYS)) {
                    $problems[] = $row['Фамилия'] . ': цвет частичного итога ' . ($block + 1) . ' в сводной таблице — #'
                        . $shown['color'] . ' вместо #' . self::colour($partial, self::LIMIT_DAYS);
                }
            }
        }

        $runner->assertSame([], self::first($problems), 'в сводной — частичные итоги своих блоков и итог строки');

        // Узкий последний блок: сводная добивается пустым местом до ширины самого широкого блока,
        // иначе её правый столбец не встал бы под правыми столбцами подтаблиц.
        $wide = self::screen(
            self::matrix(StatsRepository::LEVEL_DAYS, self::days(20), self::people(self::days(20))),
            self::DAY,
            8
        );

        $runner->assertSame([7, 7, 6], self::widthsOf($wide['columns']), 'двадцать столбцов при пределе восемь — 7, 7 и 6');
        $runner->assertSame(
            4,
            (self::summaryOf($wide) ?? [])['padding'] ?? null,
            'сводная из трёх столбцов добивается четырьмя пустыми клетками до семи столбцов блока'
        );
        $runner->assertSame(
            10,
            self::separatorWidth($wide),
            'ширина таблицы одна на все подтаблицы: семь столбцов блока и три клетки по краям'
        );
    }

    // ─── Уровни показа ───────────────────────────────────────────────────────────────────────

    /**
     * Три уровня отличаются не только столбцами: у дня месяц называется вместе с годом, у месяца
     * года нет — год стоит между стрелками, у всего учётного периода нет ни года, ни стрелок.
     * Дорога наверх всегда одна: со дней на месяцы, с месяцев на годы, с годов — никуда.
     */
    private static function levelViews(CheckRunner $runner): void
    {
        $runner->group('Статистика: уровни показа');

        // Первый уровень: месяц с годом, стрелки по месяцам, дорога наверх — на год.
        $days = self::days(3);
        $first = self::screen(self::matrix(StatsRepository::LEVEL_DAYS, $days, self::people($days)), self::DAY);

        $runner->assertSame(
            'Статистика работы группы Икс за октябрь 2026 г.',
            $first['title'],
            'на первом уровне период называется месяцем с годом'
        );
        $runner->assertSame('2026 г.', self::cornerOf($first)['before'], 'перед стрелками — год');
        $runner->assertSame('октябрь', self::cornerOf($first)['middle'], 'между стрелками — месяц');
        $runner->assertSame(true, self::cornerOf($first)['arrows'], 'на первом уровне стрелки есть');
        $runner->assertSame(
            self::levelHref('2026-09-01', 1),
            self::cornerOf($first)['prev'],
            'левая стрелка ведёт на предыдущий месяц'
        );
        $runner->assertSame(
            self::levelHref('2026-11-01', 1),
            self::cornerOf($first)['next'],
            'правая стрелка ведёт на следующий месяц'
        );
        $runner->assertSame(
            ['href' => self::levelHref(self::DAY, 2), 'text' => 'Показать статистику за 2026 г.'],
            self::higherOf($first),
            'дорога наверх ведёт на месяцы года'
        );

        // Второй уровень: год между стрелками, столбец ведёт на месяц, дорога наверх — на все годы.
        $months = self::months(3);
        $second = self::screen(self::matrix(StatsRepository::LEVEL_MONTHS, $months, self::people($months)), self::DAY);

        $runner->assertSame(
            'Статистика работы группы Икс за 2026 г.',
            $second['title'],
            'на втором уровне период называется годом'
        );
        $runner->assertSame('', self::cornerOf($second)['before'], 'на втором уровне года перед стрелками нет');
        $runner->assertSame('2026', self::cornerOf($second)['middle'], 'год стоит между стрелками');
        $runner->assertSame(true, self::cornerOf($second)['arrows'], 'на втором уровне стрелки есть');
        $runner->assertSame(
            self::levelHref('2025-10-01', 2),
            self::cornerOf($second)['prev'],
            'стрелки на втором уровне сдвигают год, а не месяц'
        );
        $runner->assertSame(self::levelHref('2027-10-01', 2), self::cornerOf($second)['next'], 'и вправо тоже год');
        $runner->assertSame(
            ['href' => self::levelHref(self::DAY, 3), 'text' => 'Показать статистику за весь учётный период'],
            self::higherOf($second),
            'дорога наверх ведёт на годы учётного периода'
        );
        $runner->assertSame(['янв', 'фев', 'мар'], self::labelsOf($second, 0), 'столбцы месяцев подписаны короткими именами');
        $runner->assertSame(
            self::levelHref('2026-01-01', 1),
            self::columnHref($second, 0, 0),
            'столбец месяца ведёт на статистику по этому месяцу, то есть на уровень ниже'
        );

        // Предел шкалы меняется вместе с уровнем: одни и те же баллы на дне и на месяце красит
        // по-разному (§16, решение 45). Сидоров работает через день, поэтому его последняя клетка
        // цветная и на первом уровне, и на втором.
        $runner->assertTrue(
            self::colour(1.125, self::LIMIT_DAYS) !== self::colour(1.125, self::LIMIT_MONTHS_YEARS),
            'одна и та же сумма при разных пределах шкалы красится по-разному'
        );
        $runner->assertSame(
            self::colour(1.125, self::LIMIT_DAYS),
            self::rowsOf($first)[2]['blocks'][0]['cells'][2]['color'],
            'на первом уровне клетка красится по шкале дней'
        );
        $runner->assertSame(
            self::colour(1.125, self::LIMIT_MONTHS_YEARS),
            self::rowsOf($second)[2]['blocks'][0]['cells'][2]['color'],
            'на втором уровне та же клетка красится по шкале месяцев'
        );

        // Третий уровень: ни стрелок, ни дороги наверх.
        $years = self::years(2);
        $third = self::screen(self::matrix(StatsRepository::LEVEL_YEARS, $years, self::people($years)), self::DAY);

        $runner->assertSame(
            'Статистика работы группы Икс за весь учётный период',
            $third['title'],
            'на третьем уровне период называется словами, а не годом'
        );
        $runner->assertSame(false, self::cornerOf($third)['arrows'], 'на третьем уровне стрелок нет: учётный период один');
        $runner->assertSame('', self::cornerOf($third)['before'], 'и года перед стрелками нет');
        $runner->assertSame('', self::cornerOf($third)['middle'], 'и между стрелками пусто');
        $runner->assertNull(self::higherOf($third), 'выше третьего уровня дороги нет');
        $runner->assertSame(['2019', '2020'], self::labelsOf($third, 0), 'столбцы годов подписаны годами');
        $runner->assertSame(
            self::levelHref('2019-01-01', 2),
            self::columnHref($third, 0, 0),
            'столбец года ведёт на статистику по этому году'
        );

        // Уровень вне 1..3 — ошибка кода, а не пустая таблица ни за какой период.
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): array => self::screen(self::matrix(4, self::years(1), []), self::DAY),
            'четвёртый уровень до экрана не доходит: он отсекается разбором адреса'
        );
    }

    // ─── Разметка ────────────────────────────────────────────────────────────────────────────

    /**
     * Разметку печатает настоящий шаблон, и проверяется она как текст: шапка с годом и стрелками,
     * разделители между подтаблицами, повтор строк в каждом блоке, сводная подтаблица с «итого»,
     * фиолетовые клетки и дорога наверх. Пустая группа и месяц без работы — два разных случая, и
     * различает их шаблон, а не проверка.
     */
    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Статистика: разметка');

        $days = self::days(10);
        $data = self::screen(self::matrix(StatsRepository::LEVEL_DAYS, $days, self::people($days)), self::DAY);
        $html = self::flatten(self::render($data));

        $runner->assertTrue(
            str_contains($html, '<span class="h">Статистика работы группы Икс за октябрь 2026 г.</span>'),
            'заголовок страницы называет группу и период'
        );
        $runner->assertTrue(
            str_contains(
                $html,
                '<tr class="head"><td colspan="2" class="navigation">2026 г.&nbsp;<a href="'
                . self::levelHref('2026-09-01', 1) . '">&lt;&lt;</a>&nbsp;октябрь&nbsp;<a href="'
                . self::levelHref('2026-11-01', 1) . '">&gt;&gt;</a></td>'
            ),
            'шапка блока: год, стрелки влево и вправо и месяц — как в v2'
        );
        $runner->assertTrue(
            str_contains($html, '<td><a href="' . self::url('/day/test_group/2026-10-01') . '">1</a></td>'),
            'число столбца — ссылка на страницу дня'
        );
        $runner->assertTrue(
            str_contains($html, '<tr class="white"><td colspan="8">&nbsp;</td></tr>'),
            'подтаблицы одной таблицы разделены пустой строкой на всю ширину'
        );
        $runner->assertSame(3, substr_count($html, '<tr class="head">'), 'шапка у каждой подтаблицы: две у блоков и одна у сводной');
        $runner->assertSame(
            2,
            substr_count($html, 'title="Иванов Пётр"'),
            'строка музыканта повторяется в каждой подтаблице блока: читать таблицу можно слева направо'
        );
        $runner->assertSame(
            2,
            substr_count($html, '<td>частичный итог</td>'),
            'у двух блоков оба правых столбца — «частичный итог»'
        );
        $runner->assertSame(1, substr_count($html, '<td>итого</td>'), '«итого» стоит один раз — в сводной подтаблице');
        $runner->assertSame(
            0,
            substr_count($html, '<thead>'),
            'настоящей шапки нет: шапка — своя строка <tr class="head"> у каждой подтаблицы'
        );
        $runner->assertSame(
            1,
            substr_count($html, '<table class="musicians">'),
            'таблица на экране одна: и подтаблицы, и сводная — её строки'
        );
        $runner->assertSame(14, substr_count($html, '<tr'), 'строк ровно столько, сколько их должно быть');

        // Сводная подтаблица: два имени — две клетки, перед «итого» — пустое место до ширины блока.
        $summaryHead = '<tr class="head"><td>Фамилия</td><td>Имя</td><td>1—5</td><td>6—10</td>'
            . '<td></td><td></td><td></td><td>итого</td></tr>';

        $runner->assertTrue(
            str_contains($html, $summaryHead),
            'в сводной «Фамилия» и «Имя» — две клетки, столбцы названы диапазонами блоков, а справа — «итого»'
        );
        $runner->assertSame(
            self::separatorWidth($data),
            substr_count($summaryHead, '<td'),
            'в шапке сводной столько же клеток, сколько в разделителе: ширина у всей таблицы одна'
        );
        $runner->assertSame(
            2,
            substr_count($html, '<td>Фамилия</td>'),
            '«Фамилия» — отдельная клетка в каждой подтаблице, кроме первой: там угол со стрелками'
        );
        $runner->assertSame(
            2,
            substr_count($html, '<td>Имя</td>'),
            'и «Имя» — тоже отдельная клетка: в одной клетке двух слов нет'
        );

        $runner->assertTrue(
            str_contains(
                $html,
                '<td class="points" style="background-color: #'
                . self::colour(self::samplePoints(0, 0), self::LIMIT_DAYS) . '">'
                . self::pointsText(self::samplePoints(0, 0)) . '</td>'
            ),
            'клетка работавшего покрашена по своим баллам'
        );
        $runner->assertTrue(
            str_contains($html, '<td class="points" style="background-color: #e0e0e0">+0,125</td>'),
            'малые баллы — у начала шкалы: серый цвет, а не белый'
        );
        $runner->assertTrue(
            str_contains($html, '<td class="points_ill">+0,250</td>'),
            'клетка неработавшего помечена фиолетовым, и число в ней на месте'
        );
        $runner->assertTrue(
            !str_contains($html, 'points_ill" style='),
            'у фиолетовой клетки нет цвета: пометка важнее оттенка'
        );
        $runner->assertTrue(
            !str_contains($html, 'корректировка'),
            'столбца корректировки на экране нет — ни в шапке, ни в строках (решение 124)'
        );
        $runner->assertTrue(
            str_contains($html, '<p><a href="' . self::levelHref(self::DAY, 2) . '">Показать статистику за 2026 г.</a></p>'),
            'дорога наверх стоит под таблицей'
        );

        // Третий уровень: ни стрелок, ни столбца корректировки — даже у группы с днями корректировок.
        $years = self::years(2);
        $third = self::flatten(
            self::render(self::screen(self::matrix(StatsRepository::LEVEL_YEARS, $years, self::people($years, 7.0), 2), self::DAY))
        );

        $runner->assertTrue(
            !str_contains($third, 'корректировка'),
            'у группы с корректировками столбца всё равно нет: он вернётся со своим этапом (§8)'
        );
        $runner->assertSame(1, substr_count($third, '<tr class="head">'), 'у единственного блока шапка одна');
        $runner->assertSame(1, substr_count($third, '<td>итого</td>'), 'у единственного блока правый столбец — «итого»');
        $runner->assertSame(
            0,
            substr_count($third, '<td>частичный итог</td>'),
            'частичного итога при одном блоке нет: он нужен, когда подтаблиц несколько'
        );
        $runner->assertSame(0, substr_count($third, '<tr class="white">'), 'и сводной подтаблицы нет: разделителя тоже');
        $runner->assertTrue(!str_contains($third, '&lt;&lt;'), 'на третьем уровне стрелок нет вовсе');
        $runner->assertTrue(!str_contains($third, 'Показать статистику за'), 'и дороги наверх тоже нет');

        // Группа без музыкантов: «Нет данных» вместо таблицы, но заголовок и дорога остаются.
        $noData = self::flatten(self::render(self::screen(self::matrix(StatsRepository::LEVEL_DAYS, [], []), self::DAY)));

        $runner->assertTrue(
            str_contains($noData, '<p class="no_data">Нет данных</p>'),
            'группа без музыкантов: слово «Нет данных» вместо таблицы'
        );
        $runner->assertTrue(!str_contains($noData, '<table'), 'группа без музыкантов: таблицы нет');
        $runner->assertTrue(
            str_contains($noData, 'Статистика работы группы Икс'),
            'группа без музыкантов: заголовок с группой остаётся — видно, куда попал'
        );
        $runner->assertTrue(
            str_contains($noData, 'Показать статистику за 2026 г.'),
            'группа без музыкантов: дорога наверх остаётся — из тупика надо выходить'
        );

        // Месяц без работы: таблица без столбцов, а не «Нет данных» (записка §7).
        $emptyMonth = self::flatten(
            self::render(self::screen(self::matrix(StatsRepository::LEVEL_DAYS, [], self::people([])), self::DAY))
        );

        $runner->assertTrue(!str_contains($emptyMonth, 'Нет данных'), 'месяц без работы — не «Нет данных»: группа работала, просто не тогда');
        $runner->assertTrue(str_contains($emptyMonth, '<td>итого</td>'), 'месяц без работы: шапка с итогом на месте');
        $runner->assertSame(1, substr_count($emptyMonth, '<tr class="head">'), 'месяц без работы: блок один, без столбцов');
        $runner->assertSame(
            1,
            substr_count($emptyMonth, 'title="Иванов Пётр"'),
            'месяц без работы: строки музыкантов на месте — таблица без столбцов, а не пустое место'
        );
        $runner->assertTrue(
            str_contains($emptyMonth, '<td colspan="2" class="navigation">'),
            'месяц без работы: угол таблицы остаётся, столбцов за ним нет'
        );
        $runner->assertTrue(
            str_contains($emptyMonth, '<td class="points_ill">' . "\u{00A0}0,000" . '</td>'),
            'месяц без работы: в клетках нули, а на месте знака — неразрывный пробел (решение 103)'
        );

        // Экранирование: в фамилии и имени приходит что угодно, разметкой это быть не должно.
        $escaped = self::flatten(self::render(self::screen(
            self::matrix(StatsRepository::LEVEL_DAYS, self::days(1), [[
                'Фамилия' => 'Иванов<b>',
                'Имя' => '<Пётр>',
                'Баллы' => ['2026-10-01' => 1.0],
                'РабочихСтрок' => ['2026-10-01' => 1],
                'Корректировка' => 0.0,
            ]]),
            self::DAY
        )));

        $runner->assertTrue(str_contains($escaped, '<td>Иванов&lt;b&gt;</td>'), 'знаки в фамилии не становятся разметкой');
        $runner->assertTrue(str_contains($escaped, '<td>&lt;Пётр&gt;</td>'), 'и в имени тоже');
        $runner->assertTrue(
            str_contains($escaped, 'title="Иванов&lt;b&gt; &lt;Пётр&gt;"'),
            'и во всплывающей подсказке тоже'
        );
        $runner->assertTrue(!str_contains($escaped, '<b>'), 'чужой разметки в ответе нет');
        $runner->assertSame(1, substr_count($escaped, '<table'), 'из одного блока сводной подтаблицы нет: она нужна от двух');
    }

    // ─── Режим сравнения ────────────────────────────────────────────────────────────────────

    /**
     * Режим сравнения собран показом по правилам v2 (решение 94, show_statistics.php): признак
     * `?compare` в адресе, открывается только смотрящему своей же группы и только когда у него
     * в этой группе есть своя строка («Учёт = 1»). В таблице тогда нет строки смотрящего,
     * в чужих клетках — разность «другой минус мой», пометок нет вовсе, а признак едет
     * по всем адресам экрана.
     *
     * Здесь же видно, почему цвета в сравнении не гаснут: ноль разности — это число («работали
     * одинаково»), и оно красится так же, как баллы. Гаснут только фиолетовые пометки.
     */
    private static function compareMode(CheckRunner $runner): void
    {
        $runner->group('Статистика: режим сравнения');

        $days = self::days(10);
        $matrix = self::matrix(StatsRepository::LEVEL_DAYS, $days, self::people($days));
        $dates = [];

        foreach ($days as $period) {
            $dates[] = (string) $period['key'];
        }

        // ── Обычный показ: о режиме говорит только ссылка «включить» ──
        $plain = self::screen($matrix, self::DAY, self::COLUMNS, null, null, 6, 16, 3, self::viewer());

        $runner->assertSame(false, $plain['compare'], 'без признака в адресе режим не включается');
        $runner->assertSame(null, $plain['compareExit'], 'вне режима и ссылки «выйти» нет');
        $runner->assertSame(
            ['href' => self::levelHref(self::DAY, 1, true), 'text' => 'Включить режим сравнения'],
            $plain['compareEnter'],
            'вне режима стоит ссылка «Включить режим сравнения»: тот же день и уровень, с признаком'
        );
        $runner->assertSame(
            3,
            count(self::rowsOf($plain)),
            'вне режима строка смотрящего на месте: убирает её одно сравнение'
        );
        $runner->assertSame(
            'Статистика работы группы Икс за октябрь 2026 г.',
            $plain['title'],
            'вне режима приписки к заголовку нет'
        );

        // ── Режим: своя группа, своя строка ──
        $data = self::compared($matrix, self::DAY, null, self::COLUMNS);
        $rows = self::rowsOf($data);

        $runner->assertSame(true, $data['compare'], 'своя группа и своя строка — режим открыт');
        $runner->assertSame(
            'Статистика работы группы Икс за октябрь 2026 г. (Режим сравнения)',
            $data['title'],
            'заголовок режима — слова v2: приписка « (Режим сравнения)»'
        );
        $runner->assertSame(
            'В этом режиме отображается разность между баллами других музыкантов группы и вашими баллами',
            $data['compareNote'],
            'пояснение над таблицей — слова v2: без него разность в клетке читается как баллы'
        );
        $runner->assertSame(
            ['href' => self::levelHref(self::DAY, 1), 'text' => 'Выйти из режима сравнения'],
            $data['compareExit'],
            'в режиме стоит ссылка «Выйти из режима сравнения»: тот же день и уровень, уже без признака'
        );
        $runner->assertSame(null, $data['compareEnter'], 'в режиме «включить» не предлагается: он уже включён');
        $runner->assertSame(
            ['Петров Илья', 'Сидоров Анна'],
            self::namesOf($rows),
            'из таблицы уходит ровно строка смотрящего: остаются все, и ни дня не работавший Петров тоже'
        );

        // ── Числа: разность «другой минус мой», цвет по разности, пометок нет ──
        // Смотрящий — Иванов: его баллы (период + 1) / 8, у Петрова вдвое больше, у Сидорова втрое.
        $who = ['Петров' => 1, 'Сидоров' => 2];
        $problems = [];

        foreach ($rows as $row) {
            $person = $who[(string) $row['Фамилия']] ?? -1;
            $cell = 0;
            $total = 0.0;

            foreach ($row['blocks'] as $block) {
                $partial = 0.0;

                foreach ($block['cells'] as $shown) {
                    $date = $dates[$cell] ?? '';
                    $diff = self::samplePoints($person, $cell) - self::samplePoints(0, $cell);
                    $total += $diff;
                    $partial += $diff;

                    if ($shown['text'] !== self::pointsText($diff)) {
                        $problems[] = $row['Фамилия'] . ' ' . $date . ': «' . $shown['text']
                            . '», а разность — «' . self::pointsText($diff) . '»';
                    }

                    if ($shown['purple']) {
                        $problems[] = $row['Фамилия'] . ' ' . $date
                            . ': в режиме сравнения клетка помечена фиолетовым';
                    }

                    if ($shown['color'] !== self::colour($diff, self::LIMIT_DAYS)) {
                        $problems[] = $row['Фамилия'] . ' ' . $date . ': цвет #' . $shown['color']
                            . ' вместо #' . self::colour($diff, self::LIMIT_DAYS);
                    }

                    $cell++;
                }

                if ($block['blockTotal'] !== self::pointsText($partial)) {
                    $problems[] = $row['Фамилия'] . ': частичный итог «' . $block['blockTotal']
                        . '», а сумма разностей — «' . self::pointsText($partial) . '»';
                }

                if ($block['blockPurple']) {
                    $problems[] = $row['Фамилия'] . ': в режиме сравнения итог помечен фиолетовым';
                }
            }

            if ($row['total'] !== self::pointsText($total)) {
                $problems[] = $row['Фамилия'] . ': итог «' . $row['total'] . '», а сумма разностей — «'
                    . self::pointsText($total) . '»';
            }
        }

        $runner->assertSame(
            [],
            $problems,
            'в сравнении — разности, их суммы и цвета по разностям; пометок нет вовсе'
        );

        // ── Ноль и минус разности: шкала та же, что у баллов ──
        $twoDays = self::days(2);
        $handful = self::compared(self::matrix(StatsRepository::LEVEL_DAYS, $twoDays, [
            [
                'Фамилия' => 'Иванов', 'Имя' => 'Пётр',
                'Баллы' => ['2026-10-01' => 1.0, '2026-10-02' => 0.0],
                'РабочихСтрок' => ['2026-10-01' => 1, '2026-10-02' => 0],
                'Корректировка' => 0.0,
            ],
            [
                'Фамилия' => 'Петров', 'Имя' => 'Илья',
                'Баллы' => ['2026-10-01' => 1.0, '2026-10-02' => 3.0],
                'РабочихСтрок' => ['2026-10-01' => 0, '2026-10-02' => 1],
                'Корректировка' => 0.0,
            ],
            [
                'Фамилия' => 'Сидоров', 'Имя' => 'Анна',
                'Баллы' => ['2026-10-01' => 0.0, '2026-10-02' => 1.0],
                'РабочихСтрок' => ['2026-10-01' => 0, '2026-10-02' => 0],
                'Корректировка' => 0.0,
            ],
        ]), self::DAY);

        $runner->assertSame(
            [
                self::cell(false, 0.0, self::LIMIT_DAYS),
                self::cell(false, 3.0, self::LIMIT_DAYS),
            ],
            self::marksOf($handful['rows'][0]['blocks'][0]['cells']),
            'ноль разности — серый цвет шкалы: оба в этот день не работали, но это «работали одинаково»'
        );
        $runner->assertSame(
            [
                self::cell(false, -1.0, self::LIMIT_DAYS),
                self::cell(false, 1.0, self::LIMIT_DAYS),
            ],
            self::marksOf($handful['rows'][1]['blocks'][0]['cells']),
            'минус разности («я заработал больше») красится красной стороной шкалы, а не гаснет'
        );
        $runner->assertSame(
            self::pointsText(-1.0),
            $handful['rows'][1]['blocks'][0]['cells'][0]['text'],
            'минус разности печатается тем же знаком, что и минус баллов'
        );

        // ── Стражи входа: чужая группа, нет своей строки, нет смотрящего ──
        $foreign = self::compared($matrix, self::DAY, self::viewer('чужая_группа'), self::COLUMNS);

        $runner->assertSame(false, $foreign['compare'], 'чужая группа: режим молча выключается — своей строки в ней нет');
        $runner->assertSame(null, $foreign['compareEnter'], 'чужая группа: и «включить» не предлагается');
        $runner->assertSame(null, $foreign['compareExit'], 'чужая группа: «выйти» тоже неоткуда');
        $runner->assertSame(3, count(self::rowsOf($foreign)), 'чужая группа: таблица как обычно, все строки на месте');
        $runner->assertSame(
            'Статистика работы группы Икс за октябрь 2026 г.',
            $foreign['title'],
            'чужая группа: и приписки в заголовке нет'
        );

        $stranger = self::compared(
            $matrix,
            self::DAY,
            self::viewer('test_group', 'Неизвестный', 'Некто'),
            self::COLUMNS
        );

        $runner->assertSame(false, $stranger['compare'], 'нет своей строки в группе — режим не открывается');
        $runner->assertSame(null, $stranger['compareEnter'], 'нет своей строки: и ссылки на включение нет');
        $runner->assertSame(3, count(self::rowsOf($stranger)), 'нет своей строки: таблица и не думает ничего убирать');

        $anon = self::screen($matrix, self::DAY, self::COLUMNS, null, null, 6, 16, 3, null, true);

        $runner->assertSame(false, $anon['compare'], 'без смотрящего режим не открывается: сравнивать некому');
        $runner->assertSame(null, $anon['compareEnter'], 'без смотрящего и ссылки нет');
        $runner->assertSame(3, count(self::rowsOf($anon)), 'без смотрящего никто и не уходит из таблицы');

        // ── В группе один человек: строка уходит, но это не «Нет данных» ──
        $alone = self::compared(
            self::matrix(StatsRepository::LEVEL_DAYS, $twoDays, [self::people($twoDays)[0]]),
            self::DAY
        );

        $runner->assertSame([], self::rowsOf($alone), 'сравнивать не с кем: своя строка уходит, и строк не остаётся');
        $runner->assertSame(false, $alone['empty'], 'но это не «Нет данных»: группа работала, просто в ней один человек');
        $runner->assertSame(true, $alone['compare'], 'режим и здесь включён: он про «сравнивать не с кем», а не про отказ');

        // ── Признак едет по всем адресам экрана — кроме ссылки на экран дня ──
        $runner->assertSame(
            self::levelHref('2026-09-01', 1, true),
            self::cornerOf($data)['prev'],
            'стрелка назад признак несёт: режим — это адрес, а не состояние где-то ещё'
        );
        $runner->assertSame(
            self::levelHref('2026-11-01', 1, true),
            self::cornerOf($data)['next'],
            'и стрелка вперёд тоже'
        );
        $runner->assertSame(
            self::levelHref(self::DAY, 2, true),
            (self::higherOf($data) ?? [])['href'] ?? null,
            'дорога наверх признак сохраняет: уровень меняется, а режим нет'
        );
        $runner->assertSame(
            self::url('/day/test_group/2026-10-01'),
            self::columnHref($data, 0, 0),
            'ссылка на экран дня признака не несёт: тот экран про день, а не про сравнение'
        );
        $runner->assertTrue(
            !str_contains(self::columnHref($data, 0, 0), 'compare'),
            'и признака в ней нет ни в каком виде'
        );

        $monthsView = self::compared(
            self::matrix(StatsRepository::LEVEL_MONTHS, self::months(3), self::people(self::months(3))),
            self::DAY,
            null,
            2
        );

        $runner->assertSame(
            self::levelHref('2026-01-01', 1, true),
            self::columnHref($monthsView, 0, 0),
            'столбец месяца признак несёт: с месяцев на дни того же месяца режим переезжает'
        );
        $runner->assertSame(
            self::levelHref(self::DAY, 3, true),
            (self::higherOf($monthsView) ?? [])['href'] ?? null,
            'и дорога наверх на этом уровне тоже'
        );

        // ── Разметка: слова режима над таблицей, пометок в таблице нет ──
        $html = self::flatten(self::render($data));

        $runner->assertTrue(
            str_contains($html, '<p>' . (string) $data['compareNote'] . '</p>'),
            'пояснение режима стоит над таблицей, сразу под заголовком'
        );
        $runner->assertTrue(
            str_contains(
                $html,
                '<p><a href="' . self::escaped((string) $data['compareExit']['href'])
                . '">Выйти из режима сравнения</a></p>'
            ),
            'ссылка «выйти» ведёт на тот же экран без признака'
        );
        $runner->assertTrue(!str_contains($html, 'Включить режим сравнения'), 'в режиме «включить» не предлагается');
        $runner->assertTrue(!str_contains($html, 'points_ill'), 'в режиме сравнения нет ни одной фиолетовой клетки');
        $runner->assertTrue(
            str_contains($html, '<span class="h">' . (string) $data['title'] . '</span>'),
            'и приписка режима стоит в заголовке'
        );

        $plainHtml = self::flatten(self::render($plain));

        $runner->assertTrue(
            str_contains(
                $plainHtml,
                '<p><a href="' . self::escaped(self::levelHref(self::DAY, 1, true))
                . '">Включить режим сравнения</a></p>'
            ),
            'вне режима ссылка «включить» стоит над таблицей и несёт признак'
        );
        $runner->assertTrue(
            !str_contains($plainHtml, (string) $data['compareNote']),
            'вне режима пояснения нет: числа там — баллы, а не разности'
        );
        $runner->assertTrue(
            str_contains($plainHtml, 'points_ill'),
            'вне режима пометки на месте: у Петрова фиолетовых клеток десять'
        );

        $noData = self::flatten(self::render(self::screen(
            self::matrix(StatsRepository::LEVEL_DAYS, [], []),
            self::DAY,
            self::COLUMNS,
            null,
            null,
            6,
            16,
            3,
            self::viewer(),
            true
        )));

        $runner->assertTrue(
            !str_contains($noData, 'режим сравнения'),
            'группа без дней: ссылок сравнения нет — в v2 они тоже стояли внутри ветки с днями'
        );
    }

    /**
     * Адрес так, как он стоит в разметке: амперсанд экранирован шаблоном (`e()`).
     *
     * Своим правилом, а не вызовом шаблонного помощника: проверка не должна зависеть от того,
     * что́ загружено у неё в окружении — она читает разметку, а не повторяет вид.
     */
    private static function escaped(string $href): string
    {
        return str_replace('&', '&amp;', $href);
    }

    // ─── Копия базы ──────────────────────────────────────────────────────────────────────────

    /**
     * Экран на настоящей копии: то, что видно только на данных. Группа выбирается по данным —
     * та, у которой больше всего считаемых музыкантов и есть занятость (решение 32): на пустой
     * группе проверять нечего.
     */
    private static function database(CheckRunner $runner, PDO $pdo): void
    {
        $group = self::pickGroup($pdo);

        if ($group === null) {
            $runner->skip('Экран статистики из базы', 'в копии нет группы со считаемыми музыкантами и занятостью');

            return;
        }

        $instrument = (string) $group['Инструмент'];
        $last = (string) $group['Последняя'];
        $repository = new StatsRepository($pdo);

        // ── Дни месяца: столбцы — рабочие дни группы, строки — считаемые музыканты ──
        $month = self::monthStart($last);
        $matrix = $repository->matrix($instrument, StatsRepository::LEVEL_DAYS, $month);
        $data = self::screen($matrix, $month);

        $runner->assertSame(
            self::workedDates($pdo, $instrument, $month, self::monthEnd($month)),
            self::shownDates($data),
            'дни месяца: столбцы — рабочие дни группы, по возрастанию и без лишних'
        );
        $runner->assertSame(
            self::accountedMusicians($pdo, $instrument),
            self::namesOf(self::rowsOf($data)),
            'дни месяца: строки — все считаемые музыканты группы, и никто лишний'
        );
        $runner->assertSame(false, $data['empty'], 'дни месяца: у группы с занятостью «Нет данных» не пишется');

        $problems = [];
        $dates = self::shownDates($data);
        $shown = self::rowsOf($data);

        foreach ($matrix['rows'] as $person => $row) {
            $cell = 0;

            if (!isset($shown[$person])) {
                $problems[] = 'в матрице есть строка, которой нет на экране: ' . $row['Фамилия'];

                continue;
            }

            foreach ($shown[$person]['blocks'] as $block) {
                foreach ($block['cells'] as $shownCell) {
                    $date = $dates[$cell] ?? '';
                    $points = (float) ($row['Баллы'][$date] ?? 0.0);
                    $working = (int) ($row['РабочихСтрок'][$date] ?? 0);

                    if ($shownCell['text'] !== self::pointsText($points)) {
                        $problems[] = $row['Фамилия'] . ' ' . $date . ': «' . $shownCell['text']
                            . '», а по матрице — «' . self::pointsText($points) . '»';
                    }

                    if ($shownCell['purple'] !== ($working === 0)) {
                        $problems[] = $row['Фамилия'] . ' ' . $date . ': пометка не сходится с ' . $working
                            . ' рабочими строками';
                    }

                    if (!$shownCell['purple'] && $shownCell['color'] !== self::colour($points, self::LIMIT_DAYS)) {
                        $problems[] = $row['Фамилия'] . ' ' . $date . ': цвет #' . $shownCell['color']
                            . ' вместо #' . self::colour($points, self::LIMIT_DAYS);
                    }

                    $cell++;
                }
            }
        }

        $runner->assertSame([], self::first($problems), 'дни месяца: числа, цвета и пометки — по матрице');

        // ── Сводная подтаблица на настоящих числах: частичные итоги блоков и итог строки ──
        $summary = self::summaryOf($data);

        $runner->assertSame(
            count(self::headersOf($data)) > 1,
            $summary !== null,
            'дни месяца: сводная подтаблица есть ровно тогда, когда блоков больше одного'
        );

        if ($summary !== null) {
            $problems = [];
            $bounds = self::blockBounds($data);

            foreach ($summary['rows'] as $person => $row) {
                $total = 0.0;

                foreach ($dates as $date) {
                    $total += (float) ($matrix['rows'][$person]['Баллы'][$date] ?? 0.0);
                }

                if ($row['total'] !== self::pointsText($total)) {
                    $problems[] = $row['Фамилия'] . ': итог в сводной — «' . $row['total'] . '», а по столбцам — «'
                        . self::pointsText($total) . '»';
                }

                foreach ($row['cells'] as $block => $shown) {
                    [$from, $to] = $bounds[$block] ?? [0, -1];
                    $partial = 0.0;

                    for ($cell = $from; $cell <= $to; $cell++) {
                        $partial += (float) ($matrix['rows'][$person]['Баллы'][$dates[$cell] ?? ''] ?? 0.0);
                    }

                    if ($shown['text'] !== self::pointsText($partial)) {
                        $problems[] = $row['Фамилия'] . ': частичный итог ' . ($block + 1) . ' — «'
                            . $shown['text'] . '», а по столбцам блока — «' . self::pointsText($partial) . '»';
                    }

                    if ($shown['color'] !== self::colour($partial, self::LIMIT_DAYS)) {
                        $problems[] = $row['Фамилия'] . ': цвет частичного итога ' . ($block + 1) . ' — #'
                            . $shown['color'] . ' вместо #' . self::colour($partial, self::LIMIT_DAYS);
                    }
                }
            }

            $runner->assertSame(
                [],
                self::first($problems),
                'дни месяца: в сводной — частичные итоги своих блоков и итог строки, всё по матрице'
            );
        }

        // ── Месяцы года: столбцы — месяцы, в которые группа работала ──
        $year = substr($last, 0, 4);
        $months = $repository->matrix($instrument, StatsRepository::LEVEL_MONTHS, $last);
        $monthData = self::screen($months, $last);

        $runner->assertSame(
            self::workedMonths($pdo, $instrument, $year . '-01-01', $year . '-12-31'),
            self::shownDates($monthData),
            'месяцы года: столбцы — месяцы работы группы'
        );
        $runner->assertSame(
            self::monthLabelsOf(self::shownDates($monthData)),
            self::allLabelsOf($monthData),
            'месяцы года: подписи — короткие имена месяцев'
        );

        $problems = [];
        $monthDates = self::shownDates($monthData);
        $shownMonths = self::rowsOf($monthData);

        foreach ($months['rows'] as $person => $row) {
            if (!isset($shownMonths[$person])) {
                $problems[] = 'в матрице месяцев есть строка, которой нет на экране: ' . $row['Фамилия'];

                continue;
            }

            $cell = 0;

            foreach ($shownMonths[$person]['blocks'] as $block) {
                foreach ($block['cells'] as $shownCell) {
                    $date = $monthDates[$cell] ?? '';
                    $points = (float) ($row['Баллы'][$date] ?? 0.0);

                    if (!$shownCell['purple'] && $shownCell['color'] !== self::colour($points, self::LIMIT_MONTHS_YEARS)) {
                        $problems[] = $row['Фамилия'] . ' ' . $date . ': цвет #' . $shownCell['color']
                            . ' вместо #' . self::colour($points, self::LIMIT_MONTHS_YEARS);
                    }

                    $cell++;
                }
            }
        }

        $runner->assertSame([], self::first($problems), 'месяцы года: цвет считается по шкале месяцев, а не дней');

        // ── Годы учётного периода: итог — сумма баллов столбцов, и только они ──
        $years = $repository->matrix($instrument, StatsRepository::LEVEL_YEARS, $last);
        $yearData = self::screen($years, $last);

        $runner->assertSame(
            self::accountedMusicians($pdo, $instrument),
            self::namesOf(self::rowsOf($yearData)),
            'годы: строки — все считаемые музыканты группы'
        );

        $problems = [];
        $shownYears = self::rowsOf($yearData);

        foreach ($years['rows'] as $person => $row) {
            if (!isset($shownYears[$person])) {
                $problems[] = 'в матрице лет есть строка, которой нет на экране: ' . $row['Фамилия'];

                continue;
            }

            $shownRow = $shownYears[$person];
            $sum = 0.0;

            foreach ($row['Баллы'] as $points) {
                $sum += (float) $points;
            }

            if ($shownRow['total'] !== self::pointsText($sum)) {
                $problems[] = $row['Фамилия'] . ': итог «' . $shownRow['total'] . '», а сумма баллов — «'
                    . self::pointsText($sum) . '»';
            }

            if ($shownRow['totalColor'] !== self::colour($sum, self::LIMIT_MONTHS_YEARS)) {
                $problems[] = $row['Фамилия'] . ': цвет итога #' . $shownRow['totalColor']
                    . ' вместо #' . self::colour($sum, self::LIMIT_MONTHS_YEARS);
            }
        }

        $runner->assertSame(
            [],
            self::first($problems),
            'годы: итог — сумма баллов, и только они (решение 124)'
        );

        // ── Разметка настоящего экрана: тот же шаблон, что на сайте, на настоящих числах ──
        $html = self::flatten(self::render(self::screen($matrix, $month, self::COLUMNS, self::screenGroup($group))));
        $problems = [];

        foreach (self::namesOf(self::rowsOf($data)) as $name) {
            if (!str_contains($html, 'title="' . $name . '"')) {
                $problems[] = 'в разметке нет строки музыканта: ' . $name;
            }
        }

        $runner->assertSame([], self::first($problems), 'разметка из базы: у каждого считаемого музыканта есть строка');
        $runner->assertSame(
            count(self::headersOf($data)) + (self::summaryOf($data) === null ? 0 : 1),
            substr_count($html, '<tr class="head">'),
            'разметка из базы: шапка у каждой подтаблицы — у блоков и у сводной'
        );
        $runner->assertTrue(
            !str_contains($html, 'корректировка'),
            'разметка из базы: столбца корректировки нет и на настоящих данных'
        );
        $runner->assertTrue(
            str_contains($html, (string) $group['Ирм']),
            'разметка из базы: в заголовке стоит название группы'
        );
        $runner->assertTrue(
            str_contains($html, '/statistics/' . (string) $group['Instrument'] . '/'),
            'разметка из базы: дороги ведут в статистику той же группы'
        );

        // ── Режим сравнения на настоящих числах: своя строка уходит, в чужих клетках — разность ──
        $mine = $matrix['rows'][0] ?? null;

        if ($mine === null) {
            return;
        }

        $compareData = self::compared(
            $matrix,
            $month,
            self::viewer($instrument, (string) $mine['Фамилия'], (string) $mine['Имя']),
            self::COLUMNS,
            self::screenGroup($group)
        );
        $others = [];

        foreach ($matrix['rows'] as $index => $row) {
            if ($index > 0) {
                $others[] = $row;
            }
        }

        $shownOthers = self::rowsOf($compareData);

        $runner->assertSame(
            true,
            $compareData['compare'],
            'режим сравнения из базы: смотрящий своей группы и своей строки — режим открыт'
        );
        $runner->assertSame(
            self::namesOf($others),
            self::namesOf($shownOthers),
            'режим сравнения из базы: строка смотрящего убрана, остальные на месте'
        );

        $problems = [];
        $compareDates = self::shownDates($compareData);

        foreach ($shownOthers as $index => $row) {
            $other = $others[$index] ?? null;

            // Лишняя строка на экране — это уже сказано случаем выше; здесь о ней говорится
            // ещё раз, потому что разности считать не с чем, а молча пропустить её нельзя.
            if ($other === null) {
                $problems[] = 'на экране лишняя строка: ' . $row['Фамилия'] . ' ' . $row['Имя'];

                continue;
            }

            $cell = 0;

            foreach ($row['blocks'] as $block) {
                foreach ($block['cells'] as $shownCell) {
                    $date = $compareDates[$cell] ?? '';
                    $diff = (float) ($other['Баллы'][$date] ?? 0.0) - (float) ($mine['Баллы'][$date] ?? 0.0);

                    if ($shownCell['text'] !== self::pointsText($diff)) {
                        $problems[] = $row['Фамилия'] . ' ' . $date . ': «' . $shownCell['text']
                            . '», а по сырым баллам разность — «' . self::pointsText($diff) . '»';
                    }

                    if ($shownCell['purple']) {
                        $problems[] = $row['Фамилия'] . ' ' . $date
                            . ': в режиме сравнения клетка помечена фиолетовым';
                    }

                    if ($shownCell['color'] !== self::colour($diff, self::LIMIT_DAYS)) {
                        $problems[] = $row['Фамилия'] . ' ' . $date . ': цвет #' . $shownCell['color']
                            . ' вместо #' . self::colour($diff, self::LIMIT_DAYS);
                    }

                    $cell++;
                }
            }
        }

        $runner->assertSame(
            [],
            self::first($problems),
            'режим сравнения из базы: числа — разность с баллами смотрящего, цвет — по разности'
        );
    }

    // ─── Копия базы: выбор группы и свои счета ───────────────────────────────────────────────

    /**
     * Группа для случаев на копии — самая полная из тех, у которых есть и считаемые музыканты,
     * и занятость (решение 32): на пустой группе проверять нечего.
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null,
     *               Последняя: string}|null
     */
    private static function pickGroup(PDO $pdo): ?array
    {
        $statement = $pdo->prepare(
            'SELECT g.Инструмент AS Инструмент, g.Instrument AS Instrument, g.Ирм AS Ирм,'
            . ' g.НормаОплаты AS НормаОплаты,'
            . ' (SELECT COUNT(*) FROM Музыканты m'
            . '  WHERE m.Инструмент = g.Инструмент AND m.Учёт = 1) AS Считаемых,'
            . ' (SELECT COUNT(*) FROM Занятость z WHERE z.Инструмент = g.Инструмент) AS Строк,'
            . ' (SELECT MAX(z.Дата) FROM Занятость z WHERE z.Инструмент = g.Инструмент) AS Последняя'
            . ' FROM Группы g'
        );
        $statement->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $best = null;
        $bestCount = 0;
        $bestRows = 0;

        foreach ($rows as $row) {
            $count = (int) $row['Считаемых'];
            $rowCount = (int) $row['Строк'];
            $last = $row['Последняя'] === null ? '' : (string) $row['Последняя'];

            if ($count === 0 || $rowCount === 0 || $last === '') {
                continue;
            }

            // Больше считаемых музыкантов — лучше; при равном числе — та, где больше строк.
            if ($count < $bestCount || ($count === $bestCount && $rowCount <= $bestRows)) {
                continue;
            }

            $bestCount = $count;
            $bestRows = $rowCount;
            $best = [
                'Инструмент' => (string) $row['Инструмент'],
                'Instrument' => (string) $row['Instrument'],
                'Ирм' => (string) $row['Ирм'],
                'НормаОплаты' => $row['НормаОплаты'] === null ? null : (float) $row['НормаОплаты'],
                'Последняя' => $last,
            ];
        }

        return $best;
    }

    /**
     * Группа в той записи, которую ждёт экран: без последней даты — она нужна только проверке.
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null,
     *              Последняя: string} $group
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}
     */
    private static function screenGroup(array $group): array
    {
        return [
            'Инструмент' => $group['Инструмент'],
            'Instrument' => $group['Instrument'],
            'Ирм' => $group['Ирм'],
            'НормаОплаты' => $group['НормаОплаты'],
        ];
    }

    /**
     * Все считаемые музыканты группы — тот состав, что обязан быть в таблице целиком.
     *
     * @return list<string>  «Фамилия Имя» по возрастанию
     */
    private static function accountedMusicians(PDO $pdo, string $instrument): array
    {
        $statement = $pdo->prepare(
            'SELECT m.Фамилия AS Фамилия, m.Имя AS Имя'
            . ' FROM Музыканты m'
            . ' WHERE m.Инструмент = ? AND m.Учёт = 1'
        );
        $statement->execute([$instrument]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return self::namesOf($rows);
    }

    /**
     * Даты, в которые группа работала за период, — по возрастанию: столбцами становятся именно они.
     *
     * @return list<string>
     */
    private static function workedDates(PDO $pdo, string $instrument, string $from, string $to): array
    {
        $statement = $pdo->prepare(
            'SELECT DISTINCT z.Дата AS Дата'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m'
            . '  ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' WHERE z.Инструмент = ? AND m.Учёт = 1 AND z.Дата BETWEEN ? AND ?'
            . ' ORDER BY z.Дата'
        );
        $statement->execute([$instrument, $from, $to]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $dates = [];

        foreach ($rows as $row) {
            $dates[] = (string) $row['Дата'];
        }

        return $dates;
    }

    /**
     * Первые числа месяцев, в которые группа работала, — по возрастанию.
     *
     * @return list<string>
     */
    private static function workedMonths(PDO $pdo, string $instrument, string $from, string $to): array
    {
        $statement = $pdo->prepare(
            "SELECT DISTINCT DATE_FORMAT(z.Дата, '%Y-%m-01') AS Месяц"
            . ' FROM Занятость z'
            . ' JOIN Музыканты m'
            . '  ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' WHERE z.Инструмент = ? AND m.Учёт = 1 AND z.Дата BETWEEN ? AND ?'
            . ' ORDER BY Месяц'
        );
        $statement->execute([$instrument, $from, $to]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $months = [];

        foreach ($rows as $row) {
            $months[] = (string) $row['Месяц'];
        }

        return $months;
    }

    // ─── Копия базы: свои счета и сравнение списков ──────────────────────────────────────────

    /** Первое число месяца, в который попадает дата. */
    private static function monthStart(string $date): string
    {
        return substr($date, 0, 8) . '01';
    }

    /** Последнее число месяца, начатого этой датой. */
    private static function monthEnd(string $date): string
    {
        return (new DateTimeImmutable($date))->format('Y-m-t');
    }

    /**
     * «Фамилия Имя» по возрастанию — так два списка сравниваются независимо от порядка строк в базе.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private static function namesOf(array $rows): array
    {
        $names = [];

        foreach ($rows as $row) {
            $names[] = (string) $row['Фамилия'] . ' ' . (string) $row['Имя'];
        }

        sort($names);

        return $names;
    }

    /**
     * Что не сошлось — первыми пятью строками: расхождений может быть столько же, сколько клеток
     * в месяце, и повторять их все в отчёте незачем.
     *
     * @param list<string> $problems
     *
     * @return list<string>
     */
    private static function first(array $problems): array
    {
        if (count($problems) <= self::SHOWN_PROBLEMS) {
            return $problems;
        }

        return array_merge(
            array_slice($problems, 0, self::SHOWN_PROBLEMS),
            ['…и ещё ' . (count($problems) - self::SHOWN_PROBLEMS) . ' расхождений']
        );
    }

    use StatisticsChecks_Helpers;
}
