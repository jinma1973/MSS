<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Day\CalendarNames;
use App\Domain\Sum\PeriodRange;
use App\Domain\Sum\PointsColor;
use App\Domain\Sum\PointsDiagram;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MetaRepository;
use App\Infrastructure\Database\PeriodRepository;
use App\Infrastructure\Database\SettingsRepository;
use App\Infrastructure\Database\SqlLog;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\Date\DateText;
use App\Support\View\Format;
use App\Support\View\View;
use InvalidArgumentException;

/**
 * Экран суммы за период: /sum/{группа}?from=ГГГГ-ММ-ДД&to=ГГГГ-ММ-ДД&details&view=table
 * (architecture.md §5 и §6).
 *
 * Три вида одной страницы — те же, что в v2 (show_sum.php): диаграмма баллов, таблица баллов
 * и «дни и часы работы». Вид выбирается адресом: по умолчанию диаграмма, `view=table` — таблица
 * баллов, `details` — «дни и часы работы». `view=svg` называется явно: он же и умолчание, но так
 * диаграмму зовут ссылки, которые печатает сам экран. Вид не из списка — это адрес, которого нет:
 * 404 со списком групп, как у нечитаемой даты на экране дня. Показать вместо диаграммы таблицу
 * значило бы ответить не на тот вопрос, который задал человек.
 *
 * Отличия от v2 в адресе — оба следствия одной причины, отказа от переадресации:
 *
 *   - в v2 отсутствующая дата подставлялась ответом 302, и адрес в браузере менялся на другой;
 *     здесь период разбирается на месте (PeriodRange), и тот же результат приходит одним ответом;
 *   - в v2 вид задавался флагами `html` (таблица) и `details`, а по умолчанию показывалась
 *     диаграмма. В v3 умолчание то же — диаграмма (решение 126), а таблица включается флагом
 *     `view=table`: он называет её так же прямо, как в v2 её называл `html`.
 *
 * Чего здесь нет: ни одного правила счёта и ни одной подписи. Числа приходят из PeriodRepository
 * (формула — в PointsSql, одна на всё приложение), слова взяты из v2 буквально, разметка — в шаблонах.
 * Единственное, что решается здесь, — какой из трёх видов показать и что напечатать, если период
 * не понять или показывать нечего.
 *
 * «Сегодня» здесь — часы сервера: им закрывается период у группы без дней. Сдвиг дня (настройка
 * calendar.day_offset, §16) читает точка входа, и им открывается пункт меню «Календарь работы»
 * (решение 97), а экраны день из адреса только показывают. Запись даты в строке периода
 * и знаков у баллов тоже настройки (§16), и приходят они сюда числами: сборка данных чистая
 * и настроек не читает. Знаков у суммы своя настройка — display.sum_precision (решение 127):
 * здесь баллы печатают и таблица, и диаграмма, и число знаков у обоих видов одно.
 */
final class SumController
{
    /** Виды экрана; значение вида — оно же значение вида в адресе (view=svg). */
    private const MODE_TABLE = 'table';
    private const MODE_DIAGRAM = 'svg';
    private const MODE_DETAILS = 'details';

    /** Вид, которого в адресе нет: период не понять — показывать нечего. */
    private const MODE_PROBLEM = 'problem';

    public function __construct(
        private readonly Config $config,
        private readonly View $view,
        private readonly SqlLog $sqlLog,
    ) {
    }

    /**
     * @param array<string, string> $params
     */
    public function show(array $params): void
    {
        // Адрес приходит закодированным: имя группы может быть кириллицей или с пробелом.
        $latin = rawurldecode((string) ($params['group'] ?? ''));
        // Значения адреса — только строки: массив (?from[]=1) это не дата и не вид, поэтому он
        // читается как «значения нет», а не как ошибка в нём.
        $from = is_string($_GET['from'] ?? null) ? (string) $_GET['from'] : null;
        $to = is_string($_GET['to'] ?? null) ? (string) $_GET['to'] : null;
        $view = is_string($_GET['view'] ?? null) ? (string) $_GET['view'] : '';
        // Режим «дни и часы работы» включается самим наличием details в адресе — как в v2 (isset),
        // а не его значением: форма передаёт его скрытым полем с пустым значением.
        $details = isset($_GET['details']) && !is_array($_GET['details']);

        // Соединение со счётчиком запросов (§16): время каждого запроса уходит в подвал
        // страницы. Счётчик выключен по умолчанию, и тогда это обычное соединение.
        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $groups = new GroupRepository($pdo);
        $group = $groups->byLatin($latin) ?? $groups->byRussian($latin);

        if ($group === null || !in_array($view, ['', self::MODE_TABLE, self::MODE_DIAGRAM], true)) {
            $this->notFound($groups);

            return;
        }

        $instrument = $group['Инструмент'];
        $settings = new Settings($this->config, new SettingsRepository($pdo));
        $bounds = (new MetaRepository($pdo))->dates($instrument);
        $period = PeriodRange::of(
            $from,
            $to,
            $bounds['ПерваяДата'],
            $bounds['ПоследняяДата'],
            DateText::today()
        );
        $mode = self::mode($period, $view, $details);

        // Запрос выполняется только тот, который нужен показанному виду: «дни и часы работы» — это
        // отдельное чтение, и на таблице баллов оно не нужно (записка, §6).
        $periods = new PeriodRepository($pdo);
        $points = [];
        $days = [];

        if ($mode === self::MODE_TABLE || $mode === self::MODE_DIAGRAM) {
            $points = $periods->pointsByMusician($instrument, (string) $period->from, (string) $period->to);
        } elseif ($mode === self::MODE_DETAILS) {
            $days = $periods->daysAndHours($instrument, (string) $period->from, (string) $period->to);
        }

        $data = self::screenData(
            $group,
            $period,
            $mode,
            $points,
            $days,
            self::address($latin),
            $from,
            $to,
            $settings->int('display.sum_precision'),
            $settings->text('calendar.date_format')
        );

        // Диаграмма собирается отдельным шаблоном: она целиком помещается в строку и потому
        // проверяется отдельно от таблицы — так же, как календарь экрана дня.
        $data['diagramHtml'] = $mode === self::MODE_DIAGRAM
            ? $this->view->renderPartial('sum/diagram.php', $data)
            : '';

        $this->view->render('sum/show.php', $data);
    }

    /**
     * Что показывать: диаграмму баллов, таблицу баллов, «дни и часы работы» или слова о непонятом
     * периоде.
     *
     * Умолчание — диаграмма: баллы группы, как в v2, и на этот адрес ведут пункт меню, переход после
     * входа и «Сумма» в карточке группы (решение 126). Таблица называется прямо, `view=table`: это те
     * же числа, но столбцом, и она нужна тому, кто её попросил. `details` сильнее умолчания — иначе
     * ссылка «Показать дни и часы работы», которая ведёт без `view`, открывала бы диаграмму.
     *
     * Диаграмма — самый явный вид: если в адресе стоит view=svg, показывается она, даже когда рядом
     * стоит details. Такой адрес — противоречие, а не просьба; зато ссылки, которые печатает экран,
     * никогда не складывают два вида вместе.
     *
     * Функция открыта для проверок по той же причине, что screenData: выбор вида — это правило,
     * и проверять его надо без базы и без разметки, на одних значениях адреса.
     */
    public static function mode(PeriodRange $period, string $view, bool $details): string
    {
        if (!$period->isUsable()) {
            return self::MODE_PROBLEM;
        }

        if ($view === self::MODE_DIAGRAM) {
            return self::MODE_DIAGRAM;
        }

        if ($details) {
            return self::MODE_DETAILS;
        }

        return $view === self::MODE_TABLE ? self::MODE_TABLE : self::MODE_DIAGRAM;
    }

    /**
     * Данные экрана суммы — то, что получают шаблоны, и то, чем проверяется разметка.
     *
     * Функция нарочно чистая: ни соединения, ни настроек внутри, всё приходит аргументами — как
     * screenData экрана дня. Поэтому разметку суммы можно проверить на выдуманных строках и без базы,
     * а здесь это важнее, чем где-либо: именно разметка решает, что заказчик увидит за человека,
     * который за период не работал, за нулевые баллы и за пустой период.
     *
     * Ключи ответа — то, что читают шаблоны:
     *
     *   group, address                   — группа и адрес экрана (он же действие формы);
     *   mode, title                      — что показано и что написано над этим;
     *   problem, empty                   — слова вместо таблицы: период не понять / показывать нечего;
     *   form, detailsLink, diagramLink,
     *   keepDetails, keepTable           — форма выбора периода и ссылки на другие виды;
     *   rows, daysRows, footer, svg,
     *   diagramHtml                      — строки таблицы баллов, строки «дней и часов»,
     *                                      итог «Вся группа», картинка.
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param int    $precision  сколько знаков после запятой показывать у баллов: настройка
     *                           display.sum_precision, одна на таблицу и диаграмму (§16)
     * @param string $dateFormat запись даты в строке периода: слово из списка (§16)
     * @param list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}> $points
     * @param array{calendarDays: int, group: array{РабочихДат: int, НерабочихДат: int},
     *              musicians: list<array{Фамилия: string, Имя: string, Время: int, РабочиеДни: int,
     *                                    НерабочиеДни: int, БольничныеДни: int, ОтпускныеДни: int}>} $days
     *
     * @return array<string, mixed>
     */
    public static function screenData(
        array $group,
        PeriodRange $period,
        string $mode,
        array $points,
        array $days,
        string $address,
        ?string $from,
        ?string $to,
        int $precision,
        string $dateFormat
    ): array {
        $shownFrom = (string) $period->from;
        $shownTo = (string) $period->to;
        $periodText = $period->from === null || $period->to === null
            ? ''
            : 'с ' . CalendarNames::dateNumeric($period->from, $dateFormat)
                . ' по ' . CalendarNames::dateNumeric($period->to, $dateFormat);

        // Заголовок — слова v2 (show_sum.php) без принудительных переводов строки, которые там были:
        // «Баллы группы скрипок за период с 01.09.2026 по 30.09.2026» и, в режиме дней и часов,
        // «Статистика работы группы скрипок за период …».
        $title = ($mode === self::MODE_DETAILS ? 'Статистика работы' : 'Баллы')
            . ' группы ' . $group['Ирм']
            . ($periodText === '' ? '' : ' за период ' . $periodText);

        $query = 'from=' . $shownFrom . '&to=' . $shownTo;

        return [
            'group' => $group,
            'address' => $address,
            'mode' => $mode,
            'title' => $title,
            'problem' => self::problemWord($period, $from, $to),
            'empty' => self::empty($mode, $points),
            // В поле — то, что пришло из адреса, а если в адресе этого не было — показанный период:
            // так v2 заполняла форму после подстановки, и человек всегда видит, что именно показано.
            'form' => [
                'from' => $from !== null && $from !== '' ? $from : $shownFrom,
                'to' => $to !== null && $to !== '' ? $to : $shownTo,
            ],
            // Ссылки ведут на тот же период, который показан. На таблицу из них не ведёт ни одна:
            // её называют адресом (view=table), а «Показать баллы» ведёт на диаграмму — баллы
            // показывает она (решение 126).
            'detailsLink' => $address . '?' . $query . '&details',
            'diagramLink' => $address . '?' . $query . '&view=' . self::MODE_DIAGRAM,
            // Открытый вид переживает смену периода, если он не умолчание: в v2 форма передавала
            // «дни и часы работы» скрытым полем, и таблице поле нужно по той же причине — иначе
            // «изменить» уводило бы с неё на диаграмму. Умолчанию поле не нужно: оно и так оно.
            'keepDetails' => $mode === self::MODE_DETAILS,
            'keepTable' => $mode === self::MODE_TABLE,
            'rows' => self::pointsRows($mode, $points, $precision),
            'daysRows' => self::daysRows($mode, $days),
            'footer' => self::footer($mode, $days),
            'svg' => self::diagram($mode, $points, $precision),
        ];
    }

    /**
     * Слова о непонятом периоде — вместо таблицы, как экран дня вместо таблицы печатает слово
     * о состоянии дня. Значение из адреса называется целиком: человек должен видеть, что именно
     * не понято, иначе он будет править не то поле.
     */
    private static function problemWord(PeriodRange $period, ?string $from, ?string $to): ?string
    {
        return match ($period->problem) {
            null => null,
            PeriodRange::PROBLEM_FROM => 'Начало периода — не дата: «' . (string) $from
                . '». Дату нужно указывать в виде ГГГГ-ММ-ДД, например 2026-09-01.',
            PeriodRange::PROBLEM_TO => 'Конец периода — не дата: «' . (string) $to
                . '». Дату нужно указывать в виде ГГГГ-ММ-ДД, например 2026-09-30.',
            PeriodRange::PROBLEM_ORDER => 'Конец периода раньше начала: такой период показать нельзя.',
            default => throw new InvalidArgumentException(
                'Неизвестная причина непонятого периода: «' . (string) $period->problem . '»'
            ),
        };
    }

    /**
     * Показывать нечего — слово «Нет данных» вместо таблицы.
     *
     * Так же называлось это место в v2 (show_sum.php), и стоит оно там же: в баллах и на диаграмме
     * это значит, что в группе нет ни одного музыканта с учётом, — тогда таблица была бы из одних
     * заголовков, а диаграмма из ничего. Режим «дни и часы работы» таблицу печатает всегда: даже
     * в пустом периоде в ней виден итог «Вся группа», а это и есть длина периода с числом рабочих
     * дней (в v2 эта строка тоже печаталась всегда).
     *
     * @param list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}> $points
     */
    private static function empty(string $mode, array $points): bool
    {
        if ($mode === self::MODE_TABLE || $mode === self::MODE_DIAGRAM) {
            return $points === [];
        }

        return false;
    }

    /**
     * Строки таблицы баллов: три колонки v2 — фамилия, имя и баллы — и фон всей строки по числу
     * баллов. Порядок строк — из запроса (по убыванию баллов), здесь он не пересортировывается.
     *
     * Фиолетовая клетка у человека, который за период не работал (ноль строк со статусом «ОК»).
     * В v2 такой пометки на этой странице не было вовсе, и человек без строк выглядел как честный
     * ноль: «0,000» без объяснения. Цвет взят тот же, что у «данных нет» на экране дня.
     *
     * @param list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}> $points
     *
     * @return list<array{Фамилия: string, Имя: string, Баллы: string, Цвет: string, Нерабочий: bool}>
     */
    private static function pointsRows(string $mode, array $points, int $precision): array
    {
        if ($mode !== self::MODE_TABLE) {
            return [];
        }

        $rows = [];

        foreach ($points as $row) {
            $rows[] = [
                'Фамилия' => $row['Фамилия'],
                'Имя' => $row['Имя'],
                'Баллы' => Format::points($row['Баллы'], $precision),
                'Цвет' => PointsColor::of($row['Баллы']),
                'Нерабочий' => $row['РабочихСтрок'] === 0,
            ];
        }

        return $rows;
    }

    /**
     * Строки режима «дни и часы работы»: семь колонок v2 (classSummaryTable2.php) — фамилия, имя,
     * рабочие часы, рабочие дни, нерабочие дни, дни на больничном, дни в отпуске.
     *
     * Ноль в счётчике не печатается. В v2 это получалось само: счётчики приходили из LEFT JOIN,
     * и NULL печатался пустой клеткой. «Дней на больничном нет» читается лучше, чем «0 дней»,
     * а пустая клетка говорит то же самое без числа. Нерабочие дни — исключение: они не NULL
     * в v2, а посчитанное число (длина периода минус рабочие дни), и ноль там печатался.
     *
     * @param array{calendarDays: int, group: array{РабочихДат: int, НерабочихДат: int},
     *              musicians: list<array{Фамилия: string, Имя: string, Время: int, РабочиеДни: int,
     *                                    НерабочиеДни: int, БольничныеДни: int, ОтпускныеДни: int}>} $days
     *
     * @return list<array{Фамилия: string, Имя: string, Время: string, РабочиеДни: string,
     *                    НерабочиеДни: string, БольничныеДни: string, ОтпускныеДни: string}>
     */
    private static function daysRows(string $mode, array $days): array
    {
        if ($mode !== self::MODE_DETAILS) {
            return [];
        }

        $rows = [];

        foreach ($days['musicians'] as $row) {
            $rows[] = [
                'Фамилия' => $row['Фамилия'],
                'Имя' => $row['Имя'],
                'Время' => Format::hours($row['Время']),
                'РабочиеДни' => self::count($row['РабочиеДни']),
                'НерабочиеДни' => (string) $row['НерабочиеДни'],
                'БольничныеДни' => self::count($row['БольничныеДни']),
                'ОтпускныеДни' => self::count($row['ОтпускныеДни']),
            ];
        }

        return $rows;
    }

    /** Счётчик дней: ноль не печатается — пустая клетка, как в v2 (NULL из LEFT JOIN). */
    private static function count(int $days): string
    {
        return $days === 0 ? '' : (string) $days;
    }

    /**
     * Итоговая строка «Вся группа» — слова v2 буквально (classSummaryTable2.php): часы, больничные
     * и отпускные в ней не печатаются, потому что по группе их не считают, а на их месте стоит
     * длинное тире; рабочие и нерабочие дни — числа разных дат, в которые группа работала и нет.
     *
     * @param array{calendarDays: int, group: array{РабочихДат: int, НерабочихДат: int},
     *              musicians: list<array{Фамилия: string, Имя: string, Время: int, РабочиеДни: int,
     *                                    НерабочиеДни: int, БольничныеДни: int, ОтпускныеДни: int}>} $days
     *
     * @return array{Фамилия: string, Имя: string, Время: string, РабочиеДни: string,
     *               НерабочиеДни: string, БольничныеДни: string, ОтпускныеДни: string}|null
     */
    private static function footer(string $mode, array $days): ?array
    {
        if ($mode !== self::MODE_DETAILS) {
            return null;
        }

        return [
            'Фамилия' => 'Вся группа',
            'Имя' => '',
            'Время' => '—',
            'РабочиеДни' => (string) $days['group']['РабочихДат'],
            'НерабочиеДни' => (string) $days['group']['НерабочихДат'],
            'БольничныеДни' => '—',
            'ОтпускныеДни' => '—',
        ];
    }

    /**
     * Геометрия диаграммы: числа, которые считает PointsDiagram, записанные так, как их читает
     * разметка. Шаблон не считает ничего сам — иначе половина формулы v2 оказалась бы в шаблоне.
     *
     * @param list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}> $points
     *
     * @return array{width: string, height: string, stripHeight: string, font: string,
     *               opacity: string, radiusX: string, radiusY: string, pointerWidth: string,
     *               pointerStroke: string,
     *               rows: list<array{Название: string, Баллы: string, Цвет: string, Верх: string,
     *                                Середина: string, Точка: string, Подпись: string, X: string}>}
     */
    private static function diagram(string $mode, array $points, int $precision): array
    {
        $count = count($points);
        $values = array_map(static fn (array $row): float => $row['Баллы'], $points);
        $bounds = PointsDiagram::bounds($values);
        $rows = [];

        if ($mode === self::MODE_DIAGRAM) {
            foreach ($points as $index => $row) {
                $rows[] = [
                    'Название' => $row['Фамилия'] . ' ' . $row['Имя'],
                    'Баллы' => Format::points($row['Баллы'], $precision),
                    'Цвет' => PointsColor::of($row['Баллы']),
                    'Верх' => PointsDiagram::num(PointsDiagram::rowTop($index)),
                    'Середина' => PointsDiagram::num(PointsDiagram::centreY($index)),
                    'Точка' => PointsDiagram::num(PointsDiagram::pointsY($index)),
                    'Подпись' => PointsDiagram::num(PointsDiagram::nameY($index)),
                    'X' => PointsDiagram::num(PointsDiagram::pointerX($count, $row['Баллы'], $bounds)),
                ];
            }
        }

        return [
            'width' => PointsDiagram::num(PointsDiagram::width($count)),
            'height' => PointsDiagram::num(PointsDiagram::height($count)),
            'stripHeight' => PointsDiagram::num(PointsDiagram::stripHeight()),
            'font' => PointsDiagram::FONT_SIZE,
            'opacity' => (string) PointsDiagram::NAME_OPACITY,
            'radiusX' => PointsDiagram::num(PointsDiagram::pointerRadiusX()),
            'radiusY' => PointsDiagram::num(PointsDiagram::pointerRadiusY()),
            'pointerWidth' => PointsDiagram::num(PointsDiagram::pointerWidth()),
            'pointerStroke' => PointsDiagram::num(PointsDiagram::pointerStroke()),
            'rows' => $rows,
        ];
    }

    /** Адрес экрана: он же действие формы выбора периода. */
    private static function address(string $latin): string
    {
        return url('/sum/' . rawurlencode($latin));
    }

    /**
     * Несуществующий адрес: 404 и список групп со ссылкой на сумму каждой.
     *
     * Список тот же, что у экрана дня, но ссылки ведут на сумму: человек шёл на сумму и ошибся
     * адресом. Период подставляется сам (границы учёта группы), поэтому ссылка есть у каждой
     * группы — в том числе у пустой: пустой группе экран суммы отвечает «Нет данных», а не отказом.
     */
    private function notFound(GroupRepository $groups): void
    {
        $list = [];

        foreach ($groups->all() as $group) {
            $list[] = [
                'Название' => $group['Ирм'],
                'Ссылка' => self::address((string) $group['Instrument']),
            ];
        }

        $this->view->render('errors/404.php', [
            'title' => 'Страница не найдена',
            'path' => (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'),
            'groups' => $list,
        ], 404);
    }
}
