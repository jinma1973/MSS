<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\Rights;
use App\Domain\Auth\User;
use App\Domain\Day\CalendarNames;
use App\Domain\Day\DayDraft;
use App\Domain\Day\DayInput;
use App\Domain\Day\DaySave;
use App\Domain\Day\DayState;
use App\Domain\Day\EditWindow;
use App\Domain\Day\MonthGrid;
use App\Domain\Points\PointsFormula;
use App\Domain\Sum\PointsColor;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\DayRepository;
use App\Infrastructure\Database\DayWriter;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MetaRepository;
use App\Infrastructure\Database\MusicianRepository;
use App\Infrastructure\Database\SettingsRepository;
use App\Infrastructure\Database\SqlLog;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\Date\DateText;
use App\Support\Security\Csrf;
use App\Support\Session\Flash;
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
 *   - страница правки и запись дня живут здесь же: адрес тот же, разбор адреса и 404 — те же, что
 *     у просмотра (edit, editData), а запись — save. Правил в записи столько же, сколько в чтении:
 *     «что считается верным вводом» решает DaySave, «как это ложится в базу» — DayWriter,
 *     а контроллер ведёт только разговор с человеком — форма, слово, перенаправление.
 *
 * Адрес разбирается по правилам самого приложения, а не «как получится»: несуществующая группа,
 * несуществующая дата (в том числе 30 февраля) и месяц не в формате ГГГГ-ММ — это 404 со списком
 * групп, а не пустая страница и не подставленный молча день. Группа ищется сначала по латинице
 * (она в адресах v3), затем по русскому имени: прежние адреса с русским именем тоже работают,
 * как работали в v2.
 *
 * «Сегодня» здесь — часы сервера: день экрана приходит из адреса и пересчёта не знает. Сдвиг
 * дня (настройка calendar.day_offset, §16) читает точка входа — это переехавшее в настройку
 * правило v2 «сегодня минус 12 часов» (п. 19 расхождений), и им открывается пункт меню
 * «Календарь работы» (решение 97). Часовой пояс при этом берётся из config.php, а не из базы.
 */
final class DayController
{
    /**
     * Ответ на запрос с непонятой защитной отметкой: форма показывается заново, а набранное
     * в ней не остаётся. Так честнее, чем подставлять в поля то, что пришло из запроса, который
     * не признан своим: разбирать его нельзя, а сказать человеку, что именно не так, — нужно.
     *
     * Слово живёт здесь, а не в DaySave: сборка формы о защитной отметке ничего не знает — она
     * про день, а не про запрос.
     */
    // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
    private const STALE_FORM = 'Форма устарела: страница была открыта слишком долго, поэтому'
        . ' защитная отметка в ней не совпала. Данные из формы не сохранены: обновите страницу'
        . ' и заполните её заново.';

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
            DateText::today(),
            $month,
            $days->dayRow($instrument, $date),
            $days->dayForView($instrument, $date),
            (new MetaRepository($pdo))->dates($instrument),
            self::monthFacts($days, $instrument),
            $settings->int('calendar.no_data_days'),
            $settings->int('calendar.week_first_day'),
            $settings->int('display.precision'),
            // Предел цветовой шкалы таблицы дня — та же настройка, что у месяцев и лет, но со своим
            // значением (6 баллов, §16): в v2 таблица дня красилась шкалой 6, и цвета в парах сверки
            // (show_day_1, show_day_3) сходятся с ней знак в знак.
            (float) $settings->int('statistics.color_limit_days'),
            // Ссылка на правку — дело права, а не показа: права спрашивает шлюз (AuthGate), и ответ
            // на вопрос «этому можно?» берётся у него же, а не у базы второй раз.
            $this->mayEdit()
        );

        // Календарь собирается отдельным шаблоном: он целиком помещается в строку и потому
        // проверяется отдельно от таблицы дня.
        $data['calendarHtml'] = $this->view->renderPartial('day/calendar.php', $data);

        // Слово о записи дня (Flash::put в save). Сборка данных чистая и о сессии не знает,
        // поэтому слово добавляется здесь, где страница и отдаётся.
        $data['flash'] = Flash::take();

        $this->view->render('day/show.php', $data);
    }

    /**
     * Форма правки дня: /day/{группа}/{дата}/edit (architecture.md §5 и §7).
     *
     * То же чтение, что и экран дня, но с сырой оплатой: просмотр показывает норму, правка — то,
     * что человек ввёл. Адрес разбирается теми же правилами и теми же классами, что и у просмотра,
     * поэтому 404 со списком групп — здесь же, а не в шаблоне и не во втором контроллере.
     *
     * @param array<string, string> $params
     */
    public function edit(array $params): void
    {
        // Адрес приходит закодированным: имя группы может быть кириллицей или с пробелом.
        $latin = rawurldecode((string) ($params['group'] ?? ''));
        $date = rawurldecode((string) ($params['date'] ?? ''));

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $groups = new GroupRepository($pdo);
        $group = $groups->byLatin($latin) ?? $groups->byRussian($latin);

        if ($group === null || !DayState::isDate($date)) {
            $this->notFound($groups, new MetaRepository($pdo));

            return;
        }

        $days = new DayRepository($pdo);
        $musicians = new MusicianRepository($pdo);
        $settings = new Settings($this->config, new SettingsRepository($pdo));
        $instrument = $group['Инструмент'];

        // Несколько чтений, а не одно: форма правки и список статусов — разные вещи, и список
        // статусов не зависит от дня вовсе. Три запроса на страницу — столько же, сколько в v2.
        $this->form(self::editData(
            $group,
            $date,
            DateText::today(),
            $days->dayRow($instrument, $date),
            $days->dayForEdit($instrument, $date),
            $musicians->all($instrument),
            $musicians->statuses(),
            // Шаг минут, длина окна правки и предел денег — из настроек (§16): правило одно
            // на форму, запись и проверки, и в тексте программы шага, окна и предела больше нет.
            $settings->int('input.minute_step'),
            $settings->int('input.edit_window_days'),
            $settings->int('input.money_limit')
        ));
    }

    /**
     * Запись дня: POST /day/{группа}/{дата} (architecture.md §5 и §7, sql-layer/10 и 12).
     *
     * Адрес записи — адрес дня, а не страницы правки: правка — это чтение, а запись дня —
     * отдельное действие над днём (§5). Разбор адреса и 404 здесь те же, что у просмотра
     * и правки: адрес разбирает один контроллер, и служебная проверка вида «{date}» в маршруте
     * нарочно не стоит.
     *
     * Порядок шагов не случаен, и каждый отвечает за своё:
     *
     *   1. группа и дата — из адреса: чужой группы и тридцатого февраля здесь нет, как и у чтения;
     *   2. подделанный запрос отклоняется до всякой работы с базой (`Csrf`), и человек узнаёт
     *      об этом словами: форма могла пролежать открытой дольше, чем живёт сессия. Показывается
     *      та же форма, но собранная заново из базы: набранное не сохранено и об этом сказано прямо —
     *      запрос, который не признан своим, разбирать нельзя;
     *   3. разбор формы и все проверки — в `DaySave`: в контроллере правил нет, чтобы они
     *      не разъехались с тем, что проверяют случаи в прогоне. Чего разбор потребует от формы,
     *      решается по самой форме: у дня без денег колонки оплаты не печатается, и тогда
     *      разбор полей оплаты не требует вовсе (`moneyShown` → `DaySave::read`);
     *   4. находки есть — та же форма с набранным и со словами, и ни одной записи в базе. Ответ
     *      на такой запрос — 400, а не 200: запрос не принят, и это видно и человеку, и проверке;
     *   5. находок нет — одна транзакция в `DayWriter`. Беда из неё летит наверх: откат сделан
     *      внутри, а ответит точка входа страницей ошибки и строкой в журнале сервера
     *      (architecture/13). «Половины дня» не бывает ни в одном случае;
     *   6. запись сделана — перенаправление 303 на экран дня, а слово о ней — в сессию (`Flash`):
     *      без перенаправления обновление страницы сохраняло бы день второй раз.
     *
     * Предел длины комментария спрашивается у базы (`DayRepository::commentLimit`): длину колонки
     * знает только она, и её место — в проверках, а не в отказе вставки.
     *
     * @param array<string, string> $params
     */
    public function save(array $params): void
    {
        // Адрес приходит закодированным: имя группы может быть кириллицей или с пробелом.
        $latin = rawurldecode((string) ($params['group'] ?? ''));
        $date = rawurldecode((string) ($params['date'] ?? ''));

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $groups = new GroupRepository($pdo);
        $group = $groups->byLatin($latin) ?? $groups->byRussian($latin);

        if ($group === null || !DayState::isDate($date)) {
            $this->notFound($groups, new MetaRepository($pdo));

            return;
        }

        $instrument = $group['Инструмент'];
        $dayUrl = self::dayUrl($latin, $date);
        $days = new DayRepository($pdo);
        $musicians = new MusicianRepository($pdo);
        $settings = new Settings($this->config, new SettingsRepository($pdo));
        $minutesStep = $settings->int('input.minute_step');
        $editWindowDays = $settings->int('input.edit_window_days');
        // Предел денег — из той же настройки, что у формы правки и у экрана пользователей
        // (решение 122): оплата строки, норма дня и норма группы проверяются одним числом.
        $moneyLimit = $settings->int('input.money_limit');

        // Строка дня и строки дня читаются один раз и до всякого разбора: по ним считается,
        // печатает ли форма деньги, а по этому признаку — спрашивать ли у запроса поля оплаты
        // (решение 123). Тем же числом дня потом отвечает и страница правки.
        $dayRow = $days->dayRow($instrument, $date);
        $dayRows = $days->dayForEdit($instrument, $date);
        $showMoney = self::moneyShown($group, $dayRow, $dayRows);

        if (!Csrf::check($_POST['_csrf'] ?? null)) {
            // День берётся прочитанным выше, а не из запроса: запрос, который не признан своим,
            // разбирать нельзя — ни одной строки из него в форме не остаётся, и отметить день
            // в базе он тоже ничего не может. Чтение дня до проверки отметки ничего не решает
            // и ничего не меняет: строка и строки дня нужны уже затем, чтобы понять, спрашивать
            // ли у запроса поля оплаты.
            $again = self::editData(
                $group,
                $date,
                DateText::today(),
                $dayRow,
                $dayRows,
                $musicians->all($instrument),
                $musicians->statuses(),
                $minutesStep,
                $editWindowDays,
                $moneyLimit
            );
            $this->form($again + ['errors' => [self::STALE_FORM]], 400);

            return;
        }

        $statuses = $musicians->statuses();
        $draft = DaySave::read(
            $_POST,
            $statuses,
            $musicians->all($instrument),
            $days->commentLimit(),
            $minutesStep,
            $moneyLimit,
            $showMoney
        );

        if ($draft->hasErrors()) {
            $this->form(
                self::saveData(
                    $group,
                    $date,
                    DateText::today(),
                    $draft,
                    $statuses,
                    $minutesStep,
                    $editWindowDays,
                    $moneyLimit
                ),
                400
            );

            return;
        }

        // Отметка о редакторе — вошедший: кто правит день, знает только вход (п. 19). Пусто бывает
        // там, где контроллер звали без шлюза (прогон, выдуманные случаи), — тогда отметка пуста,
        // и это значит «редактор неизвестен», а не «правки не было».
        (new DayWriter($pdo))->write($instrument, $date, $draft, self::editor($this->viewer()));

        // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
        Flash::put('Информация сохранена в базе данных');
        self::redirect($dayUrl);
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
     *   editUrl                       — ссылка на форму правки дня; пусто, если права «Изменение» нет — тогда ссылки на экране нет вовсе
     *   statsLink                     — ссылка на статистику месяца этого дня, для низа экрана; собирает её StatsController::monthLink
     *   rows                          — строки таблицы, уже готовые к печати;
     *   calendar                      — клетки месяца, nav — навигация календаря.
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param array<string, mixed>|null                                                      $dayRow   строка таблицы «Дни», NULL — строки нет
     * @param list<array<string, mixed>>                                                     $rows     строки дня на просмотр (DayRepository::dayForView)
     * @param array{ПерваяДата: string|null, ПоследняяДата: string|null}                      $bounds   границы учёта группы
     * @param callable(string, string): array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}> $facts занятость месяца по диапазону
     *
     * Последний довод — можно ли этому человеку править день (право «Изменение»): от него зависит,
     * есть ли на экране ссылка на правку. По умолчанию «нельзя»: так экран отвечает и там, где права
     * не спрашивали вовсе (прогон, выдуманные случаи), — и тогда он тот же, каким был до входа
     * в систему, так что проверки, которые звали его раньше, остаются верными.
     *
     * Показ баллов тоже настройка: сколько знаков после запятой у них печатать, решает
     * display.precision (§16), и приходит она сюда числом — считать её здесь нечем.
     *
     * @param int   $precision сколько знаков после запятой показывать у баллов
     * @param bool  $canEdit   можно ли править день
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
        int $weekFirstDay,
        int $precision,
        float $colorLimit,
        bool $canEdit = false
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
                // У выбранного дня ссылки нет (решение 102: ссылка не ведёт на свою же страницу):
                // пустой адрес шаблон печатает словами, без <a>.
                'Ссылка' => $selected ? '' : self::dayUrl($latin, $cell['Дата']),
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
            // Заголовок окна — без дня недели (решение 101, ответ 9): у v2 в <title> стояло «Работа
            // группы альтов 20 ноября 2025 г.», а день недели называла только шапка страницы.
            // Имя системы приставит каркас: экран называет себя, а не всю систему.
            'docTitle' => 'Работа группы ' . $group['Ирм'] . ' ' . CalendarNames::dateText($date),
            'state' => $state,
            'stateWord' => DayState::screenLabel($state),
            'wordClass' => DayState::wordClass($state),
            // Ссылка на правку — по праву «Изменение», как в v2 (§7; sql-layer/12, вопрос 6). Право
            // спрашивает база на каждый запрос (решение 67), и шлюз уже спросил; здесь решается
            // только показ. Пустая строка значит «нельзя»: без адреса ссылка не печатается вовсе,
            // потому что `href=""` — это ссылка на ту же страницу, то есть ссылка в никуда.
            'editUrl' => $canEdit ? self::dayUrl($latin, $date) . '/edit' : '',
            'norm' => $norm,
            'paid' => $paid,
            'comment' => (string) ($dayRow['Комментарий'] ?? ''),
            'editor' => self::editorLine($dayRow),
            // Ссылка на статистику месяца — в самом низу экрана (решение 125), и она не про право:
            // право «Просмотр» на день и на статистику одно, и шлюз его уже спросил. Собирает ссылку
            // экран статистики: и адрес статистики, и название показанного периода — его слова,
            // и второго места, где они собираются, в системе нет.
            'statsLink' => StatsController::monthLink($latin, $date),
            'rows' => self::tableRows($rows, $paid, $precision, $colorLimit),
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
     * Данные формы правки — то, что получают шаблоны, и то, чем проверяется разметка.
     *
     * Функция нарочно чистая: ни соединения, ни настроек внутри, всё приходит аргументами.
     * Иначе форму нельзя было бы проверить ни на выдуманных строках, ни без базы.
     *
     * Состав строк — правило, а не случайность:
     *
     *   - в дне есть строки — форма показывает их, и только их: музыкант без строки в этот день
     *     не работал, и «дописывать» ему ноль незачем (в v2 было так же);
     *   - день пуст — форма показывает всех музыкантов группы, которые считаются в среднем
     *     (`Учёт = 1`), со статусом из карточки: иначе пустой день нельзя было бы записать.
     *     Отсев по `Учёт` — правило v2, и оно здесь одно на все случаи.
     *
     * Баллы в форме не показываются: правка показывает сырую оплату, и баллы, считанные от неё,
     * были бы третьим числом, которое не сходится ни с просмотром, ни с базой. В v2 они были
     * в форме, но брались из базы и потому отставали (записка, §7).
     *
     * Деньги — колонка оплаты и поле нормы — показываются не всегда (решение 123). У группы без
     * нормы (`NULL`) и у дня, который денег не носит, их нет вовсе: ни своей нормы в базе, ни
     * оплаты никому. День с оплатой или со своей нормой показывает деньги, что бы ни было
     * у группы: иначе уже оплаченный день нельзя было бы ни увидеть, ни поправить.
     *
     * Поле нормы открывается нормой дня, а если своей нормы у дня нет — нормой группы (решение
     * 123): человек видит, по чему день считается, и не набирает её заново. Норма группы `NULL` —
     * подставлять нечего, и поле открывается пустым. Ноль и там и здесь — не норма (решение 121).
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param array<string, mixed>|null                                                      $dayRow    строка таблицы «Дни», NULL — строки нет
     * @param list<array<string, mixed>>                                                     $rows      строки дня на правку (DayRepository::dayForEdit)
     * @param list<array{Фамилия: string, Имя: string, Статус: string, Учёт: int}>            $musicians музыканты группы
     * @param list<string>                                                                   $statuses  статусы из таблицы «Статусы»
     * @param int                                                                            $minutesStep      шаг минут из настроек (§16)
     * @param int                                                                            $editWindowDays   длина окна правки из настроек (§16)
     * @param int                                                                            $moneyLimit       предел денег из настроек (§16, решение 122)
     *
     * @return array<string, mixed>
     */
    public static function editData(
        array $group,
        string $date,
        string $today,
        ?array $dayRow,
        array $rows,
        array $musicians,
        array $statuses,
        int $minutesStep,
        int $editWindowDays,
        int $moneyLimit
    ): array {
        $groupNorm = self::norm($group['НормаОплаты'] ?? null);
        $ownNorm = $dayRow === null ? null : self::norm($dayRow['НормаОплаты'] ?? null);

        return self::formShell($group, $date, $today, $editWindowDays, $moneyLimit) + [
            // Строки дня берутся как есть: оплата в них сырая — пересчёта с нормы нет вовсе,
            // а ноль печатается пустым полем, как в v2 (editRows).
            'rows' => self::editRows(
                $rows === [] ? self::rowsFromMusicians($musicians) : $rows,
                $minutesStep
            ),
            'statuses' => $statuses,
            // Своя норма дня сильнее групповой, и подставляется она только тогда, когда своей
            // у дня нет. День без оплаты от этого оплаченным не становится: оплата берётся
            // из строк, а не из нормы.
            'norm' => self::machineNumber($ownNorm ?? $groupNorm),
            'comment' => $dayRow === null ? '' : (string) ($dayRow['Комментарий'] ?? ''),
            'showMoney' => self::moneyShown($group, $dayRow, $rows),
        ];
    }

    /**
     * Общая часть обеих сборок формы правки: шапка, адреса и предупреждение об окне правки.
     *
     * Отделена не ради краткости, а потому что здесь одно и то же правило: форма после чтения
     * из базы (editData) и она же после неудачного сохранения (saveData) — это одна форма,
     * и разойтись их шапки не должны.
     *
     * Предупреждение об окне правки считается по его длине из настроек: сколько дней назад день
     * ещё правится, решает заказчик (§16), а не текст программы.
     *
     * Предел денег тоже приходит значением и кладётся в данные формы: им ограничены поля оплаты
     * и нормы (`views/day/edit.php`) — так же, как правилами записи. Число в разметке не пишется:
     * иначе оно стояло бы в двух местах и разъехалось бы с настройкой на первой же правке (§16).
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param int $editWindowDays длина окна правки из настроек (§16)
     * @param int $moneyLimit предел денег из настроек (§16, решение 122)
     *
     * @return array<string, mixed>
     */
    private static function formShell(
        array $group,
        string $date,
        string $today,
        int $editWindowDays,
        int $moneyLimit
    ): array {
        $latin = (string) $group['Instrument'];

        return [
            'group' => $group,
            'date' => $date,
            // Заголовок — словами v2 (edit_day.php) буквально: он тот же, что на экране дня, и
            // отличается от него не словами, а ссылкой рядом — «отменить» вместо «редактировать».
            // Заказчик узнаёт день по заголовку, и на двух экранах одного дня он читается одинаково.
            'title' => 'Работа группы ' . $group['Ирм'] . ' '
                . CalendarNames::dateWeekdayPhrase($date) . ', ' . CalendarNames::dateText($date),
            // Имя окна — тоже v2: та же строка плюс приписка «(редактирование)» (edit_day.php).
            // Дня недели в нём нет: имя окна v2 держала коротким, и заголовок страницы собирается
            // из него одного (layout.php).
            'docTitle' => 'Работа группы ' . $group['Ирм'] . ' ' . CalendarNames::dateText($date)
                . ' (редактирование)',
            'dayUrl' => self::dayUrl($latin, $date),
            'warning' => EditWindow::warning($date, $today, $editWindowDays),
            'moneyLimit' => $moneyLimit,
        ];
    }

    /**
     * Данные формы правки после неудачного сохранения: набранное возвращается как есть.
     *
     * Та же форма, что и после чтения из базы, но значения берутся из запроса, а не из базы:
     * человек должен увидеть свои знаки, а не наши нули. Оплата возвращается буквально, даже
     * если это не число: показать «0» вместо «12 руб» — значит отнять у человека и то, что он
     * написал, и причину, по которой запись не прошла. Списки часов и минут тоже строятся
     * по правилу DayInput, а непонятное значение дописывается в список: молча подменить ввод
     * нельзя, иначе человек не поймёт, что именно не так.
     *
     * Слова о находках приходят из DayDraft одним списком, без разбора по строкам: человеку
     * нужен весь список сразу, а не по одной находке за нажатие.
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param list<string> $statuses
     * @param int          $minutesStep    шаг минут из настроек (§16)
     * @param int          $editWindowDays длина окна правки из настроек (§16)
     * @param int          $moneyLimit     предел денег из настроек (§16, решение 122)
     *
     * Показывать ли деньги — колонку оплаты и поле нормы — решается здесь по тому же правилу,
     * что и при чтении из базы (решение 123): у группы без нормы и у дня без своей нормы и без
     * оплаты их нет. Отличие одно: своей нормой дня считается набранная в поле, а не взятая
     * из базы, — форма показывает присланное, а не то, что осталось в базе.
     *
     * @return array<string, mixed>
     */
    public static function saveData(
        array $group,
        string $date,
        string $today,
        DayDraft $draft,
        array $statuses,
        int $minutesStep,
        int $editWindowDays,
        int $moneyLimit
    ): array {
        $rows = [];

        foreach ($draft->rows() as $row) {
            $hours = $row['Часы'];
            $minutes = $row['Минуты'];

            $rows[] = [
                'Фамилия' => $row['Фамилия'],
                'Имя' => $row['Имя'],
                'Статус' => $row['Статус'],
                'Часы' => $hours,
                'Минуты' => $minutes,
                'ЧасыВарианты' => self::options(DayInput::hours(), $hours),
                'МинутыВарианты' => self::options(DayInput::minutesFor($hours, $minutesStep), $minutes),
                'Оплата' => $row['Оплата'],
                // Класс строки — только «не считается в среднем»: он берётся из карточки
                // музыканта, а не из формы, и потому не зависит от того, что ввели.
                'Класс' => $row['Учёт'] === 0 ? 'ignore' : '',
            ];
        }

        return self::formShell($group, $date, $today, $editWindowDays, $moneyLimit) + [
            'rows' => $rows,
            'statuses' => $statuses,
            'norm' => $draft->normText(),
            'comment' => $draft->comment(),
            'errors' => $draft->errors(),
            // Деньги прячутся по тому же счёту, что и при чтении из базы, но своей нормой
            // считается набранная в поле: после неудачного сохранения форма показывает то, что
            // человек написал, а не то, что осталось в базе (решение 123). Ноль в поле нормой
            // не считается — иначе скрытая колонка вернулась бы от одного набранного нуля.
            'showMoney' => self::moneyColumn(
                self::norm($group['НормаОплаты'] ?? null),
                ($draft->normText() !== '' && (float) $draft->normText() > 0.0) || $draft->paid()
            ),
        ];
    }

    /**
     * Показывать ли деньги в форме этого дня — правило решения 123, одно на чтение и на запись.
     *
     * Считается по тому, что лежит в базе: норма группы, своя норма дня и оплата строк дня.
     * Тем же счётом решается и что форма напечатает (`editData`, `saveData`), и чего она потребует
     * при сохранении (`DaySave::read`): у дня без денег колонки оплаты нет, поля оплаты в запросе
     * тоже нет — и требовать его нельзя (что это так, стерегут `DaySaveChecks` и `DayEditChecks`).
     *
     * Своей нормой считается только та, что стоит в базе и больше нуля: после правки дня день без
     * денег снова становится днём без денег, и колонка прячется опять (решение 121).
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param array<string, mixed>|null $dayRow строка дня из базы, NULL — строки нет
     * @param list<array<string, mixed>> $rows строки дня (DayRepository::dayForEdit): оплата сырая
     */
    public static function moneyShown(array $group, ?array $dayRow, array $rows): bool
    {
        $ownNorm = $dayRow === null ? null : self::norm($dayRow['НормаОплаты'] ?? null);

        return self::moneyColumn(
            self::norm($group['НормаОплаты'] ?? null),
            $ownNorm !== null || self::anyPayment($rows)
        );
    }

    /**
     * Показывать ли в форме деньги — колонку оплаты и поле нормы (решение 123).
     *
     * Слово «деньги» здесь значит две вещи сразу: колонку «Оплата» в каждой строке и поле
     * «Норма оплаты» под таблицей. Прячутся они вместе и только у группы, у которой нормы нет
     * вовсе (`NULL`), и только у того дня, который денег не носит. Одно без другого не бывает:
     * поле нормы без оплаты нечего считать, а оплата без нормы не даёт ни одного числа,
     * которое видно человеку (баллы в форме не показываются вовсе).
     *
     * Норма группы `NULL` — это «нормы у группы нет» (§1, п. 5, решение 81), а не ноль:
     * ноль нормой не считается нигде (решения 121 и 122) и читается как `NULL` (norm).
     */
    private static function moneyColumn(?float $groupNorm, bool $dayMoney): bool
    {
        return $groupNorm !== null || $dayMoney;
    }

    /**
     * Кому-нибудь за этот день заплатили: хоть у одной строки дня оплата больше нуля.
     *
     * Строки берутся те же, что уходят в форму (DayRepository::dayForEdit), и оплата в них
     * сырая: пересчёт с нормы тут был бы ошибкой — день с одной нормой и без копейки оплаты
     * считался бы оплаченным. Ноль и пустое — не оплата (§13, п. 5): в базе ноль стоит у всякого,
     * кому не платили.
     *
     * @param list<array<string, mixed>> $rows строки дня на правку
     */
    private static function anyPayment(array $rows): bool
    {
        foreach ($rows as $row) {
            $payment = $row['Оплата'] ?? null;

            if (is_numeric($payment) && (float) $payment > 0.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Строки формы правки, готовые к печати: часы и минуты — двумя полями, оплата — сырая,
     * а ноль в ней — пустым полем.
     *
     * Минуты, которые не кратны шагу из настроек, в список всё равно добавляются: форма показывает
     * то, что в базе. Молча округлить — значит потерять данные при первом же сохранении; в v2 форма
     * делала ровно это (записка, §7, п. 57 расхождений).
     *
     * Ноль в оплате гасится при печати, а не при записи: на строке ноль и «оплаты нет» — одно
     * и то же (§13, п. 5), и v2 гасила ноль прямо перед печатью (`lib/classEditDayTable.php`:
     * `$payment = $tuple['Оплата'];` `if($payment == 0) $payment = "";`). Иначе открытый день
     * выглядел бы так, будто оплату проставили в каждой строке: в базе ноль стоит у всякого,
     * кому не платили (пустое поле пишется нулём, DayDraft::writeRows). Набранный ноль при этом
     * уцелеет: после неудачного сохранения форма печатает присланное, а не базу (saveData).
     *
     * @param list<array<string, mixed>> $rows
     * @param int                        $minutesStep шаг минут из настроек (§16)
     *
     * @return list<array<string, mixed>>
     */
    private static function editRows(array $rows, int $minutesStep): array
    {
        $table = [];

        foreach ($rows as $row) {
            $accounting = (int) ($row['Учёт'] ?? 0);
            $time = (int) ($row['Время'] ?? 0);
            $hours = DayInput::hoursOf($time);
            $minutes = DayInput::minutesOf($time);

            $table[] = [
                'Фамилия' => (string) ($row['Фамилия'] ?? ''),
                'Имя' => (string) ($row['Имя'] ?? ''),
                'Статус' => (string) ($row['Статус'] ?? ''),
                'Часы' => $hours,
                'Минуты' => $minutes,
                'ЧасыВарианты' => self::options(DayInput::hours(), $hours),
                'МинутыВарианты' => self::options(DayInput::minutesFor($hours, $minutesStep), $minutes),
                'Оплата' => self::paymentField($row['Оплата'] ?? null),
                // Класс строки — только «не считается в среднем»: статус меняется в форме,
                // и класс, собранный на сервере, сразу устарел бы.
                'Класс' => $accounting === 0 ? 'ignore' : '',
            ];
        }

        return $table;
    }

    /**
     * Строки пустого дня: все музыканты группы, которые считаются в среднем, со статусом карточки.
     *
     * @param list<array{Фамилия: string, Имя: string, Статус: string, Учёт: int}> $musicians
     *
     * @return list<array<string, mixed>>
     */
    private static function rowsFromMusicians(array $musicians): array
    {
        $rows = [];

        foreach ($musicians as $musician) {
            if ($musician['Учёт'] !== 1) {
                continue;
            }

            $rows[] = [
                'Фамилия' => $musician['Фамилия'],
                'Имя' => $musician['Имя'],
                'Статус' => $musician['Статус'],
                'Время' => 0,
                'Оплата' => null,
                'Учёт' => $musician['Учёт'],
            ];
        }

        return $rows;
    }

    /**
     * Список значений для поля, в котором стоит текущее: то, что разрешено правилом, плюс — когда
     * значение из базы не по правилу — само это значение.
     *
     * @param list<int> $allowed
     *
     * @return list<int>
     */
    private static function options(array $allowed, int $current): array
    {
        if (in_array($current, $allowed, true)) {
            return $allowed;
        }

        $options = $allowed;
        $options[] = $current;
        sort($options);

        return $options;
    }

    /**
     * Оплата из базы — в поле формы: ноль печатается пустым полем, как в v2.
     *
     * Пустое значение и ноль здесь — одно и то же: в базе ноль стоит у всякого, кому не платили
     * (`DayDraft::writeRows` кладёт в колонку ноль, когда поле формы пустое), а на форме «ноль
     * рублей» и «оплаты нет» неразличимы (§13, п. 5). v2 гасила ноль прямо перед печатью
     * (`lib/classEditDayTable.php`), и без этого правила открытый день выглядел бы так, будто
     * оплату проставили в каждой строке. Заказчик увидел это 21.12.2026 и просил вернуть
     * поведение v2 (решение 120).
     */
    private static function paymentField(mixed $value): string
    {
        if ($value === null || $value === '' || (float) $value === 0.0) {
            return '';
        }

        return self::machineNumber($value);
    }

    /**
     * Число из базы — в том виде, в каком его принимает поле ввода: точкой и без псевдонилей.
     */
    private static function machineNumber(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $number = (float) $value;

        return $number === floor($number)
            ? (string) (int) $number
            : rtrim(rtrim(sprintf('%.2F', $number), '0'), '.');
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
    private static function tableRows(
        array $rows,
        bool $paid,
        int $precision,
        float $colorLimit
    ): array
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

            // Класс строки — по двум признакам, ветвями в том же порядке, что в v2
            // (lib/classShowDayTable.php): «вне учёта» — приглушённый фон #E8E8D0 и курсив,
            // иначе «статус не ОК» — фон состояния #D8D8FF (правила взяты из main.css v2).
            // Строка с обоими признаками остаётся «вне учёта»: в v2 её забирала первая ветвь.
            $class = $accounting === 0 ? 'ignore' : ($worked ? '' : 'ill');

            // Фон строки — по баллам, шкалой дня (6 баллов, §16), и только у строки, участвующей
            // в среднем. Так красил строки v2: цвет стоял inline-стилем на <tr> в ветви «статус ОК»,
            // а у «вне учёта» и «статус не ОК» inline-стиля не было вовсе — фон им давал класс
            // из main.css. Пусто здесь не оплошность: inline-стиль сильнее класса, и серый #e0e0e0
            // перебил бы фон состояния (решение 106).
            $color = $counted ? PointsColor::of((float) ($row['Баллы'] ?? 0.0), $colorLimit) : '';

            $table[] = [
                'Номер' => $counted ? (string) $number : '',
                'Фамилия' => (string) ($row['Фамилия'] ?? ''),
                'Имя' => (string) ($row['Имя'] ?? ''),
                'Статус' => $status,
                'Время' => $worked ? Format::minutes((int) ($row['Время'] ?? 0)) : '',
                // На оплаченном дне столбец «Оплата» заполнен у каждой строки: у нерабочего дня
                // (больничный, прогул) там нуль, а не пустое место — так печатал v2, и это видно
                // в паре show_day_1 (строка «На больничном» → «0₽»).
                'Оплата' => $paid
                    ? Format::payment($worked ? ($row['Оплата'] ?? null) : 0.0)
                    : '',
                'Неоплаченное' => $paid && $worked
                    ? Format::minutes((int) ($row['НеоплаченноеВремя'] ?? 0))
                    : '',
                'Баллы' => self::points($row, $accounting, $worked, $precision),
                'Класс' => $class,
                'Фон' => $color,
            ];
        }

        return $table;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function points(array $row, int $accounting, bool $worked, int $precision): string
    {
        if ($accounting === 0) {
            // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
            return 'НЕ УЧИТЫВАЕТСЯ';
        }

        // Строка со статусом не «ОК» печатает нуль, а не пустое место: так было в v2 (пара
        // show_day_1, строка «На больничном» → «0.000»), и клетка говорит, что баллов нет,
        // а не что столбец не заполнен.
        return Format::points($worked ? (float) ($row['Баллы'] ?? 0.0) : 0.0, $precision);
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

        // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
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
     * Показать форму правки.
     *
     * Отметки от подделки в собранных данных нет, и это нарочно: сборка чистая (editData, saveData)
     * и проверяется без базы и без сессии, а отметка живёт в сессии. Кладёт её в общие значения вида
     * точка входа — одна на все формы приложения (решение 82).
     *
     * @param array<string, mixed> $data
     */
    private function form(array $data, int $status = 200): void
    {
        $this->view->render('day/edit.php', $data, $status);
    }

    /**
     * Можно ли этому человеку править этот день: есть ли у него право «Изменение».
     *
     * Второго запроса здесь нет: вошедшего нашёл шлюз на этом же запросе и положил в общие значения
     * вида, а он и есть тот, кто смотрит страницу. Пусто бывает там, где контроллер звали без шлюза
     * (прогон, выдуманные случаи): права тогда не спрашивали, и ссылки на правку нет.
     */
    private function mayEdit(): bool
    {
        $user = $this->viewer();

        return $user !== null && $user->can(Rights::EDIT);
    }

    /**
     * Кто смотрит страницу или правит день, или `null`, если вход не спрашивали.
     */
    private function viewer(): ?User
    {
        $user = $this->view->shared('user');

        return $user instanceof User ? $user : null;
    }

    /**
     * Кто вносит данные — то, что уедет отметкой о редакторе в три таблицы (sql-layer/10, п. 6).
     *
     * Фамилия, имя и группа берутся у вошедшего (п. 19): кто правит день, известно только входу,
     * и в v2 отметку собирали так же — из вошедшего (`classDayUpdater`: `get_surname`, `get_name`,
     * `get_instrument()->get_ru()`). Отметка — про человека, а не про день: у правящего стоит его
     * группа, даже если он правит чужую (а такое бывает только у держателя «Техобслуживания»).
     *
     * Пусто бывает там, где контроллер звали без шлюза (прогон, выдуманные случаи): пустое значение
     * и значит «редактор неизвестен», а строка о редакторе на экране дня такую отметку не показывает
     * вовсе (editorLine). Выдумывать за человека имя нельзя.
     *
     * Адрес берётся из заголовка нашего сервера: `REMOTE_ADDR` — это адрес прокси, а не человека
     * (architecture/01). Браузер приходит строкой `User-Agent` как есть; урезает её до длины колонки
     * уже DayWriter.
     *
     * @return array{Фамилия: string, Имя: string, Инструмент: string, Адрес: string, Браузер: string}
     */
    private static function editor(?User $user): array
    {
        $address = $_SERVER['HTTP_X_REAL_IP'] ?? '';
        $browser = $_SERVER['HTTP_USER_AGENT'] ?? '';

        return [
            'Фамилия' => $user === null ? '' : $user->surname(),
            'Имя' => $user === null ? '' : $user->name(),
            'Инструмент' => $user === null ? '' : $user->group(),
            'Адрес' => is_string($address) ? trim($address) : '',
            'Браузер' => is_string($browser) ? trim($browser) : '',
        ];
    }

    /**
     * Ответ на запись — перенаправление: без него обновление страницы сохраняло бы день второй раз.
     *
     * Тела у ответа нет вовсе, и заголовок ставится до всякого вывода: страница, показанная здесь
     * же, перенаправление бы отменила (architecture/01). Поэтому вызывающий сразу возвращает
     * управление, а слово о записи человек увидит уже на экране дня — его несёт сессия (Flash).
     */
    private static function redirect(string $address): void
    {
        header('Location: ' . $address, true, 303);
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

    /**
     * Норма оплаты из базы: пустое и ноль — это «нормы нет», то есть `NULL` (решение 121).
     *
     * Норма — целое число больше нуля (решения 121 и 122), поэтому ноль нормой не считается
     * нигде: у дня он значит «день не оплачивался» (§9 схемы), у группы — «нормы у группы нет»
     * (§1, п. 5). Отрицательное число нормой тоже быть не может: такого в базе не должно быть
     * вовсе, а если оно там есть, показать его как норму — хуже, чем показать «нормы нет».
     *
     * То же правило стоит на чтении из базы (DayRepository::norm): ноль, прочитанный там,
     * нормой уже не считается, и сюда он попадает только из выдуманных данных проверок —
     * экран дня и форма правки обязаны читать его так же, как читает база.
     */
    private static function norm(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $norm = (float) $value;

        return $norm > 0.0 ? $norm : null;
    }
}
