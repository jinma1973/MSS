<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\User;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\MusicianRepository;
use App\Infrastructure\Database\SqlLog;
use App\Infrastructure\Database\UserRepository;
use App\Support\Config\Config;
use App\Support\Security\Csrf;
use App\Support\Security\PasswordHash;
use App\Support\Session\Flash;
use App\Support\View\View;
use PDO;
use PDOException;

/**
 * Экран «Музыканты группы»: /settings/users (architecture.md §5 и §16).
 *
 * Это первый административный экран и замена сразу трёх страниц v2: `edit_group.php` (в v2 падала
 * с `ArgumentCountError`), `set_pwd.php` (в ней был зашит один музыкант) и `setallpwds.php`
 * (печатала открытые пароли списком). Право у экрана — «Администрирование», и оно право **своей**
 * группы: администратор альтов в виолончелях никто. Поэтому группу экран не спрашивает ни в адресе,
 * ни в поле формы — она берётся у вошедшего (`User::group()`). Подменить её нечем: в чужую группу
 * этот экран попасть не может, даже если подставить что-то в запрос.
 *
 * Что экран делает и чего не делает:
 *
 *   - заводит человека, правит его строку (ФИО, контакты, статус, флаги) и убирает его из группы;
 *   - выдаёт пароль — **один раз и одному человеку**. Сам пароль уходит на страницу одноразовым
 *     словом в сессии (`Flash`) после перенаправления (303): в самом перенаправлении он бы не уехал,
 *     а в адресе остался бы в истории браузера. Ключ поиска (`ПарольПоиск`) не печатается вообще —
 *     для пароля из шести знаков он перебирается, и его место только в запросе (§10, решения 57 и 64);
 *   - **не выдаёт «Администрирование» и «Техобслуживание»**: этих прав нет ни в одной форме, а запись
 *     их не делает и `MusicianRepository` (§16). Иначе администратор группы передал бы группу кому
 *     угодно. Кто в группе ими владеет — на экране видно, но только для сведения;
 *   - **не трогает норму оплаты и имена группы**: норма — это `/settings/group`, три имени группы
 *     (включая латиницу в адресах) — `/settings/groups`, и оба экрана идут следующим шагом этапа.
 *
 * Ответ на любое действие — перенаправление на тот же экран (Post/Redirect/Get, как у сохранения
 * дня): обновление страницы не должно повторять действие, а оно здесь пишущее. Слово о сделанном
 * и выданный пароль уезжают одноразовым словом сессии.
 *
 * Разметки здесь нет — она в `views/settings/users.php`, и собирает её `screenData`: функция
 * нарочно чистая (ни соединения, ни настроек внутри), чтобы разметку можно было проверить без базы
 * (`tests/Checks/UserAdminChecks`). Ни одного правила в этом файле нет: правила записи — в
 * `MusicianRepository` и `UserRepository`, разбор ввода — здесь, но только чтобы отсечь заведомо
 * пустое.
 */
final class SettingsUsersController
{
    /**
     * Сколько раз пробовать выдать пароль, если ключ поиска занят: столько же, сколько в консольном
     * `tools/password.php` (решение 64). Пароль придумывает программа, переспросить некого — «не
     * повезло» здесь быть не должно. Пять раз — потому что и одного хватает всегда, а пятый нужен
     * ровно затем, чтобы отказ был не молчанием, а словом.
     */
    private const ATTEMPTS = 5;

    /** Форма пришла не с этой страницы или устарела: разбирать её нельзя (§10). */
    private const STALE_FORM = 'Форма устарела: страница открывалась заново, действие не выполнено. Повторите его.';

    /** Действие не названо или названо незнакомым словом. */
    private const NO_ACTION = 'Ничего не сделано: непонятное действие.';

    /** Заведение человека без имени: ключ карточки — фамилия, имя и группа. */
    private const NEEDS_NAME = 'Не добавлено: нужны и фамилия, и имя.';

    /** Правка строки, у которой не осталось имени: ключ карточки пустым не бывает. */
    private const NEEDS_KEY = 'Не сохранено: у человека должны остаться и фамилия, и имя.';

    /** Статуса, которого нет в списке, быть не может: список приходит из таблицы «Статусы». */
    private const NO_STATUS = 'Не сохранено: такого статуса нет в списке. Обновите страницу и повторите.';

    private const TAKEN_NAME = 'Не сохранено: человек с такой фамилией и именем в этой группе уже есть.';

    private const NOT_ADDED = 'Не добавлено: человек с такой фамилией и именем в этой группе уже есть.';

    private const NOT_REMOVED = 'Не убрано: за человеком есть записи — дни работы или корректировки,'
        . ' и база его не удаляет. Такому человеку снимают флаг «Учёт»: он остаётся в списке,'
        . ' но в среднем не считается.';

    /** Человека, которого назвали, в группе уже нет: страница устарела. */
    private const GONE = 'Ничего не сделано: человека с таким именем в группе уже нет. Обновите страницу.';

    private const NO_PASSWORD = 'Пароль не выдан: запись не прошла. Попробуйте ещё раз.';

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
     * Экран: GET /settings/users.
     */
    public function index(): void
    {
        $this->screen();
    }

    /**
     * Действие: POST /settings/users. Адрес один, действия различаются именем нажатой кнопки —
     * отдельного адреса на каждую кнопку не заводится (§5).
     */
    public function action(): void
    {
        $user = $this->viewer();

        if ($user === null) {
            $this->forbidden();

            return;
        }

        if (!Csrf::check($_POST['_csrf'] ?? null)) {
            // Запрос, который не признан своим, разбирать нельзя: ни одного значения из него
            // в форме не остаётся — ровно как у сохранения дня.
            $this->screen([self::STALE_FORM], 400);

            return;
        }

        $group = $user->group();
        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $musicians = new MusicianRepository($pdo);

        try {
            $word = match ((string) ($_POST['action'] ?? '')) {
                'add' => $this->add($musicians, $group),
                'save' => $this->store($musicians, $group),
                'remove' => $this->forget($musicians, $group),
                'password' => $this->password($pdo, $group),
                default => self::NO_ACTION,
            };
        } catch (PDOException $e) {
            // Наружу — слово, в журнал — подробность: пути и имена таблиц человеку не показываем.
            error_log(sprintf('[suzm] запись в «Музыканты»: %s %s', $e->getCode(), $e->getMessage()));

            $word = (string) $e->getCode() === self::TRUNCATED ? self::TOO_LONG : self::REFUSED;
        }

        Flash::put($word);
        self::redirect('/settings/users');
    }

    /**
     * Данные экрана — то, что получает шаблон, и то, чем проверяется разметка.
     *
     * Функция чистая нарочно: ни соединения, ни настроек внутри, всё приходит аргументами. Иначе
     * разметку нельзя было бы проверить ни на выдуманных строках, ни без базы, а разметка здесь
     * решает не меньше запросов: именно она решает, какие галочки человек увидит и что ему сказано
     * про пароль.
     *
     * `me` — кто смотрит страницу: по нему шаблон помечает свою строку и **не предлагает убрать
     * себя из группы**. Себя убрать — значит остаться без администрирования своей группы: право
     * читается из базы на каждом запросе (решение 67), и вернуть его будет некому. Это то же
     * правило, что и запрет выдавать «Администрирование» (§16): группу нельзя оставить без хозяина
     * по описке.
     *
     * @param list<array{Фамилия: string, Имя: string, Отчество: string, Статус: string, Учёт: int,
     *                   Email: string, Телефон: string, Просмотр: int, Изменение: int,
     *                   Администрирование: int, Техобслуживание: int, ПарольЗадан: bool}> $rows
     * @param list<string> $statuses
     * @param list<string> $errors
     * @param array{Фамилия: string, Имя: string} $me
     *
     * @return array{title: string, group: string, rows: list<array<string, mixed>>, statuses: list<string>,
     *                flash: string|null, errors: list<string>, me: array{Фамилия: string, Имя: string}}
     */
    public static function screenData(
        string $group,
        array $rows,
        array $statuses,
        ?string $flash,
        array $errors,
        array $me,
    ): array {
        return [
            'title' => 'Музыканты группы «' . $group . '»',
            'group' => $group,
            'rows' => $rows,
            'statuses' => $statuses,
            'flash' => $flash,
            'errors' => $errors,
            'me' => $me,
        ];
    }

    /**
     * Завести человека в группе.
     */
    private function add(MusicianRepository $musicians, string $group): string
    {
        $surname = trim((string) ($_POST['add_surname'] ?? ''));
        $name = trim((string) ($_POST['add_name'] ?? ''));

        if ($surname === '' || $name === '') {
            return self::NEEDS_NAME;
        }

        if (!$musicians->add($group, $surname, $name)) {
            return self::NOT_ADDED;
        }

        // Про выданный «Просмотр» сказано не для красоты: человек без единого права не увидит
        // ничего, и администратор должен знать, что это уже сделано за него.
        return 'В группу добавлен ' . $surname . ' ' . $name
            . '. Право «Просмотр» у него уже есть, «Изменение» и «Учёт» — галочками ниже.';
    }

    /**
     * Сохранить строку человека целиком — тем же порядком, каким её и показали.
     */
    private function store(MusicianRepository $musicians, string $group): string
    {
        $surname = trim((string) ($_POST['key_surname'] ?? ''));
        $name = trim((string) ($_POST['key_name'] ?? ''));

        $row = [
            'Фамилия' => trim((string) ($_POST['surname'] ?? '')),
            'Имя' => trim((string) ($_POST['name'] ?? '')),
            'Отчество' => trim((string) ($_POST['patronymic'] ?? '')),
            'Статус' => (string) ($_POST['status'] ?? ''),
            'Учёт' => isset($_POST['account']) ? 1 : 0,
            'Email' => trim((string) ($_POST['email'] ?? '')),
            'Телефон' => trim((string) ($_POST['phone'] ?? '')),
            'Просмотр' => isset($_POST['view']) ? 1 : 0,
            'Изменение' => isset($_POST['edit']) ? 1 : 0,
        ];

        if ($surname === '' || $row['Фамилия'] === '' || $row['Имя'] === '') {
            return self::NEEDS_KEY;
        }

        // Статус сверяется со списком из базы: в форме он выбирается, но форма серверу не указ.
        if (!in_array($row['Статус'], $musicians->statuses(), true)) {
            return self::NO_STATUS;
        }

        if (!$musicians->save($group, $surname, $name, $row)) {
            return self::TAKEN_NAME;
        }

        return 'Сохранено: ' . $row['Фамилия'] . ' ' . $row['Имя'] . '.';
    }

    /**
     * Убрать человека из группы.
     *
     * Отказ здесь — не беда, а защита: за человеком могут стоять дни работы (`ON DELETE RESTRICT`,
     * §9), и тогда его не удаляют, а снимают ему флаг «Учёт».
     */
    private function forget(MusicianRepository $musicians, string $group): string
    {
        $surname = trim((string) ($_POST['key_surname'] ?? ''));
        $name = trim((string) ($_POST['key_name'] ?? ''));

        if ($surname === '' || $name === '') {
            return self::GONE;
        }

        if (!$musicians->remove($group, $surname, $name)) {
            return self::NOT_REMOVED;
        }

        return 'Из группы убран ' . $surname . ' ' . $name . '.';
    }

    /**
     * Выдать пароль — и напечатать его один раз.
     *
     * Запись делает `UserRepository::refresh`: он один знает и bcrypt, и ключ поиска, и отказ
     * «такой пароль занят». Здесь только выбор пароля и слово о нём. Ключ поиска не печатается:
     * для пароля из шести знаков он перебирается, и его место только в запросе (§10).
     */
    private function password(PDO $pdo, string $group): string
    {
        $surname = trim((string) ($_POST['key_surname'] ?? ''));
        $name = trim((string) ($_POST['key_name'] ?? ''));

        $users = new UserRepository(
            $pdo,
            (string) $this->config->get('auth.lookup_secret', ''),
            (int) $this->config->get('auth.password_cost', 10),
        );

        $user = $users->byName($surname, $name, $group);

        if ($user === null) {
            return self::GONE;
        }

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $candidate = PasswordHash::issue();

            if ($users->refresh($user, $candidate)) {
                return 'Пароль выдан — ' . $surname . ' ' . $name . ': ' . $candidate
                    . '. Запишите его и передайте человеку: второй раз он не показывается,'
                    . ' в базе лежит только bcrypt.';
            }
        }

        return self::NO_PASSWORD;
    }

    /**
     * Экран целиком: строки своей группы, статусы, слово о прошлом действии и точка, которой всё
     * это собирается вместе.
     *
     * @param list<string> $errors
     */
    private function screen(array $errors = [], int $status = 200): void
    {
        $user = $this->viewer();

        if ($user === null) {
            $this->forbidden();

            return;
        }

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $musicians = new MusicianRepository($pdo);

        $this->view->render('settings/users.php', self::screenData(
            $user->group(),
            $musicians->forAdmin($user->group()),
            $musicians->statuses(),
            Flash::take(),
            $errors,
            ['Фамилия' => $user->surname(), 'Имя' => $user->name()],
        ) + ['csrf' => Csrf::token()], $status);
    }

    /**
     * Кто смотрит страницу, или `null`, если вход не спрашивали.
     *
     * Пусто бывает только там, где контроллер звали без шлюза (прогон, выдуманные случаи): у самого
     * экрана право «Администрирование» стоит маршрутом, и без вошедшего сюда не попадают. Группа
     * берётся отсюда же — из вошедшего, а не из запроса, и это и есть правило «только своя группа».
     */
    private function viewer(): ?User
    {
        $user = $this->view->shared('user');

        return $user instanceof User ? $user : null;
    }

    /**
     * Отказ словами v2 — тот же шаблон, что у шлюза: второй такой страницы в приложении не заводится.
     */
    private function forbidden(): void
    {
        $this->view->render('errors/403.php', ['title' => 'Доступ запрещён'], 403);
    }

    /**
     * Ответ на действие — перенаправление: обновление страницы не повторяет запись (§5).
     */
    private static function redirect(string $address): void
    {
        header('Location: ' . url($address), true, 303);
    }
}
