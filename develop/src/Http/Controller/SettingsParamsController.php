<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\User;
use App\Domain\Day\CalendarNames;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\SettingsRepository;
use App\Infrastructure\Database\SqlLog;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\Date\DateText;
use App\Support\Security\Csrf;
use App\Support\Session\Flash;
use App\Support\View\Menu;
use App\Support\View\View;
use DateTimeImmutable;
use PDOException;

/**
 * Экран «Параметры»: /settings/params — правила-числа, общие для всех групп (architecture.md §16).
 *
 * До этого экрана правила жили в файлах, и поменять их мог только тот, у кого есть FTP: шаг минут
 * стоял в одном классе, окно правки — в другом, знаки после запятой — в третьем. Здесь у них одно
 * место и одна кнопка. Экран системный, а не групповой: настройки общие для всех групп, поэтому
 * группы в адресе у него нет и быть не может, а право — «Техобслуживание» (решения 74 и 85),
 * то же, что у списка групп и техобслуживания.
 *
 * Что экран делает и чего не делает:
 *
 *   - **правит значения** через таблицу «Настройки»: значение и рядом с ним — кто и когда его менял
 *     (`SettingsRepository::save`). Что допустимо — решает не экран, а `Settings::check`: на экране
 *     и на страницах одна и та же проверка, и второй её копии не заводится;
 *   - **держит умолчание там, где ему место** — в `config.php`. У каждой настройки одно умолчание
 *     (§16), и оно не записывается в таблицу: значение, равное умолчанию, строки не держит вовсе.
 *     Поэтому «вернуть по умолчанию» — это удалить строку, и отдельной кнопки для этого нет:
 *     вписать умолчание в поле и сохранить — то же самое, и одной дорогой меньше;
 *   - **не показывает сессию, название системы и часовой пояс.** Они остались в `config.php`
 *     (решение 96): простой сессии и её предупреждение нужны раньше, чем известно, где база, —
 *     сессия заводится до всякого соединения, а часовой пояс и название системы это свойство
 *     площадки, а не пожелание заказчика. Экран говорит об этом словами, а не молчанием;
 *   - **не пишет в журнал действий.** История действий администратора ждёт переезда (решение 94);
 *     кто и когда менял настройку — видно на самом экране, у её поля.
 *
 * Ключи, подписи и группы полей описаны здесь же. Разделение такое: `Settings` отвечает на вопрос
 * «что допустимо в этой настройке» и знает её ключ, `config.php` — «сколько по умолчанию», а этот
 * класс — «как она называется на экране и в каком порядке стоит». Имя настройки на экране — дело
 * экрана: там оно и стоит, рядом с полем. За тем, что списки сошлись, следит прогон: случай
 * сверяет ключи отсюда с `Settings::keys()` и ловит настройку описанную, но не показанную.
 *
 * Сохраняется всё или ничего. Кнопка на экране одна, полей на ней больше десятка, и «три записались,
 * четвёртая нет» читалось бы как «записалось всё» — узнать обратное человеку неоткуда. Поэтому
 * сперва проверяются все поля и только потом пишется пачка, одной сделкой.
 *
 * Ответ на действие — перенаправление на тот же экран (Post/Redirect/Get, как у музыкантов, групп
 * и техобслуживания): обновление страницы не должно повторять запись. Слово о сделанном уезжает
 * одноразовым словом сессии и перечисляет, что именно изменилось: человек нажал одну кнопку
 * на десяток полей, и «сохранено» не отвечает на вопрос, что из этого поменялось.
 *
 * Разметки здесь нет — она в `views/settings/params.php`, и собирает её `screenData`: функция
 * нарочно чистая (строки таблицы приходят аргументом, соединения внутри нет), чтобы разметку
 * можно было проверить без базы (tests/Checks/ParamsChecks).
 */
final class SettingsParamsController
{
    /** Адрес экрана. Группы в нём нет: настройки общие для всех групп. */
    private const ADDRESS = '/settings/params';

    /** Форма пришла не с этой страницы или устарела: разбирать её нельзя (§10). */
    // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
    private const STALE_FORM = 'Форма устарела: страница открывалась заново, действие не выполнено.'
        . ' Повторите его.';

    /** Действие не названо или названо незнакомым словом. */
    // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
    private const NO_ACTION = 'Ничего не сделано: непонятное действие.';

    // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
    private const REFUSED = 'Не записано: база отказала. Подробность записана в журнал сервера.';

    /** Нажатие, которое ничего не изменило: это не запись, и говорить о ней как о записи нельзя. */
    // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
    private const SAME = 'Ничего не менялось: в полях те же значения, что и были.';

    /**
     * Имена настроек на экране: ключ => подпись у поля.
     *
     * Имя — не то же, что подпись из `Settings`: там сказано, что допустимо («целое число минут
     * от 1 до 60»), а здесь — что это за настройка («Шаг минут при вводе»). Одно попадает
     * в сообщение об ошибке, другое стоит перед полем, и оба нужны.
     *
     * @var array<string, string>
     */
    private const LABELS = [
        'input.minute_step' => 'Шаг минут при вводе',
        'input.edit_window_days' => 'Окно правки, дней назад',
        'input.money_limit' => 'Предел денег в поле, рублей',
        'statistics.color_limit_days' => 'Предел цветовой шкалы: дни',
        'statistics.color_limit_months_years' => 'Предел цветовой шкалы: месяцы и годы',
        'statistics.columns_per_table' => 'Колонок периодов в таблице статистики',
        'display.precision' => 'Знаков после запятой при выводе',
        'display.sum_precision' => 'Знаков после запятой при выводе суммы',
        'calendar.no_data_days' => 'Порог «нет данных», дней',
        'calendar.week_first_day' => 'Первый день недели',
        'calendar.day_offset' => 'Сдвиг дня, часов',
        'calendar.date_format' => 'Формат даты на экране',
    ];

    /**
     * Группы полей — в том порядке, в каком они стоят на странице: заголовок, пояснение и ключи.
     *
     * Группы выбраны заказчиком, и они не украшение: десяток с лишним полей одним списком читается
     * как столько же равных вопросов, а настройки относятся к разным делам — к вводу, к таблицам
     * и к календарю. Порядок групп и полей внутри них — тот же, что у `Settings::keys()`: описание
     * настройки перечисляет их в порядке экрана, и прогон сверяет эти два списка.
     *
     * Пояснение — одна фраза на группу, а не на поле, и это тоже выбор: у каждого поля уже
     * сказано, что в него допустимо, а что оно меняет — общее у всей группы. Три фразы читаются,
     * десять подряд — нет; зато фраза у группы отвечает на вопрос, с которым человек и пришёл
     * на этот экран: «а что изменится, если я это поправлю».
     *
     * Группы «Сессия и служебное» здесь нет: её настройки остались в `config.php` (решение 96).
     *
     * @var array<string, array{note: string, keys: list<string>}>
     */
    private const GROUPS = [
        'Правила ввода и правки' => [
            'note' => 'Шаг минут — на сколько минут разбит час в форме дня: при 5 в поле ввода '
                . 'пять минут, десять и так далее. Окно правки — сколько дней назад день ещё '
                . 'открыт для правки; ноль значит «только сегодня». Обе настройки говорят '
                . 'о том, что человеку позволено, а не о том, что уже записано: записанные дни '
                . 'от них не пересчитываются. Предел денег — то число рублей, меньше которого '
                . 'принимаются оплата строки дня, норма дня и норма группы: проверка у всех трёх '
                . 'одна, и потому в словах у поля стоит «меньше», а не «не больше». Предела '
                . 'касается только ввод: записанные числа он не трогает и не пересчитывает.',
            'keys' => [
                'input.minute_step',
                'input.edit_window_days',
                'input.money_limit',
            ],
        ],
        'Шкала и вид таблиц' => [
            'note' => 'Цвет клетки на экране статистики тем гуще, чем больше баллов, и предел '
                . 'шкалы — то число баллов, дальше которого цвет уже не меняется: свой у дней '
                . 'и свой у месяцев с годами, где баллы крупнее. Колонок — сколько периодов '
                . 'стоит в одной таблице статистики. Знаков — сколько цифр после запятой '
                . 'печатается у баллов; у суммы за период своё число знаков (решение 127): '
                . 'на экране суммы баллы печатают и таблица, и диаграмма, и число у них одно.',
            'keys' => [
                'statistics.color_limit_days',
                'statistics.color_limit_months_years',
                'statistics.columns_per_table',
                'display.precision',
                'display.sum_precision',
            ],
        ],
        'Календарь и даты' => [
            'note' => 'Порог «нет данных» — сколько дней должно пройти, чтобы пустой день читался '
                . 'выходным, а не пропуском данных. Первый день недели — с какого дня '
                . 'начинается неделя в сетке месяца. Сдвиг дня — на сколько часов сдвинуты '
                . 'сутки: при 12 часах до полудня идёт вчерашний день, и работа после полуночи '
                . 'попадает в тот день, к которому её относят. Формат даты — как дата печатается '
                . 'на всех экранах.',
            'keys' => [
                'calendar.no_data_days',
                'calendar.week_first_day',
                'calendar.day_offset',
                'calendar.date_format',
            ],
        ],
    ];

    public function __construct(
        private readonly Config $config,
        private readonly View $view,
        private readonly SqlLog $sqlLog,
    ) {
    }

    /**
     * Экран: GET /settings/params.
     *
     * @param array<string, string> $params
     */
    public function index(array $params = []): void
    {
        $this->screen();
    }

    /**
     * Действие: POST /settings/params. Адрес один, действие одно — сохранить; имя кнопки всё равно
     * читается, как у соседних экранов: у формы должно быть названо то, что она делает, а не
     * угадано по адресу (§5).
     *
     * @param array<string, string> $params
     */
    public function action(array $params = []): void
    {
        $user = $this->viewer();

        if ($user === null) {
            // Право маршрута уже спрошено шлюзом — здесь только «а кто вообще нажал».
            $this->forbidden();

            return;
        }

        if (!Csrf::check($_POST['_csrf'] ?? null)) {
            // Запрос, который не признан своим, разбирать нельзя: ни одного значения из него
            // в форме не остаётся — ровно как у музыкантов, у групп и у техобслуживания.
            $this->screen([self::STALE_FORM], [], [], 400);

            return;
        }

        if ((string) ($_POST['action'] ?? '') !== 'save') {
            // Имя кнопки читается, а не угадывается по адресу (§5): у формы названо то, что она
            // делает. Незнакомое слово — это не нажатие «Сохранить», и разбирать его незачем:
            // ни одно поле из такого запроса в форму не возвращается.
            $this->screen([self::NO_ACTION], [], [], 400);

            return;
        }

        $typed = self::typed();
        $settings = new Settings($this->config);

        try {
            $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
            $repository = new SettingsRepository($pdo);
            $rows = $repository->rows();
        } catch (PDOException $e) {
            error_log(sprintf('[suzm] чтение настроек: %s %s', $e->getCode(), $e->getMessage()));

            $this->screen([self::REFUSED], $typed, [], 400);

            return;
        }

        $plan = self::plan($settings, $rows, $typed);

        if ($plan['problems'] !== []) {
            // Не записано ничего: у экрана одна кнопка, и половина сохранённого читалась бы
            // как сохранённое всё. Введённое остаётся в полях — вместе с ошибкой у поля.
            $this->screen([], $typed, $plan['problems'], 400);

            return;
        }

        $moment = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');

        try {
            $repository->save($plan['change'], $plan['remove'], $user->fullName(), $moment);
        } catch (PDOException $e) {
            // Наружу — слово, в журнал — подробность: пути и имена таблиц человеку не показываем.
            error_log(sprintf('[suzm] запись настроек: %s %s', $e->getCode(), $e->getMessage()));

            Flash::put(self::REFUSED);
            $this->redirect(self::ADDRESS);

            return;
        }

        Flash::put(self::word($settings, $plan['change'], $plan['remove']));
        $this->redirect(self::ADDRESS);
    }

    /**
     * Данные экрана — то, что получает шаблон, и то, чем проверяется разметка.
     *
     * Функция чистая нарочно: ни соединения, ни чтения таблицы внутри — строки приходят аргументом,
     * умолчания тоже (они в `config.php`, и их отдаёт `Settings`). Иначе разметку нельзя было бы
     * проверить без базы, а разметка здесь решает не меньше запроса: именно она говорит, что стоит
     * в поле, откуда взялось значение и что из этого — умолчание.
     *
     * Поле показывает **записанное** значение, а не то, на котором страница работает: недопустимое
     * значение из базы страницы не роняют (работают на умолчании, §16), но экран — единственное
     * место, где это можно исправить, и потому оно видно здесь как есть, с пометкой `broken`.
     *
     * Введённое (`$typed`) перекрывает записанное: человек, ошибшийся в одном поле, должен видеть
     * остальные так, как их набрал, а не как они лежат в базе.
     *
     * @param array<string, array{value: string, who: string, when: string}> $rows строки таблицы
     * @param list<string> $errors слова об отказе, не относящиеся к одному полю
     * @param array<string, string> $typed введённые значения: ключ => строка, как набрана
     * @param array<string, string> $problems ошибки полей: ключ => чем значение плохо
     *
     * @return array{
     *     title: string,
     *     groups: list<array{title: string, note: string, fields: list<array{
     *         key: string, label: string, value: string, default: string, words: string,
     *         choices: list<string>|null, changed: string, own: bool, broken: bool, error: string
     *     }>}>,
     *     flash: string|null,
     *     errors: list<string>
     * }
     */
    public static function screenData(
        Settings $settings,
        array $rows,
        ?string $flash,
        array $errors,
        array $typed = [],
        array $problems = [],
    ): array {
        $format = self::dateFormat($settings, $rows);
        $groups = [];

        foreach (self::GROUPS as $title => $group) {
            $fields = [];

            foreach ($group['keys'] as $key) {
                $row = $rows[$key] ?? null;
                $default = $settings->default($key);

                $fields[] = [
                    'key' => $key,
                    'label' => self::label($key),
                    'value' => array_key_exists($key, $typed)
                        ? $typed[$key]
                        : ($row['value'] ?? $default),
                    'default' => $default,
                    'words' => Settings::title($key),
                    'choices' => Settings::choices($key),
                    'changed' => $row === null ? '' : self::changed($row, $format),
                    'own' => $row !== null,
                    'broken' => $row !== null && Settings::check($key, $row['value']) !== null,
                    'error' => $problems[$key] ?? '',
                ];
            }

            $groups[] = ['title' => $title, 'note' => $group['note'], 'fields' => $fields];
        }

        return [
            'title' => 'Параметры',
            'groups' => $groups,
            'flash' => $flash,
            'errors' => $errors,
        ];
    }

    /**
     * Ключи настроек в порядке экрана — тот же список, что у `Settings::keys()`.
     *
     * Открыт наружу для прогона: случай сверяет его со списком описания и ловит настройку
     * описанную, но не показанную на экране, — и наоборот, поле, которого нет в описании
     * (такое поле некуда записать).
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_merge(...array_map(
            static fn (array $group): array => $group['keys'],
            array_values(self::GROUPS),
        ));
    }

    /**
     * Что записать, что убрать и что не так — по введённым полям.
     *
     * Три ответа, а не один, потому что они про разное: значение записывается, строка удаляется
     * (это и есть возврат к умолчанию), а ошибка поля не записывается вовсе.
     *
     * Читаются только описанные настройки: список ключей берётся из `self::GROUPS`,
     * а не из запроса.
     * Чужое поле в форме — это не настройка, и записывать его некуда; так же карточка музыканта
     * не читает полей, которых не показывает (решение 86).
     *
     * Неизменённое не пишется: иначе каждое нажатие «Сохранить» переписывало бы «кто и когда»
     * у всех двенадцати настроек, и память о правке говорила бы о том, кто нажал последним,
     * а не о том, кто менял.
     *
     * Открыт наружу для прогона: случай проверяет самое ценное в этом экране — что записывается,
     * что убирается и что отвергается, — а через разметку этого не видно. Копия правила в проверке
     * была бы проверкой копии: и «вписал умолчание — строка уходит», и «неизменённое не пишется»
     * живут здесь, и здесь же их сторожат.
     *
     * @param array<string, array{value: string, who: string, when: string}> $rows
     * @param array<string, string> $typed
     *
     * @return array{
     *     change: array<string, string>,
     *     remove: list<string>,
     *     problems: array<string, string>
     * }
     */
    public static function plan(Settings $settings, array $rows, array $typed): array
    {
        $change = [];
        $remove = [];
        $problems = [];

        foreach (self::keys() as $key) {
            $value = trim($typed[$key] ?? '');
            $problem = Settings::check($key, $value);

            if ($problem !== null) {
                // Пустое поле — тоже ошибка, и говорит о ней Settings: «настройка не задана».
                $problems[$key] = $problem;

                continue;
            }

            $default = $settings->default($key);
            $stored = $rows[$key]['value'] ?? $default;

            if ($value === trim($stored)) {
                continue;
            }

            if ($value === $default) {
                // Вписали умолчание — значит, строке в базе стоять не для чего: так настройку
                // и возвращают, и отдельной кнопки «по умолчанию» не заводится.
                $remove[] = $key;

                continue;
            }

            $change[$key] = $value;
        }

        return ['change' => $change, 'remove' => $remove, 'problems' => $problems];
    }

    /**
     * Слово после сохранения: что именно изменилось.
     *
     * Перечисляются настройки, а не говорится «сохранено»: кнопка одна на десяток полей, и человек
     * хочет знать, какие из них он действительно поменял. У возврата к умолчанию называется и само
     * умолчание — по нему видно, что записалось именно то, что он имел в виду.
     *
     * @param array<string, string> $change
     * @param list<string> $remove
     */
    private static function word(Settings $settings, array $change, array $remove): string
    {
        if ($change === [] && $remove === []) {
            return self::SAME;
        }

        $parts = [];

        foreach ($change as $key => $value) {
            $parts[] = '«' . self::label($key) . '» — ' . $value;
        }

        foreach ($remove as $key) {
            $parts[] = '«' . self::label($key) . '» — по умолчанию, ' . $settings->default($key);
        }

        // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
        return 'Сохранено: ' . implode('; ', $parts) . '. Действует сразу: настройки читаются'
            . ' заново на каждой странице.';
    }

    /**
     * Поля формы как они пришли: ключ => строка, как набрана.
     *
     * Пробелы здесь не снимаются: их дело — проверка (`Settings::check` пробелы прощает), а поле
     * показывает то, что человек набрал. Нестроковое значение (форма подделана массивом) считается
     * пустым: пустое поле проверка отвергнет с внятным словом, а не с ошибкой PHP.
     *
     * @return array<string, string>
     */
    private static function typed(): array
    {
        $posted = $_POST['set'] ?? [];
        $posted = is_array($posted) ? $posted : [];

        $typed = [];

        foreach (self::keys() as $key) {
            $value = $posted[$key] ?? '';

            $typed[$key] = is_string($value) ? $value : '';
        }

        return $typed;
    }

    /**
     * Экран целиком: строки таблицы, умолчания из config.php и слово о прошлом действии.
     *
     * `Settings` здесь заводится без соединения: значения полей экран берёт из строк таблицы,
     * которые прочитал сам, и второго чтения той же таблицы не будет (§16).
     *
     * @param list<string> $errors
     * @param array<string, string> $typed
     * @param array<string, string> $problems
     */
    private function screen(
        array $errors = [],
        array $typed = [],
        array $problems = [],
        int $status = 200,
    ): void {
        if ($this->viewer() === null) {
            $this->forbidden();

            return;
        }

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);

        $this->view->render('settings/params.php', self::screenData(
            new Settings($this->config),
            (new SettingsRepository($pdo))->rows(),
            Flash::take(),
            $errors,
            $typed,
            $problems,
        ), $status);
    }

    /**
     * Имя настройки на экране — или её ключ, если имени нет.
     *
     * Ключ вместо имени — не украшение, а след ошибки кода, и он виден сразу: списки сверяет
     * прогон (tests/Checks/ParamsChecks), поэтому до заказчика такая строка не доходит.
     */
    private static function label(string $key): string
    {
        return self::LABELS[$key] ?? $key;
    }

    /**
     * Запись даты, которой экран печатает «когда менял»: значение из базы, а если оно недопустимо —
     * умолчание, как и на всякой странице (§16).
     *
     * Проверка здесь та же, что у страниц (`Settings::check`), и второй её копии нет; своё здесь
     * только умолчание вместо недопустимого значения, и нужно оно потому, что экран читает таблицу
     * сам — одним запросом, вместе с «кто и когда» (через `Settings::text` она прочиталась бы
     * второй раз).
     *
     * @param array<string, array{value: string, who: string, when: string}> $rows
     */
    private static function dateFormat(Settings $settings, array $rows): string
    {
        $value = trim($rows['calendar.date_format']['value'] ?? '');

        return Settings::check('calendar.date_format', $value) === null
            ? $value
            : $settings->default('calendar.date_format');
    }

    /**
     * Момент изменения: дата — словом из настроек, время — часами и минутами.
     *
     * В базе это `DATETIME` («2019-10-07 12:34:56»). Испорченная строка даёт пустую, а не
     * исключение: одна кривая запись в таблице не должна закрывать экран, которым её же
     * и правят.
     */
    private static function moment(string $when, string $format): string
    {
        $when = trim($when);
        $date = substr($when, 0, 10);

        if (!DateText::isDate($date)) {
            return '';
        }

        $time = substr($when, 11, 5);

        return CalendarNames::dateNumeric($date, $format) . ($time === '' ? '' : ' ' . $time);
    }

    /**
     * Строка «кто и когда менял» — или пустая, если сказать нечего.
     *
     * Пустая она и тогда, когда в строке нет имени: «изменено тогда-то» без имени ничего
     * не объясняет, а завести строку в таблице мог кто угодно и руками. Такую память не печатаем
     * вовсе — поле и так показывает значение, и этого довольно.
     *
     * @param array{value: string, who: string, when: string} $row
     */
    private static function changed(array $row, string $format): string
    {
        $who = trim($row['who']);

        if ($who === '') {
            return '';
        }

        $moment = self::moment($row['when'], $format);

        // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
        return 'менял: ' . $who . ($moment === '' ? '' : ', ' . $moment);
    }

    /**
     * Кто смотрит страницу, или `null`, если вход не спрашивали.
     *
     * Пусто бывает только там, где контроллер звали без шлюза (прогон, выдуманные случаи): у самого
     * экрана право «Техобслуживание» стоит маршрутом, и без вошедшего сюда не попадают.
     */
    private function viewer(): ?User
    {
        $user = $this->view->shared('user');

        return $user instanceof User ? $user : null;
    }

    /**
     * Отказ словами v2 — тот же шаблон, что у шлюза: второй такой страницы в приложении
     * не заводится.
     */
    private function forbidden(): void
    {
        $this->view->render('errors/403.php', [
            'title' => 'Доступ запрещён',
            'user' => $this->view->shared('user'),
        ], 403);
    }

    /**
     * Ответ на действие — перенаправление (303): кнопка «обновить» не повторяет запись.
     *
     * Адрес ответа — тот же экран плюс хвост группы (`Menu::sharedTail`), и правило у хвоста то же,
     * что у ссылки меню: общий экран группы в пути не называет, и без хвоста человек после сохранения
     * вернулся бы в свою группу (решение 87). Берётся он из общих значений вида — тех же, из которых
     * его взяла форма: посчитанный здесь второй раз, он мог бы разойтись с адресом формы, и ответ ушёл
     * бы не туда, откуда запрос пришёл.
     */
    private function redirect(string $address): void
    {
        header('Location: ' . url($address . Menu::sharedTail($this->view)), true, 303);
    }
}
