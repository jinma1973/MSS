<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\Rights;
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
 * Экран «Музыканты»: список группы и карточка человека (§5 и §16, решения 83, 84, 86 и 87).
 *
 * Это первый административный экран и замена сразу трёх страниц v2: `edit_group.php` (в v2 падала
 * с `ArgumentCountError`), `set_pwd.php` (в ней был зашит один музыкант) и `setallpwds.php`
 * (печатала открытые пароли списком). Право у экрана — «Администрирование».
 *
 * **Группа — в адресе** (решение 83): `/settings/users` — своя группа, `/settings/users/{латиница}` —
 * названная, а карточка человека — `/settings/users/{латиница}/{фамилия}/{имя}`, где фамилия и имя
 * закодированы (`rawurlencode`, §13). Без группы в адресе берётся своя (`User::group()`), и это
 * не украшение: старые ссылки и закладки продолжают работать, а второе правило «группа из сессии»
 * не заводится — сессия о группе ничего не знает (§16). Латиницу в имя группы переводит шлюз,
 * он же кладёт готовое имя в общие значения вида, и здесь оно только читается: второго перевода
 * в приложении нет. Чужая группа открывается тому, у кого есть «АдминистрированиеЧужой»
 * (решение 84), — и открывается то же самое, только над другой группой: правила одни.
 *
 * **Старшие права — на карточке человека**, а не в строке списка (решения 84 и 86):
 * `Администрирование`, `Техобслуживание` и три «чужих» выдаёт один человек в системе — держатель
 * «Техобслуживания». В строке списка их нет ни полем, ни кнопкой; кто в группе ими владеет —
 * видно для сведения. Карточка читает ровно те пять колонок, которые показывает: иначе сохранение
 * карточки затирало бы то, чего она не показывала (решение 86). Снять «Техобслуживание» с себя
 * она не даёт — право будет некому вернуть.
 *
 * Что экран делает и чего не делает:
 *
 *   - заводит человека, правит его строку (ФИО, контакты, статус, флаги «Учёт», «Просмотр»,
 *     «Изменение») и убирает его из группы;
 *   - выдаёт пароль — **один раз и одному человеку**. Сам пароль уходит на страницу одноразовым
 *     словом в сессии (`Flash`) после перенаправления (303): в самом перенаправлении он бы не уехал,
 *     а в адресе остался бы в истории браузера. Ключ поиска (`ПарольПоиск`) не печатается вообще —
 *     для пароля из шести знаков он перебирается, и его место только в запросе (§10, решения 57 и 64);
 *   - **не трогает норму оплаты и имена группы**: норма — это `/settings/group`, три имени группы
 *     (включая латиницу в адресах) — `/settings/groups`.
 *
 * Ответ на любое действие — перенаправление на **тот же** адрес (Post/Redirect/Get, как у сохранения
 * дня): обновление страницы не должно повторять действие, а оно здесь пишущее. «Тот же» — значит
 * с той же группой: страница о чужой группе возвращается к чужой группе, а не к своей. Слово
 * о сделанном и выданный пароль уезжают одноразовым словом сессии.
 *
 * Разметки здесь нет — она в `views/settings/users.php` и `views/settings/card.php`, и собирают её
 * `screenData` и `cardData`: функции нарочно чистые (ни соединения, ни настроек внутри), чтобы
 * разметку можно было проверить без базы (`tests/Checks/UserAdminChecks`). Ни одного правила
 * в этом файле нет: правила записи — в `MusicianRepository` и `UserRepository`, разбор ввода — здесь,
 * но только чтобы отсечь заведомо пустое.
 */
final class SettingsUsersController
{
    /**
     * Адрес экрана: группы в нём нет — она приписывается, когда страница её называет (решение 83).
     */
    private const ADDRESS = '/settings/users';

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

    /**
     * Снятие «Техобслуживания» с себя: так право осталось бы не у кого (решение 86).
     *
     * Слово говорит и что делать вместо этого: попросить другого держателя. Второго выхода нет —
     * если бы право можно было снять себе самому, система осталась бы без того, кто выдаёт права,
     * и вернуть его было бы нечем: правкой базы, то есть тем же путём, каким заводили первого.
     */
    private const SELF_SERVICE = 'Не сохранено: снять «Техобслуживание» с себя нельзя — выдавать права'
        . ' станет некому. Попросите это сделать другого держателя «Техобслуживания».';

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
     * Список: GET /settings/users и GET /settings/users/{группа}.
     *
     * @param array<string, string> $params
     */
    public function index(array $params = []): void
    {
        $this->screen();
    }

    /**
     * Действие над строкой: POST /settings/users и POST /settings/users/{группа}. Адрес один,
     * действия различаются именем нажатой кнопки — отдельного адреса на каждую кнопку нет (§5).
     *
     * @param array<string, string> $params
     */
    public function action(array $params = []): void
    {
        $user = $this->viewer();

        if ($user === null) {
            $this->forbidden();

            return;
        }

        if (!Csrf::check($_POST['_csrf'] ?? null)) {
            // Запрос, который не признан своим, разбирать нельзя: ни одного значения из него
            // в форме не остаётся — ровно как у сохранения дня. Ответ — тот же экран с кодом 400.
            $this->screen([self::STALE_FORM], 400);

            return;
        }

        $group = $this->page();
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
        self::redirect($this->address());
    }

    /**
     * Карточка человека: GET /settings/users/{группа}/{фамилия}/{имя} (решения 83 и 86).
     *
     * @param array<string, string> $params
     */
    public function card(array $params): void
    {
        $this->cardScreen($params);
    }

    /**
     * Старшие права человека: POST /settings/users/{группа}/{фамилия}/{имя} (решения 84 и 86).
     *
     * Адрес тот же, что у карточки, и это единственное действие над ней в этом заходе: строка
     * списка правит «Просмотр», «Изменение» и «Учёт», а пять старших прав — здесь. Ключ человека
     * не спрятан в форме, а назван адресом: второго способа назвать человека не заводится,
     * и подменить его скрытым полем нечем.
     *
     * @param array<string, string> $params
     */
    public function rights(array $params): void
    {
        $user = $this->viewer();

        if ($user === null || !$user->can(Rights::SERVICE)) {
            // Старшие права выдаёт один человек в системе — держатель «Техобслуживания» (решения 84
            // и 86). Проверка стоит и здесь, а не только маршрутом: маршрут спрашивает
            // «Администрирование», а его держателю «Техобслуживания» мало — тут нужен он сам.
            $this->forbidden();

            return;
        }

        $group = $this->page();
        $surname = rawurldecode((string) ($params['surname'] ?? ''));
        $name = rawurldecode((string) ($params['name'] ?? ''));

        if ($surname === '' || $name === '') {
            // Ключ карточки пустым не бывает: такой адрес — просто незнакомый (§5).
            $this->notFound('');

            return;
        }

        if (!Csrf::check($_POST['_csrf'] ?? null)) {
            $this->cardScreen($params, [self::STALE_FORM], 400);

            return;
        }

        if ((string) ($_POST['action'] ?? '') !== 'rights') {
            Flash::put(self::NO_ACTION);
            self::redirect($this->cardAddress($surname, $name));

            return;
        }

        $rights = self::posted();

        if ($this->isSelf($user, $group, $surname, $name) && $rights[Rights::SERVICE] === 0) {
            // Показать карточку заново, а не то, что человек нажал: показать надо правду — право
            // у него есть, — и слово о том, почему нажатие не сработало (решение 86).
            $this->cardScreen($params, [self::SELF_SERVICE], 400);

            return;
        }

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);

        try {
            (new MusicianRepository($pdo))->saveRights($group, $surname, $name, $rights);
        } catch (PDOException $e) {
            error_log(sprintf('[suzm] запись прав: %s %s', $e->getCode(), $e->getMessage()));

            $this->cardScreen(
                $params,
                [(string) $e->getCode() === self::TRUNCATED ? self::TOO_LONG : self::REFUSED],
                500
            );

            return;
        }

        Flash::put('Права сохранены: ' . $surname . ' ' . $name . '.');
        self::redirect($this->cardAddress($surname, $name));
    }

    /**
     * Данные списка — то, что получает шаблон, и то, чем проверяется разметка.
     *
     * Функция чистая нарочно: ни соединения, ни настроек внутри, всё приходит аргументами. Иначе
     * разметку нельзя было бы проверить ни на выдуманных строках, ни без базы, а разметка здесь
     * решает не меньше запросов: именно она решает, какие галочки человек увидит и что ему сказано
     * про пароль.
     *
     * `address` — адрес этой самой страницы вместе с группой (решение 83). Он нужен шаблону дважды:
     * формы уходят по нему, иначе запись о чужой группе легла бы в свою, и по нему же собирается
     * адрес карточки человека. Отдельного «адреса для форм» не заводится: страница и есть то место,
     * куда её формы отвечают.
     *
     * `me` — кто смотрит страницу: по нему шаблон помечает свою строку и **не предлагает убрать
     * себя из группы**. Себя убрать — значит остаться без администрирования своей группы: право
     * читается из базы на каждом запросе (решение 67), и вернуть его будет некому. Это то же
     * правило, что и запрет снимать с себя «Техобслуживание» (§16): группу нельзя оставить
     * без хозяина по описке.
     *
     * @param list<array{Фамилия: string, Имя: string, Отчество: string, Статус: string, Учёт: int,
     *                   Email: string, Телефон: string, Просмотр: int, Изменение: int,
     *                   Администрирование: int, Техобслуживание: int, ПросмотрЧужой: int,
     *                   ИзменениеЧужой: int, АдминистрированиеЧужой: int, ПарольЗадан: bool}> $rows
     * @param list<string> $statuses
     * @param list<string> $errors
     * @param array{Фамилия: string, Имя: string} $me
     *
     * @return array{title: string, group: string, address: string, rows: list<array<string, mixed>>,
     *                statuses: list<string>, flash: string|null, errors: list<string>,
     *                me: array{Фамилия: string, Имя: string}}
     */
    public static function screenData(
        string $group,
        string $address,
        array $rows,
        array $statuses,
        ?string $flash,
        array $errors,
        array $me,
    ): array {
        return [
            'title' => 'Музыканты группы «' . $group . '»',
            'group' => $group,
            'address' => $address,
            'rows' => $rows,
            'statuses' => $statuses,
            'flash' => $flash,
            'errors' => $errors,
            'me' => $me,
        ];
    }

    /**
     * Данные карточки человека (решения 84 и 86).
     *
     * Группа здесь — русское имя той группы, о которой страница: по ней форма отвечает не в свою
     * группу, а в названную (решение 83). `person` — строка человека целиком, как её прочитал
     * `MusicianRepository::card()`: карточка показывает и то, что не правит, — статус, «Учёт»,
     * «Просмотр» и «Изменение», — иначе правящий старшие права не видел бы, кого он ими наделяет.
     *
     * `canIssue` — держатель ли смотрящий «Техобслуживания»: он один правит пять старших прав
     * (решения 84 и 86). Остальным они видны словами: кто в группе администратор — знать надо.
     * `self` — своя ли это карточка: с себя «Техобслуживание» не снимается, и об этом сказано
     * на месте галочки, а не после нажатия.
     *
     * Два адреса, а не один, и оба нужны: `address` — адрес самой карточки, туда уходит форма; он же
     * остаётся в строке браузера после сохранения. `listAddress` — адрес списка вместе с группой:
     * по нему человек возвращается к списку, и возвращается в ту же группу (решение 83). Вычитать
     * список из адреса карточки разметке нечем: она не знает, сколько сегментов у ключа.
     *
     * @param array{Фамилия: string, Имя: string, Отчество: string, Статус: string, Учёт: int,
     *              Email: string, Телефон: string, Просмотр: int, Изменение: int,
     *              Администрирование: int, Техобслуживание: int, ПросмотрЧужой: int,
     *              ИзменениеЧужой: int, АдминистрированиеЧужой: int, ПарольЗадан: bool} $person
     * @param list<string> $errors
     *
     * @return array{title: string, group: string, person: array<string, mixed>, listAddress: string,
     *                address: string, canIssue: bool, self: bool, flash: string|null,
     *                errors: list<string>}
     */
    public static function cardData(
        string $group,
        array $person,
        string $listAddress,
        string $address,
        bool $canIssue,
        bool $self,
        ?string $flash,
        array $errors,
    ): array {
        return [
            'title' => 'Права: ' . $person['Фамилия'] . ' ' . $person['Имя'],
            'group' => $group,
            'person' => $person,
            'listAddress' => $listAddress,
            'address' => $address,
            'canIssue' => $canIssue,
            'self' => $self,
            'flash' => $flash,
            'errors' => $errors,
        ];
    }

    /**
     * Пять старших прав из формы — и ни одного поля кроме: что показано, то и читается (решение 86).
     *
     * Имена полей — те же слова, что и колонки, и берутся они из `Rights`: второй такой список
     * в приложении разошёлся бы с первым молча.
     *
     * @return array{Администрирование: int, Техобслуживание: int, ПросмотрЧужой: int,
     *               ИзменениеЧужой: int, АдминистрированиеЧужой: int}
     */
    private static function posted(): array
    {
        return [
            Rights::ADMIN => isset($_POST['admin']) ? 1 : 0,
            Rights::SERVICE => isset($_POST['service']) ? 1 : 0,
            Rights::VIEW_OTHER => isset($_POST['view_other']) ? 1 : 0,
            Rights::EDIT_OTHER => isset($_POST['edit_other']) ? 1 : 0,
            Rights::ADMIN_OTHER => isset($_POST['admin_other']) ? 1 : 0,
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
     * Список целиком: строки группы со страницы, статусы, слово о прошлом действии и точка,
     * которой всё это собирается вместе.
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

        $group = $this->page();
        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $musicians = new MusicianRepository($pdo);

        $this->view->render('settings/users.php', self::screenData(
            $group,
            $this->address(),
            $musicians->forAdmin($group),
            $musicians->statuses(),
            Flash::take(),
            $errors,
            ['Фамилия' => $user->surname(), 'Имя' => $user->name()],
        ), $status);
    }

    /**
     * Карточка человека целиком: строка человека, слово о прошлом действии и права самого смотрящего.
     *
     * Человека может уже не быть — тогда 404, как у всякого незнакомого адреса (§5): ключ карточки
     * в адресе, поэтому адрес переживает человека, и молчаливая пустая страница тут была бы хуже
     * честного «не найдено».
     *
     * @param array<string, string> $params
     * @param list<string>          $errors
     */
    private function cardScreen(array $params, array $errors = [], int $status = 200): void
    {
        $user = $this->viewer();

        if ($user === null) {
            $this->forbidden();

            return;
        }

        $group = $this->page();
        $surname = rawurldecode((string) ($params['surname'] ?? ''));
        $name = rawurldecode((string) ($params['name'] ?? ''));

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $person = (new MusicianRepository($pdo))->card($group, $surname, $name);

        if ($person === null) {
            $this->notFound($this->cardAddress($surname, $name));

            return;
        }

        $this->view->render('settings/card.php', self::cardData(
            $group,
            $person,
            $this->address(),
            $this->cardAddress($surname, $name),
            $user->can(Rights::SERVICE),
            $this->isSelf($user, $group, $surname, $name),
            Flash::take(),
            $errors,
        ), $status);
    }

    /**
     * Кто смотрит страницу, или `null`, если вход не спрашивали.
     *
     * Пусто бывает только там, где контроллер звали без шлюза (прогон, выдуманные случаи): у самого
     * экрана право «Администрирование» стоит маршрутом, и без вошедшего сюда не попадают.
     */
    private function viewer(): ?User
    {
        $user = $this->view->shared('user');

        return $user instanceof User ? $user : null;
    }

    /**
     * Группа страницы — русское имя: из адреса, а если адрес её не назвал — своя (решение 83).
     *
     * Переводит латиницу в имя группы шлюз, и он же кладёт готовое имя в общие значения вида:
     * второго перевода в приложении нет. Здесь оно только читается — и читается вместо
     * `User::group()`, потому что страница может говорить и о чужой группе.
     */
    private function page(): string
    {
        $group = $this->view->shared('pageGroup');

        if (is_string($group) && $group !== '') {
            return $group;
        }

        return (string) ($this->viewer()?->group() ?? '');
    }

    /**
     * Адрес этой страницы: тот же, каким он пришёл, — с группой, если она в адресе была (решение 83).
     *
     * Туда же уходят её формы и туда же она возвращается после действия: иначе запись о чужой
     * группе легла бы в свою, а страница о чужой группе отвечала бы как страница о своей.
     */
    private function address(): string
    {
        $latin = $this->view->shared('pageLatin');

        return is_string($latin) && $latin !== ''
            ? self::ADDRESS . '/' . rawurlencode($latin)
            : self::ADDRESS;
    }

    /**
     * Адрес карточки человека: адрес страницы плюс ключ — фамилия и имя в кодировке (§13).
     */
    private function cardAddress(string $surname, string $name): string
    {
        return $this->address() . '/' . rawurlencode($surname) . '/' . rawurlencode($name);
    }

    /**
     * Своя ли это карточка: у человека один ключ — фамилия, имя и группа.
     */
    private function isSelf(User $user, string $group, string $surname, string $name): bool
    {
        return $user->surname() === $surname
            && $user->name() === $name
            && $user->group() === $group;
    }

    /**
     * Человека нет: 404 словами раскладки — второй такой страницы в приложении не заводится.
     */
    private function notFound(string $address): void
    {
        $this->view->render('errors/404.php', [
            'title' => 'Человек не найден',
            'path' => $address,
        ], 404);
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
