<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\Rights;
use App\Domain\Auth\User;
use App\Domain\Group\GroupNorm;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MusicianRepository;
use App\Infrastructure\Database\SettingsRepository;
use App\Infrastructure\Database\SqlLog;
use App\Infrastructure\Database\UserRepository;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\Security\Csrf;
use App\Support\Security\PasswordHash;
use App\Support\Session\Flash;
use App\Support\View\Format;
use App\Support\View\View;
use PDO;
use PDOException;

/**
 * Экран «Музыканты»: список группы, норма оплаты и карточка человека
 * (§5 и §16, решения 83, 84, 86, 87, 110 и 128).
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
 * видно словами, и столбец «Техобсл.» показывает его только тому, кто этими правами распоряжается
 * (решение 128). Карточка читает ровно те пять колонок, которые показывает: иначе сохранение
 * карточки затирало бы то, чего она не показывала (решение 86). Снять «Техобслуживание» с себя
 * она не даёт — право будет некому вернуть.
 *
 * Что экран делает и чего не делает:
 *
 *   - заводит человека, правит его строку (фамилия, имя, «Учёт», «Просмотр», «Изменение»)
 *     и убирает его из группы;
 *   - выдаёт пароль — **один раз и одному человеку**. Сам пароль уходит на страницу одноразовым
 *     словом в сессии (`Flash`) после перенаправления (303): в самом перенаправлении он бы не уехал,
 *     а в адресе остался бы в истории браузера. Ключ поиска (`ПарольПоиск`) не печатается вообще —
 *     для пароля из шести знаков он перебирается, и его место только в запросе (§10, решения 57 и 64);
 *   - **правит норму оплаты группы — внизу страницы** (решение 110). Норма — деньги группы,
 *     а эта страница и есть страница группы, поэтому раздел переехал сюда с отдельного экрана
 *     «Моя группа», которого больше нет: два экрана об одной группе различались одним полем.
 *     Пишется норма по-прежнему отдельным действием (`GroupRepository::saveNorm`, решение 71),
 *     поэтому описка в норме не переименует группу;
 *   - **не трогает трёх имён группы**: русское имя, латиница и «Ирм» правятся на экране «Группы»,
 *     и правит их «Техобслуживание» (решение 76).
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
     * В поле нормы не число: ставка за час — целое число рублей.
     *
     * Дроби сказано «нет» прямо: до решения 122 «450,50» понималось как 450,5 и нормой быть могло,
     * а теперь это ошибка и о ней надо сказать словом — человек, привыкший писать норму с копейками,
     * иначе решит, что поле сломалось.
     */
    private const NOT_A_NUMBER = 'Не сохранено: норма оплаты — целое число рублей за час, например 450.';

    /**
     * Число в поле есть, но нормой быть не может: ноль, отрицательное или не меньше предела.
     *
     * Слово — не константа, а дело метода: предел — настройка «Предел денег в поле» (§16, решение
     * 122), и называть его надо тем числом, какое стоит в настройке. Повторять его здесь значило бы
     * завести второе место для того же числа — и разойтись с ним в день первой правки.
     *
     * Слово говорит и то, как поступить вместо нуля: пустое поле. Молчаливая замена нуля
     * на «нормы нет» была бы хуже ошибки — человек не узнал бы, что его ввод понят иначе.
     */
    private static function outOfRange(int $moneyLimit): string
    {
        return 'Не сохранено: норма оплаты — целое число рублей за час, больше нуля и меньше '
            . $moneyLimit . '. Чтобы у группы не было нормы, оставьте поле пустым.';
    }

    /** Группы, о которой страница, в базе уже нет: её переименовали или убрали — страница устарела. */
    private const GROUP_GONE = 'Ничего не сделано: такой группы уже нет. Обновите страницу.';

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
     * Действия экрана: POST /settings/users и POST /settings/users/{группа}. Адрес один, а дел
     * у него четыре — завести человека, убрать его, выдать пароль и записать норму оплаты группы
     * (решение 110), — и различаются они именем нажатой кнопки: отдельного адреса на каждую
     * кнопку нет (§5).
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
        $groups = new GroupRepository($pdo);
        // Предел денег — тот же, что у формы дня (решение 122): норму группы и оплату строки
        // проверяет одно число из одной настройки.
        $moneyLimit = $this->moneyLimit($pdo);

        if ((string) ($_POST['action'] ?? '') === 'password') {
            // Пароль — единственное действие списка, которое может не дойти до слова: у кого пароль
            // уже есть, тот сначала получает вопрос и кнопку подтверждения (решение 89).
            $this->passwordAction($pdo, $musicians, $group);

            return;
        }

        try {
            $word = match ((string) ($_POST['action'] ?? '')) {
                'add' => $this->add($musicians, $group),
                'remove' => $this->forget($musicians, $group),
                'norm' => $this->storeNorm($groups, $group, $moneyLimit),
                default => self::NO_ACTION,
            };
        } catch (PDOException $e) {
            // Наружу — слово, в журнал — подробность: пути и имена таблиц человеку не показываем.
            error_log(sprintf('[suzm] запись со страницы группы: %s %s', $e->getCode(), $e->getMessage()));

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
     * Действия карточки: POST /settings/users/{группа}/{фамилия}/{имя} (решения 86, 88 и 91).
     *
     * Адрес один, а дел у него два, и различаются они именем нажатой кнопки — как у списка (§5):
     * «Сохранить» правит то, что видит администратор группы, — ФИО, контакты, «Учёт» и два младших
     * права; «Сохранить права» пишет пять старших, и это дело одного человека в системе. Двух
     * адресов не заводится: карточка и есть то место, куда отвечают её формы.
     *
     * Ключ человека не спрятан в форме, а назван адресом: второго способа назвать человека нет,
     * и подменить его скрытым полем нечем.
     *
     * @param array<string, string> $params
     */
    public function cardAction(array $params): void
    {
        $user = $this->viewer();

        if ($user === null) {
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

        if ((string) ($_POST['action'] ?? '') === 'card') {
            // Правку карточки делает администратор группы: маршрут спрашивает «Администрирование»,
            // и этого довольно — старших прав эта форма не показывает и не читает (решение 86).
            $this->saveCard($params, $user, $group, $surname, $name);

            return;
        }

        if ((string) ($_POST['action'] ?? '') !== 'rights') {
            Flash::put(self::NO_ACTION);
            self::redirect($this->cardAddress($surname, $name));

            return;
        }

        if (!$user->can(Rights::SERVICE)) {
            // Старшие права выдаёт один человек в системе — держатель «Техобслуживания» (решения 84
            // и 86). Проверка стоит и здесь, а не только маршрутом: маршрут спрашивает
            // «Администрирование», а его держателю «Техобслуживания» мало — тут нужен он сам.
            $this->forbidden();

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
     * `ask` — человек, у которого пароль уже есть и которого экран переспрашивает: список,
     * нарисованный с ним, показывает в его строке слово «пароль уже задан» и две кнопки вместо одной
     * (решение 89). Пустой `ask` — обычный список; так же выглядит список и после выдачи.
     *
     * `norm` — норма оплаты группы, о которой страница: раздел нормы стоит внизу этой же страницы
     * (решение 110). Число одно, а уезжает в шаблон в двух видах, как у всякой нормы: `norm` —
     * для поля ввода (точкой, как её принимает браузер), `normValue` — для чтения словами
     * (`Format::rate`: запятой и со знаком рубля). Поле правят, а строку «Сейчас» читают. `null` —
     * это «нормы нет», и это не ноль: ноль в норме запрещён вовсе (решение 81).
     *
     * @param list<array{Фамилия: string, Имя: string, Отчество: string, Статус: string, Учёт: int,
     *                   Email: string, Телефон: string, Просмотр: int, Изменение: int,
     *                   Администрирование: int, Техобслуживание: int, ПросмотрЧужой: int,
     *                   ИзменениеЧужой: int, АдминистрированиеЧужой: int, ПарольЗадан: bool}> $rows
     * @param float|null $norm норма группы, или null — «нормы нет»
     * @param int $moneyLimit предел денег из настроек (§16, решение 122): им ограничена норма
     * @param list<string> $errors
     * @param array{Фамилия: string, Имя: string} $me
     * @param array{Фамилия: string, Имя: string}|null $ask
     * @param bool $canIssue держатель ли смотрящий «Техобслуживания»: столбец «Техобсл.» видит
     *     только он (решение 128)
     *
     * @return array{title: string, group: string, address: string, rows: list<array<string, mixed>>,
     *                norm: string, normValue: float|null, moneyLimit: int, flash: string|null,
     *                errors: list<string>,
     *                me: array{Фамилия: string, Имя: string},
     *                canIssue: bool,
     *                ask: array{Фамилия: string, Имя: string}|null}
     */
    public static function screenData(
        string $group,
        string $address,
        array $rows,
        ?float $norm,
        int $moneyLimit,
        ?string $flash,
        array $errors,
        array $me,
        bool $canIssue,
        ?array $ask = null,
    ): array {
        return [
            'title' => 'Музыканты группы «' . $group . '»',
            'group' => $group,
            'address' => $address,
            'rows' => $rows,
            'norm' => GroupNorm::machine($norm),
            'normValue' => $norm,
            // Предел нормы печатает шаблон, а не приписывает числом: второе место для того же
            // числа разошлось бы с настройкой (решение 122).
            'moneyLimit' => $moneyLimit,
            'flash' => $flash,
            'errors' => $errors,
            'me' => $me,
            // Права смотрящего едут в разметку готовым словом: шаблон о правах не спрашивает (§16),
            // а список различается только одним столбцом — «Техобсл.» (решение 128).
            'canIssue' => $canIssue,
            'ask' => $ask,
        ];
    }

    /**
     * Данные карточки человека (решения 84 и 86).
     *
     * Группа здесь — русское имя той группы, о которой страница: по ней формы отвечают не в свою
     * группу, а в названную (решение 83). `person` — строка человека целиком, как её прочитал
     * `MusicianRepository::card()`: карточка правит ФИО, «Учёт» и два младших права (решение 128),
     * а читается из неё шире, чем правится: отчества, почты, телефона и статуса на карточке
     * больше нет ни полем, ни словом (решения 91 и 128).
     *
     * `canIssue` — держатель ли смотрящий «Техобслуживания»: он один правит пять старших прав
     * (решения 84 и 86) и он один видит их раздел — остальным он не рисуется вовсе (решение 128).
     * `self` — своя ли это карточка: с себя «Техобслуживание» не снимается, и об этом сказано
     * на месте галочки, а не после нажатия; фамилию и имя себе тоже не меняют.
     *
     * Два адреса, а не один, и оба нужны: `address` — адрес самой карточки, туда уходят её формы;
     * он же остаётся в строке браузера после сохранения. `listAddress` — адрес списка вместе с группой:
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
            'title' => 'Человек: ' . $person['Фамилия'] . ' ' . $person['Имя'],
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
     * Записать норму оплаты группы — то же, что делал экран «Моя группа» (решение 110).
     *
     * Разбор поля — не здесь, а в `GroupNorm`: правило одно на форму и на случай в прогоне,
     * и второй его копии в контроллере нет. Здесь только слова о том, что из этого вышло.
     *
     * Группа — та, о которой страница, а не своя: форма уходит по адресу страницы, поэтому норма
     * о чужой группе не ляжет в свою (решение 83). Пишется она отдельным действием, и это не
     * придирка: `GroupRepository::saveNorm` трогает одну колонку, и описка в норме группу
     * не переименует (решение 71).
     *
     * Предел приходит значением, а не берётся здесь из настроек: разбор и проверка — одно правило
     * с оплатой дня и нормой дня (решения 122), и все три поля должны проверяться одним числом.
     */
    private function storeNorm(GroupRepository $groups, string $group, int $moneyLimit): string
    {
        $text = trim((string) ($_POST['norm'] ?? ''));
        $norm = null;

        if (!GroupNorm::isEmpty($text)) {
            $number = GroupNorm::number($text);

            if ($number === null) {
                return self::NOT_A_NUMBER;
            }

            if (!GroupNorm::allowed($number, $moneyLimit)) {
                return self::outOfRange($moneyLimit);
            }

            $norm = $number;
        }

        if (!$groups->saveNorm($group, $norm)) {
            return self::GROUP_GONE;
        }

        if ($norm === null) {
            return 'Норма оплаты группы «' . $group . '» снята: у группы её больше нет. Дни, у которых'
                . ' есть своя норма, это не меняет — их считает она.';
        }

        return 'Норма оплаты группы «' . $group . '» — ' . Format::rate($norm) . ' ₽/час. Так считаются'
            . ' дни без своей нормы; уже записанные дни со своей нормой она не пересчитывает.';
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
        // ничего, и администратор должен знать, что это уже сделано за него. Дальше — два места,
        // а не одно: пароль выдаётся из строки списка, всё остальное правится на карточке.
        return 'В группу добавлен ' . $surname . ' ' . $name
            . '. Право «Просмотр» у него уже есть. Пароля нет — выдайте кнопкой «Выдать пароль»,'
            . ' а права и контакты — на карточке «Изменить».';
    }

    /**
     * Сохранить карточку человека: ФИО, «Учёт» и два младших права (решения 88, 91 и 128).
     *
     * Статуса здесь нет вовсе — его пишет запись дня в «Занятость», а `DayWriter::updateCards()`
     * переносит последним шагом (решение 91). Одно исключение держит сам запрос: снятие с учёта
     * ставит «ОК» (решение 92), и это дело `MusicianRepository::save()`.
     *
     * Отчества, почты и телефона здесь нет по той же причине (решение 128): полей этих на карточке
     * больше не показывается, а читать поле, которого не показываешь, значило бы записать в него
     * пустое место с первого же сохранения. `MusicianRepository::save()` этих колонок не пишет
     * вовсе — ни в `SET`, ни в доводах: правило стоит в самом запросе, как и с правами (§16).
     *
     * Себе фамилию и имя не меняют (решение 88): личность в сессии — старые имя и фамилия, и шлюз
     * искал бы человека, которого в базе уже нет. Поля этих двух в своей карточке нет, но сервер
     * не полагается на то, чего нет в форме: он подставляет ключ, по которому карточка открыта.
     *
     * @param array<string, string> $params
     */
    private function saveCard(array $params, User $user, string $group, string $surname, string $name): void
    {
        $self = $this->isSelf($user, $group, $surname, $name);

        $row = [
            'Фамилия' => $self ? $surname : trim((string) ($_POST['surname'] ?? '')),
            'Имя' => $self ? $name : trim((string) ($_POST['name'] ?? '')),
            'Учёт' => isset($_POST['account']) ? 1 : 0,
            'Просмотр' => isset($_POST['view']) ? 1 : 0,
            'Изменение' => isset($_POST['edit']) ? 1 : 0,
        ];

        if ($row['Фамилия'] === '' || $row['Имя'] === '') {
            // Ключ карточки пустым не бывает: без него человека не найти.
            $this->cardScreen($params, [self::NEEDS_KEY], 400);

            return;
        }

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);

        try {
            $saved = (new MusicianRepository($pdo))->save($group, $surname, $name, $row);
        } catch (PDOException $e) {
            error_log(sprintf('[suzm] запись в «Музыканты»: %s %s', $e->getCode(), $e->getMessage()));

            $this->cardScreen(
                $params,
                [(string) $e->getCode() === self::TRUNCATED ? self::TOO_LONG : self::REFUSED],
                500
            );

            return;
        }

        if (!$saved) {
            $this->cardScreen($params, [self::TAKEN_NAME], 400);

            return;
        }

        Flash::put('Сохранено: ' . $row['Фамилия'] . ' ' . $row['Имя'] . '.');

        // Переименование уводит за собой и адрес: карточка адресуется фамилией и именем (решение 83).
        self::redirect($this->cardAddress($row['Фамилия'], $row['Имя']));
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
     * Пароль в два шага: у кого он уже есть — сначала вопрос, потом выдача (решение 89).
     *
     * Подтверждает сервер, а не подсказка браузера: правила держит приложение. Вопрос — это тот же
     * список, перерисованный словом «пароль уже задан» и двумя кнопками: «Выдать новый пароль»
     * и «Отмена». Выдача после вопроса идёт тем же действием с полем `confirm` — второго адреса
     * не заводится, как и у остальных действий списка (§5).
     *
     * Отметка формы проверена до этого места: сюда неудачная проверка не доходит, поэтому отказ
     * не доходит и до выдачи — пароля при чужой отметке не печатает никто (решение 53).
     */
    private function passwordAction(PDO $pdo, MusicianRepository $musicians, string $group): void
    {
        $surname = trim((string) ($_POST['key_surname'] ?? ''));
        $name = trim((string) ($_POST['key_name'] ?? ''));

        if ($surname === '' || $name === '') {
            Flash::put(self::GONE);
            self::redirect($this->address());

            return;
        }

        if (!isset($_POST['confirm'])) {
            $person = $musicians->card($group, $surname, $name);

            if ($person === null) {
                Flash::put(self::GONE);
                self::redirect($this->address());

                return;
            }

            if ($person['ПарольЗадан']) {
                // У кого пароля нет, тому он выдаётся сразу: отменять нечего (решение 89).
                $this->screen([], 200, ['Фамилия' => $surname, 'Имя' => $name]);

                return;
            }
        }

        Flash::put($this->password($pdo, $group));
        self::redirect($this->address());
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
     * Список целиком: строки группы со страницы, слово о прошлом действии и точка, которой всё
     * это собирается вместе. Списка статусов здесь нет — и это не упущение: статус ставит день,
     * а не список, и полем он не стал бы даже в строке (решения 88 и 91).
     *
     * `ask` не пуст, когда список отвечает на нажатие «Новый пароль» у человека, у которого
     * пароль уже есть: тогда его строка показывает вопрос и две кнопки (решение 89).
     *
     * Норма группы читается тем же чтением группы, что и у экрана «Группы»: второй такой запрос
     * разошёлся бы с первым молча. Группы может уже не быть — тогда нормы и подавно нет, и раздел
     * внизу скажет «нормы нет», а запись откажет словом «такой группы уже нет».
     *
     * @param list<string> $errors
     * @param array{Фамилия: string, Имя: string}|null $ask
     */
    private function screen(array $errors = [], int $status = 200, ?array $ask = null): void
    {
        $user = $this->viewer();

        if ($user === null) {
            $this->forbidden();

            return;
        }

        $group = $this->page();
        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $musicians = new MusicianRepository($pdo);
        $normRow = (new GroupRepository($pdo))->byRussian($group);
        $norm = $normRow === null ? null : $normRow['НормаОплаты'];

        $this->view->render('settings/users.php', self::screenData(
            $group,
            $this->address(),
            $musicians->forAdmin($group),
            $norm,
            $this->moneyLimit($pdo),
            Flash::take(),
            $errors,
            ['Фамилия' => $user->surname(), 'Имя' => $user->name()],
            $user->can(Rights::SERVICE),
            $ask,
        ), $status);
    }

    /**
     * Предел денег из настроек (§16, решение 122): им ограничены и норма группы, и поля дня.
     *
     * Соединение уже открыто у того, кто спрашивает, и второе здесь не заводится.
     */
    private function moneyLimit(PDO $pdo): int
    {
        return (new Settings($this->config, new SettingsRepository($pdo)))->int('input.money_limit');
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
