<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\Rights;
use App\Domain\Auth\User;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\SettingsRepository;
use App\Infrastructure\Database\SqlLog;
use App\Infrastructure\Database\StatsRepository;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\Date\DateText;
use App\Support\Security\Csrf;
use App\Support\Session\Flash;
use App\Support\View\View;
use PDOException;

/**
 * Экран «Группы»: /settings/groups (architecture.md §5 и §16).
 *
 * Это замена страницы групп v2 (`instruments.php`), и заменяет она её целиком: в v2 список групп
 * только показывался — группы заводили и переименовывали руками в базе, а рядом с каждой стояла
 * ссылка на сумму. Здесь группы и заводят, и переименовывают, и убирают, и список остался: со
 * ссылками на сумму и статистику — так же, как на временной главной, откуда этот список уходит.
 *
 * Право у экрана — «Техобслуживание»: список групп и их имена — общие для всей системы, а не для
 * одной группы (решение 74, §13, п. 30). Поэтому группы в адресе нет, а есть она сама — списком.
 *
 * Что экран делает и чего не делает:
 *
 *   - **правит все три имени группы** — `Инструмент`, `Instrument` и `Ирм` (решение 76). Все три
 *     нужны по-своему: русским именем связаны музыканты, дни и занятость; латиница стоит в адресах
 *     страниц; «Ирм» — родительный падеж множественного числа для заголовков («скрипок»);
 *   - **переносит записи за переименованным русским именем.** Имя группы — первичный ключ, и часть
 *     таблиц связана с ним ключами, а часть — нет. Поэтому перенос делает не только база: `Дни`,
 *     архив, строки входа и корректировки уезжают вместе с группой одной сделкой
 *     (`GroupRepository::carry`). Иначе переименование разделило бы группу надвое — с музыкантами
 *     здесь, а с днями работы там;
 *   - **заводит группу без нормы оплаты** (`NULL`): норма — деньги группы, и ставит её
 *     администратор группы на экране «Настройки → Группа» (§16). Экран показывает её для сведения;
 *   - **убирает только пустую группу.** Группу с музыкантами не даёт убрать база, а с днями —
 *     проверка в слое: у «Дни» внешнего ключа нет, и удаление оставило бы дни без группы (§9);
 *   - **не выдаёт прав.** Ни «Администрирование», ни «Техобслуживание» этим экраном не выдаются:
 *     кто чем владеет, видно на экране «Музыканты группы», и это дело «Администрирования».
 */
final class SettingsGroupsController
{
    /** Форма пришла не с этой страницы или устарела: разбирать её нельзя (§10). */
    private const STALE_FORM = 'Форма устарела: страница открывалась заново, действие не выполнено. Повторите его.';

    /** Действие не названо или названо незнакомым словом. */
    private const NO_ACTION = 'Ничего не сделано: непонятное действие.';

    /**
     * Заведение группы без одного из трёх имён.
     *
     * Пустого имени не бывает ни у одного из трёх, и это не придирка: русское имя — ключ группы,
     * латиница — адрес её страниц, «Ирм» — подпись в заголовках. Группа без латиницы сделала бы
     * недостижимыми и день, и сумму; группа без «Ирм» осталась бы без подписи. Придумывать
     * недостающее за человека экран не станет: латиница из русского имени — это уже перевод,
     * а перевод бывает и «alt», и «viola».
     */
    private const NEEDS_NAME = 'Не добавлено: нужны все три имени группы — русское, латиница для адресов'
        . ' и «Ирм» для заголовков.';

    /** Правка строки, у которой не осталось одного из имён: ключа группы не бывает пустым. */
    private const NEEDS_KEY = 'Не сохранено: у группы должны остаться все три имени — русское, латиница'
        . ' и «Ирм».';

    private const NOT_ADDED = 'Не добавлено: группа с таким русским именем или с такой латиницей уже есть.';

    private const TAKEN = 'Не сохранено: группа с таким русским именем или с такой латиницей уже есть.';

    /** Группы, которую назвали, уже нет: страница устарела — её переименовали или убрали. */
    private const GONE = 'Ничего не сделано: такой группы уже нет. Обновите страницу.';

    private const NOT_REMOVED = 'Не убрано: за группой есть музыканты или дни работы. Убирают только'
        . ' пустую группу — заведённую по ошибке; за группой с записями стоят дни её работы,'
        . ' и потерять их нельзя.';

    /** Значение длиннее колонки: строгий режим базы такое не обрезает, а отвергает. */
    private const TOO_LONG = 'Не записано: значение длиннее, чем принимает база. Сократите его и повторите.';

    private const REFUSED = 'Не записано: база отказала. Подробность записана в журнал сервера.';

    /** SQLSTATE «строка не влезла в колонку»: единственная беда записи с понятным человеку ответом. */
    private const TRUNCATED = '22001';

    public function __construct(
        private readonly Config $config,
        private readonly View $view,
        private readonly SqlLog $sqlLog,
    ) {
    }

    /**
     * Экран: GET /settings/groups.
     */
    public function index(): void
    {
        $this->screen();
    }

    /**
     * Действие: POST /settings/groups. Адрес один, действия различаются именем нажатой кнопки —
     * отдельного адреса на каждую кнопку не заводится (§5), как и у экрана музыкантов.
     */
    public function action(): void
    {
        // Права спрашивает и точка входа (право маршрута), и здесь: экран общий для всей системы,
        // и запрос, пришедший без шлюза, не должен менять группы. Кто смотрит — берётся из общих
        // значений вида: их положила точка входа перед вызовом обработчика.
        $user = $this->view->shared('user');

        if (!$user instanceof User || !$user->can(Rights::SERVICE)) {
            $this->forbidden();

            return;
        }

        if (!Csrf::check($_POST['_csrf'] ?? null)) {
            // Запрос, который не признан своим, разбирать нельзя: ни одного значения из него
            // в форме не остаётся — ровно как у музыкантов и у сохранения дня.
            $this->screen([self::STALE_FORM], 400);

            return;
        }

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $groups = new GroupRepository($pdo);

        try {
            $word = match ((string) ($_POST['action'] ?? '')) {
                'add' => $this->add($groups),
                'save' => $this->store($groups),
                'remove' => $this->forget($groups),
                default => self::NO_ACTION,
            };
        } catch (PDOException $e) {
            // Наружу — слово, в журнал — подробность: пути и имена таблиц человеку не показываем.
            error_log(sprintf('[suzm] запись в «Группы»: %s %s', $e->getCode(), $e->getMessage()));

            $word = (string) $e->getCode() === self::TRUNCATED ? self::TOO_LONG : self::REFUSED;
        }

        Flash::put($word);
        self::redirect('/settings/groups');
    }

    /**
     * Данные экрана — то, что получает шаблон, и то, чем проверяется разметка.
     *
     * Функция чистая нарочно: ни соединения, ни настроек внутри, всё приходит аргументами. Сегодняшняя
     * дата — тоже аргумент, а не `date()` внутри: адрес статистики собирается здесь, и проверка
     * разметки должна видеть его одним и тем же в любой день.
     *
     * Адреса собираются здесь, а не в шаблоне: адрес — это правило, а не разметка, и правило это
     * то же, что было у временного списка на главной: список ушёл сюда, и правило адреса —
     * вместе с ним.
     * Латиница кодируется: имя группы может быть кириллицей или с пробелом, и некодированное имя
     * в адресе поехало бы по строкам.
     *
     * @param list<array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}> $groups
     * @param array<string, array{Музыканты: int, Дни: int}> $counts записи за группами, по русскому имени
     * @param string $today сегодняшняя дата, ГГГГ-ММ-ДД — дата в адресе статистики; считается она
     *                      по настройке calendar.day_offset (§16), а приходит сюда значением
     * @param list<string> $errors
     *
     * @return array{title: string, rows: list<array<string, mixed>>, flash: string|null, errors: list<string>}
     */
    public static function screenData(
        array $groups,
        array $counts,
        string $today,
        ?string $flash,
        array $errors,
    ): array {
        $rows = [];

        foreach ($groups as $group) {
            $latin = rawurlencode($group['Instrument']);
            $count = $counts[$group['Инструмент']] ?? ['Музыканты' => 0, 'Дни' => 0];

            $rows[] = [
                'Инструмент' => $group['Инструмент'],
                'Instrument' => $group['Instrument'],
                'Ирм' => $group['Ирм'],
                'НормаОплаты' => $group['НормаОплаты'],
                'Музыкантов' => $count['Музыканты'],
                'Дней' => $count['Дни'],
                // Пустую группу видно и по числам, но решает всё она: кнопка «убрать» появляется
                // только там, где убирать есть что (см. исключение в `remove`).
                'Пустая' => $count['Музыканты'] === 0 && $count['Дни'] === 0,
                // Ссылки — на весь учётный период: у суммы отсутствующие даты и означают весь период
                // группы, статистика открывается третьим уровнем («весь учётный период»).
                'Сумма' => url('/sum/' . $latin),
                'Статистика' => url('/statistics/' . $latin . '/' . $today
                    . '?level=' . StatsRepository::LEVEL_YEARS),
            ];
        }

        return [
            'title' => 'Группы',
            'rows' => $rows,
            'flash' => $flash,
            'errors' => $errors,
        ];
    }

    /**
     * Экран целиком: список, числа за группами и слово о прошлом действии.
     *
     * @param list<string> $errors
     */
    private function screen(array $errors = [], int $status = 200): void
    {
        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $groups = new GroupRepository($pdo);
        $settings = new Settings($this->config, new SettingsRepository($pdo));

        $this->view->render('settings/groups.php', self::screenData(
            $groups->all(),
            $groups->counts(),
            // Сегодняшний день — по настройке calendar.day_offset (§16), а не по часам сервера:
            // ссылка на статистику должна вести на тот день, который считается сегодняшним
            // везде в системе, включая полночь.
            DateText::today($settings->int('calendar.day_offset')),
            Flash::take(),
            $errors,
        ), $status);
    }

    /**
     * Завести группу.
     */
    private function add(GroupRepository $groups): string
    {
        $russian = trim((string) ($_POST['add_russian'] ?? ''));
        $latin = trim((string) ($_POST['add_latin'] ?? ''));
        $irm = trim((string) ($_POST['add_irm'] ?? ''));

        if ($russian === '' || $latin === '' || $irm === '') {
            return self::NEEDS_NAME;
        }

        if (!$groups->add($russian, $latin, $irm)) {
            return self::NOT_ADDED;
        }

        // Про норму сказано не для красоты: без неё группу не посчитать, и человек должен знать,
        // что это ещё не сделано — и где делается.
        return 'Группа «' . $russian . '» заведена. Нормы оплаты у неё пока нет: её ставит'
            . ' администратор группы на экране «Настройки → Группа».';
    }

    /**
     * Сохранить строку группы — тем же порядком, каким её и показали.
     */
    private function store(GroupRepository $groups): string
    {
        $was = trim((string) ($_POST['key_russian'] ?? ''));
        $now = [
            'Инструмент' => trim((string) ($_POST['russian'] ?? '')),
            'Instrument' => trim((string) ($_POST['latin'] ?? '')),
            'Ирм' => trim((string) ($_POST['irm'] ?? '')),
        ];

        if ($was === '' || $now['Инструмент'] === '' || $now['Instrument'] === '' || $now['Ирм'] === '') {
            return self::NEEDS_KEY;
        }

        // «Группы уже нет» и «имя занято» — разные беды, и слою их не различить: обе выглядят
        // как «не сохранилось». Поэтому старая строка спрашивается здесь, а не угадывается.
        if ($groups->byRussian($was) === null) {
            return self::GONE;
        }

        if (!$groups->save($was, $now)) {
            return self::TAKEN;
        }

        if ($now['Инструмент'] !== $was) {
            return 'Сохранено: группа «' . $was . '» стала «' . $now['Инструмент'] . '». Записи группы —'
                . ' музыканты, дни, архив и строки входа — переехали на новое имя вместе с ней'
                . ' (это сделано одной правкой, половинчатого переезда не бывает). Кто из группы'
                . ' работал в это время, войдёт заново: в его сессии осталось прежнее имя группы.';
        }

        return 'Сохранено: группа «' . $now['Инструмент'] . '».';
    }

    /**
     * Убрать группу.
     *
     * Отказ здесь — не беда, а защита: за группой стоят люди и дни работы, и убирают только пустую
     * группу. Отказ говорит и что случилось, и что с этим делать вместо удаления — ничего: группу
     * с записями не убирают (§9).
     */
    private function forget(GroupRepository $groups): string
    {
        $russian = trim((string) ($_POST['key_russian'] ?? ''));

        if ($russian === '' || $groups->byRussian($russian) === null) {
            return self::GONE;
        }

        if (!$groups->remove($russian)) {
            return self::NOT_REMOVED;
        }

        return 'Группа «' . $russian . '» убрана.';
    }

    /**
     * Отказ: страница словами v2, код 403.
     */
    private function forbidden(): void
    {
        $this->view->render('errors/403.php', ['user' => $this->view->shared('user')], 403);
    }

    /**
     * Ответ на действие — перенаправление (303): кнопка «обновить» не повторяет запись.
     */
    private static function redirect(string $address): void
    {
        header('Location: ' . url($address), true, 303);
    }
}
