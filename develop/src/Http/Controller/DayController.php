<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Day\CalendarNames;
use App\Domain\Day\DayState;
use App\Domain\Day\MonthGrid;
use App\Domain\Points\PointsFormula;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\DayRepository;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MetaRepository;
use App\Infrastructure\Database\SettingsRepository;
use App\Infrastructure\Database\SqlLog;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\View\Format;
use App\Support\View\View;
use DateTimeImmutable;

/**
 * Экран дня: /day/{группа}/{дата}?month=ГГГГ-ММ (architecture.md §5 и §7).
 *
 * Что здесь и чего здесь нет:
 *
 *   - группа и дата берутся из адреса, состояние дня — из DayState, сетка месяца — из MonthGrid,
 *     числа — из Format. Ни одного правила в этом файле нет: контроллер только собирает ответ;
 *   - разметки здесь тоже нет. Данные для шаблонов собирает screenData, и она же — точка, которой
 *     разметка проверяется без базы (tests/Checks/DayScreenChecks). Поэтому screenData чистая:
 *     ни соединения, ни настроек внутри, всё приходит аргументами;
 *   - запись дня здесь не живёт: страница правки — шаг 6 плана, и ссылки на неё пока нет
 *     (sql-layer/12, вопрос 6).
 *
 * Адрес разбирается по правилам самого приложения, а не «как получится»: несуществующая группа,
 * несуществующая дата (в том числе 30 февраля) и месяц не в формате ГГГГ-ММ — это 404 со списком
 * групп, а не пустая страница и не подставленный молча день. Группа ищется сначала по латинице
 * (она в адресах v3), затем по русскому имени: прежние адреса с русским именем тоже работают,
 * как работали в v2.
 *
 * «Сегодня» берётся как есть — часовым поясом из настроек (п. 19 расхождений): костыль v2
 * «сегодня минус 12 часов» не переносится.
 */
final class DayController
{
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
        $date = rawurldecode((string) ($params['date'] ?? ''));
        // Показанный месяц — подсказка в адресе, а не состояние: без неё показывается месяц дня.
        // Массив вместо строки (?month[]=1) — не «месяц», так что подсказка просто не применяется.
        $month = is_string($_GET['month'] ?? null) ? (string) $_GET['month'] : null;

        // Соединение со счётчиком запросов (§16): время каждого запроса уходит в подвал
        // страницы. Счётчик выключен по умолчанию, и тогда это обычное соединение.
        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $groups = new GroupRepository($pdo);
        $group = $groups->byLatin($latin) ?? $groups->byRussian($latin);

        if ($group === null || !DayState::isDate($date) || ($month !== null && !MonthGrid::isMonth($month))) {
            $this->notFound($groups, new MetaRepository($pdo));

            return;
        }

        $days = new DayRepository($pdo);
        $settings = new Settings($this->config, new SettingsRepository($pdo));
        $instrument = $group['Инструмент'];

        $data = self::screenData(
            $group,
            $date,
            date('Y-m-d'),
            $month,
            $days->dayRow($instrument, $date),
            $days->dayForView($instrument, $date),
            (new MetaRepository($pdo))->dates($instrument),
            self::monthFacts($days, $instrument),
            $settings->int('calendar.no_data_days'),
            $settings->int('calendar.week_first_day')
        );

        // Календарь собирается отдельным шаблоном: он целиком помещается в строку и потому
        // проверяется отдельно от таблицы дня.
        $data['calendarHtml'] = $this->view->renderPartial('day/calendar.php', $data);

        $this->view->render('day/show.php', $data);
    }

    /**
     * Занятость месяца экран запрашивает у репозитория, а получает функцией: так screenData
     * остаётся чистой и её можно проверить без базы. Тип возврата объявлен словами — иначе
     * PHPStan видит у замыкания безымянный array.
     *
     * @return callable(string, string): array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}>
     */
    private static function monthFacts(DayRepository $days, string $instrument): callable
    {
        return static fn (string $from, string $to) => $days->calendar($instrument, $from, $to);
    }

    /**
     * Данные экрана дня — то, что получают шаблоны, и то, чем проверяется разметка.
     *
     * Функция нарочно чистая: ни соединения, ни настроек внутри, всё приходит аргументами. Иначе
     * разметку нельзя было бы проверить ни на выдуманных строках, ни без базы, а разметка здесь
     * не менее важна, чем запросы: именно она решает, что заказчик увидит за неплательщика,
     * за человека с нулевым учётом и за пустой день.
     *
     * Ключи ответа — то, что читают шаблоны:
     *
     *   group, date, month, title     — шапка и адреса;
     *   state, stateWord              — состояние дня (DayState), слово — только у пустого дня;
     *   norm, paid                    — норма оплаты и признак «день оплачен»;
     *   comment, editor               — комментарий дня и строка о том, кто вносил данные;
     *   rows                          — строки таблицы, уже готовые к печати;
     *   calendar                      — клетки месяца, nav — навигация календаря.
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param array<string, mixed>|null                                                      $dayRow   строка таблицы «Дни», NULL — строки нет
     * @param list<array<string, mixed>>                                                     $rows     строки дня на просмотр (DayRepository::dayForView)
     * @param array{ПерваяДата: string|null, ПоследняяДата: string|null}                      $bounds   границы учёта группы
     * @param callable(string, string): array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}> $facts занятость месяца по диапазону
     *
     * @return array<string, mixed>
     */
    public static function screenData(
        array $group,
        string $date,
        string $today,
        ?string $month,
        ?array $dayRow,
        array $rows,
        array $bounds,
        callable $facts,
        int $noDataDays,
        int $weekFirstDay
    ): array {
        $latin = (string) $group['Instrument'];
        $shown = $month ?? substr($date, 0, 7);
        $norm = $dayRow === null ? null : self::norm($dayRow['НормаОплаты'] ?? null);
        $state = DayState::of($rows !== [], $norm, $date, $today, $noDataDays, $bounds['ПерваяДата']);

        // «День оплачен» — это норма больше нуля, одно правило на столбцы, строку о норме
        // и на фон клетки календаря (§4 и §5).
        $paid = $norm !== null && $norm > 0.0;

        $cells = MonthGrid::cells($shown, $weekFirstDay);
        $byDate = $facts($cells[0]['Дата'], $cells[count($cells) - 1]['Дата']);

        $calendar = [];
        foreach ($cells as $cell) {
            $fact = $byDate[$cell['Дата']] ?? null;
            $cellState = DayState::of(
                $fact !== null && $fact['Строк'] > 0,
                $fact === null ? null : $fact['НормаОплаты'],
                $cell['Дата'],
                $today,
                $noDataDays,
                $bounds['ПерваяДата']
            );

            $stateClass = DayState::cssClass($cellState);
            $selected = $cell['Дата'] === $date;

            $calendar[] = [
                'Дата' => $cell['Дата'],
                'Число' => substr($cell['Дата'], 8, 2),
                'ВМесяце' => $cell['ВМесяце'],
                'Класс' => $stateClass,
                // Выделение выбранного дня — на клетке, как в v2; у хвоста соседнего месяца
                // своё имя класса (в v2 — .selected_another_month).
                'КлассКлетки' => trim(
                    ($selected
                        ? ($cell['ВМесяце'] ? 'selected' : 'selected_another_month')
                        : ($cell['ВМесяце'] ? '' : 'another_month'))
                    // Фон оплаченного дня — тоже на клетке: в v2 это был inline-стиль. Правило
                    // в main.css объявлено после .selected, поэтому у выбранного оплаченного дня
                    // видна оплата, а не выделение (записка, §5).
                    . ($stateClass === 'day_paid' ? ' day_paid' : '')
                ),
                // Класс состояния — на ссылке: правила CSS v2 написаны под неё
                // (.day_off, .no_data, a.out_of_range_date, .another_month a.day_off).
                'КлассСсылки' => $stateClass === 'day_paid' ? '' : $stateClass,
                'Подпись' => DayState::label($cellState),
                'Выбран' => $selected,
                'Ссылка' => self::dayUrl($latin, $cell['Дата']),
            ];
        }

        $first = new DateTimeImmutable($shown . '-01');
        $monthUrl = static function (string $target) use ($latin, $date, $shown): string {
            // ?month= не пишется, когда месяц совпадает с месяцем дня: адрес короче, а смысл тот же.
            return self::dayUrl($latin, $date, $target === $shown ? null : $target);
        };

        $weekdays = [];
        for ($index = 0; $index < 7; $index++) {
            $weekdays[] = CalendarNames::weekdayShort((($weekFirstDay - 1 + $index) % 7) + 1);
        }

        return [
            'group' => $group,
            'date' => $date,
            'shownMonth' => $shown,
            'title' => 'Работа группы ' . $group['Ирм'] . ' '
                . CalendarNames::dateWeekdayPhrase($date) . ', ' . CalendarNames::dateText($date),
            'state' => $state,
            'stateWord' => DayState::screenLabel($state),
            'wordClass' => DayState::wordClass($state),
            'norm' => $norm,
            'paid' => $paid,
            'comment' => (string) ($dayRow['Комментарий'] ?? ''),
            'editor' => self::editorLine($dayRow),
            'rows' => self::tableRows($rows, $paid),
            'calendar' => $calendar,
            'nav' => [
                'Месяц' => CalendarNames::monthNominative((int) $first->format('n')),
                'Год' => $first->format('Y'),
                'ДниНедели' => $weekdays,
                'ПредМесяц' => $monthUrl($first->modify('-1 month')->format('Y-m')),
                'СледМесяц' => $monthUrl($first->modify('+1 month')->format('Y-m')),
                'ПредГод' => $monthUrl($first->modify('-1 year')->format('Y-m')),
                'СледГод' => $monthUrl($first->modify('+1 year')->format('Y-m')),
                // Строка «<< 07 >>» появляется только когда день попал в показанную сетку — как
                // в v2. При календаре, открытом на другом месяце, ходить по дням некуда.
                'День' => self::inGrid($cells, $date) ? [
                    'Число' => substr($date, 8, 2),
                    'Пред' => self::dayUrl(
                        $latin,
                        (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d')
                    ),
                    'След' => self::dayUrl(
                        $latin,
                        (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d')
                    ),
                ] : null,
            ],
        ];
    }

    /**
     * Строки таблицы дня, готовые к печати.
     *
     * Правила взяты из v2 буквально (lib/classShowDayTable.php), кроме одного: строка со статусом
     * не «ОК» не показывает ни времени, ни оплаты, ни баллов. В v2 такая строка печатала «0,000»
     * и «0₽», и это читалось как «человек отработал ноль», хотя он болел или был в отпуске
     * (записка, §4; п. 48 расхождений). Строка с нулевым учётом, наоборот, показывает время —
     * она про «не учитывается в среднем», а не про «не работал».
     *
     * Номер строки — счётчик только по участвующим в среднем строкам, как в v2: у остальных
     * в колонке номера пусто.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, string>>
     */
    private static function tableRows(array $rows, bool $paid): array
    {
        $table = [];
        $number = 0;

        foreach ($rows as $row) {
            $accounting = (int) ($row['Учёт'] ?? 0);
            $status = (string) ($row['Статус'] ?? '');
            $worked = $status === PointsFormula::WORKING_STATUS;
            $counted = PointsFormula::counted($accounting, $status);

            if ($counted) {
                $number++;
            }

            // Класс строки собран из двух признаков, как в v2: «не учитывается» — приглушённый фон
            // и курсив, «статус не ОК» — фон состояния (main.css, правила перенесены из v2).
            $class = trim(($accounting === 0 ? 'ignore' : '') . ' ' . ($worked ? '' : 'ill'));

            $table[] = [
                'Номер' => $counted ? (string) $number : '',
                'Фамилия' => (string) ($row['Фамилия'] ?? ''),
                'Имя' => (string) ($row['Имя'] ?? ''),
                'Статус' => $status,
                'Время' => $worked ? Format::minutes((int) ($row['Время'] ?? 0)) : '',
                'Оплата' => $paid && $worked ? Format::payment($row['Оплата'] ?? null) : '',
                'Неоплаченное' => $paid && $worked
                    ? Format::minutes((int) ($row['НеоплаченноеВремя'] ?? 0))
                    : '',
                'Баллы' => self::points($row, $accounting, $worked),
                'Класс' => $class,
            ];
        }

        return $table;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function points(array $row, int $accounting, bool $worked): string
    {
        if ($accounting === 0) {
            return 'НЕ УЧИТЫВАЕТСЯ';
        }

        return $worked ? Format::points((float) ($row['Баллы'] ?? 0.0)) : '';
    }

    /**
     * Строка о том, кто и когда вносил данные, — словами v2 буквально (show_day.php).
     * Пустая строка значит «строку не показывать»: решает это здесь, а не шаблон.
     *
     * @param array<string, mixed>|null $dayRow
     */
    private static function editorLine(?array $dayRow): string
    {
        $surname = trim((string) ($dayRow['ФамилияРедактора'] ?? ''));

        if ($surname === '') {
            return '';
        }

        return 'Данные о количестве работы в этот день в базу данных внёс пользователь '
            . trim((string) ($dayRow['ИмяРедактора'] ?? '')) . ' ' . $surname . ' '
            . trim((string) ($dayRow['МоментИзменения'] ?? ''));
    }

    /**
     * @param list<array{Дата: string, ВМесяце: bool}> $cells
     */
    private static function inGrid(array $cells, string $date): bool
    {
        foreach ($cells as $cell) {
            if ($cell['Дата'] === $date) {
                return true;
            }
        }

        return false;
    }

    private static function dayUrl(string $latin, string $date, ?string $month = null): string
    {
        $address = url('/day/' . rawurlencode($latin) . '/' . $date);

        return $month === null ? $address : $address . '?month=' . $month;
    }

    /**
     * Несуществующий адрес: 404 и список групп со ссылкой на последний день каждой.
     *
     * Список нужен не для красоты: без него человек, ошибшийся в дате или в имени группы, не имеет
     * никакого способа попасть на экран дня — адреса групп нигде больше не напечатаны. У группы без
     * дней ссылки нет: подставлять в неё нечего, и делать вид, что день существует, нечестно.
     */
    private function notFound(GroupRepository $groups, MetaRepository $meta): void
    {
        $list = [];

        foreach ($groups->all() as $group) {
            $last = $meta->dates($group['Инструмент'])['ПоследняяДата'];

            $list[] = [
                'Название' => $group['Ирм'],
                'Ссылка' => $last === null
                    ? null
                    : self::dayUrl((string) $group['Instrument'], $last),
            ];
        }

        $this->view->render('errors/404.php', [
            'title' => 'Страница не найдена',
            'path' => (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'),
            'groups' => $list,
        ], 404);
    }

    private static function norm(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : (float) $value;
    }
}
