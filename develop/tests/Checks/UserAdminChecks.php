<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Auth\Rights;
use App\Http\Controller\SettingsUsersController;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MusicianRepository;
use App\Support\Router\Router;
use App\Support\Security\PasswordHash;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Случаи экрана «Музыканты группы» (`/settings/users`) — первого административного экрана.
 *
 * Проверяется тремя сторонами, и все три настоящие:
 *
 *   - **разметка** собирается настоящим `View` из того же `screenData`, что и на сайте; строки
 *     для неё выдуманы. Так проверяется то, что видит человек: что список стал чтением — в строке
 *     ни одного поля ввода, а пять флагов и статус стоят словами (решение 88); что у каждой строки
 *     ровно три дела — «Изменить», «Новый пароль» и «Удалить», и что у своей строки последнего нет
 *     (иначе группа осталась бы без хозяина: право читается из базы на каждом запросе, решение 67);
 *     что вопрос о втором шаге выдачи пароля стоит в строке того человека, а скрытое поле `confirm`
 *     есть только у неё (решение 89); и что признак пароля — слово «задан», а не сам пароль.
 *     Карточка человека проверяется там же: что она правит ФИО, контакты, «Учёт» и два младших
 *     права, что «Статус» полем не стала (решение 91), а пять старших прав правятся второй формой
 *     и только у держателя «Техобслуживания» (решения 84 и 86);
 *   - **адреса** сверяются с таблицей маршрутов из `index.php`: всякий адрес, который экран
 *     печатает, назван маршрутом — иначе нажатие ведёт в 404, как и вышло у «Изменить» в списке
 *     своей группы (решение 109);
 *   - **чтение и запись** проверяются на живой базе выдуманными строками: три человека с
 *     выдуманной фамилией, которых проверка заводит и убирает сама (решение 70).
 *
 * Строки выдуманы не для красоты: проверка идёт на копии рабочей базы, и трогать чужие строки
 * ей нельзя. Поэтому у каждого выдуманного человека в отчестве стоит метка проверки, а у чужих
 * людей этой фамилии — та же фамилия без метки: увидев такие, проверка не делает ничего и
 * пропускается с причиной (решение 71 — старые строки не удаляются).
 *
 * Чего здесь нет и почему: писателя дня (`Занятость`) проверка заводит копией строки из копии,
 * а не через `DayWriter`: проверяется не запись дня, а отказ базы убрать человека с записями
 * (`ON DELETE RESTRICT`, §9). Если в копии «Занятость» пуста, случай пропускается с причиной —
 * выдумывать день со всеми его нормами значило бы проверять не то.
 */
final class UserAdminChecks
{
    /**
     * Выдуманная фамилия: по ней проверка находит свои строки и убирает их за собой.
     * Фамилии нет среди людей копии (§9) — значит, и задеть чужое ею нечем.
     */
    private const SURNAME = 'Цехадминкин';

    /**
     * Метка в отчестве. Строка без метки с этой фамилией — чужая: у настоящего человека отчество
     * (или его пустое место) от проверки не отличается, поэтому метка и стоит: она и есть признак
     * «это моя строка».
     */
    private const MARK = 'Автопроверка';

    /** Секрет ключа поиска и стоимость bcrypt — свои: чужой ключ поиска нашей строке не подойдёт. */
    private const SECRET = 'секрет-проверки-админа';
    private const COST = 10;

    /** Пароль выдуманного человека: в базе от него остаётся только bcrypt. */
    private const PASSWORD = 'Пароль4';

    /** Статус, который экран пишет новому человеку: он есть в таблице «Статусы». */
    private const OK = 'ОК';

    /** Отметка формы: у выдуманной страницы своя, настоящая здесь не нужна. */
    private const CSRF = 'отметка-проверки';

    /** Имя группы для выдуманной разметки: с базой оно не связано. */
    private const GROUP = 'Альт';

    /** Имена выдуманных людей: у каждого своя беда в строке. */
    private const WITH_PASSWORD = 'Авксентий';   // пароль задан, в группе администратор
    private const WITHOUT_PASSWORD = 'Авдей';    // пароль пустой строкой, техобслуживание
    private const ADDED = 'Агафон';              // заводится экраном

    /** День выдуманной записи о работе: далёкое прошлое, как у дней в проверках дня. */
    private const EMPLOYMENT_DATE = '1899-12-29';

    /**
     * Все случаи захода.
     */
    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        try {
            self::markup($runner);
            self::card($runner);
        } catch (Throwable $e) {
            // Разметка не зависит ни от базы, ни от настроек: сломаться здесь может только шаблон.
            $runner->group('Экран «Музыканты»: разметка');
            $runner->fail('Разметка экрана', 'разметка не собрана: ' . $e->getMessage());
        }

        try {
            self::routes($runner);
        } catch (Throwable $e) {
            // Адресам не нужны ни база, ни настройки: сломаться здесь может только разбор `index.php`.
            $runner->group('Экран «Музыканты»: адреса и маршруты');
            $runner->fail('Адреса и маршруты', 'не проверено: ' . $e->getMessage());
        }

        if ($pdo === null) {
            self::skipAll($runner, 'нет соединения с базой');

            return;
        }

        try {
            self::base($runner, $pdo);
        } catch (Throwable $e) {
            $runner->group('Экран «Музыканты»: строки группы');
            $runner->fail('Строки группы', 'не проверено: ' . $e->getMessage());
        }
    }

    /**
     * Разметка — то, что видит человек, — на выдуманных строках.
     */
    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Экран «Музыканты»: разметка');

        // Адрес в данных — путь без базового пути: базовый путь приписывает шаблон (`url($address)`)
        // и ровно один раз. Ожидание складывается так же (решение 46).
        $address = '/settings/users';
        $html = self::html(self::markupRows(), null, [], ['Фамилия' => 'Иванов', 'Имя' => 'Иван'], $address);

        $runner->assertTrue(
            str_contains($html, '<span class="h">Музыканты группы «' . self::GROUP . '»</span>'),
            'Заголовок называет группу'
        );
        $runner->assertTrue(
            str_contains($html, '<form method="post" action="' . url($address) . '">'),
            'Форма заведения человека отправляется на этот же адрес'
        );
        $runner->assertTrue(str_contains($html, 'name="add_surname"'), 'В форме заведения есть фамилия');
        $runner->assertTrue(str_contains($html, 'name="add_name"'), 'В форме заведения есть имя');
        $runner->assertTrue(str_contains($html, 'value="add"'), 'Кнопка заведения названа словом «add»');
        $runner->assertTrue(
            str_contains($html, '<input name="_csrf" type="hidden" value="' . self::CSRF . '">'),
            'Форма заведения приходит с отметкой страницы: без неё запрос не разбирается (§10)'
        );

        // Заведение человека стоит ниже таблицы: сперва смотрят, кого в группе уже нет, — только
        // потом заводят нового. Строк для этого не нужно, и порядок видно прямо в разметке.
        $tableAt = strpos($html, '<table');
        $addAt = strpos($html, 'name="add_surname"');

        $runner->assertTrue(
            $tableAt !== false && $addAt !== false && $addAt > $tableAt,
            'Форма заведения стоит после таблицы, а не до неё'
        );

        // Строк две и заведение — три формы, и у каждой своя отметка страницы. Скрытый ключ
        // человека есть в форме каждой строки: кнопки одной строки не должны тащить за собой
        // поля другой.
        $runner->assertSame(3, substr_count($html, 'name="_csrf"'), 'Отметка страницы — у каждой формы экрана');
        $runner->assertSame(2, substr_count($html, 'value="password"'), 'Кнопка «Новый пароль» — у каждой строки');
        $runner->assertTrue(str_contains($html, 'name="key_surname" type="hidden" value="Петров"'), 'Ключ человека уезжает скрытым полем');
        $runner->assertTrue(str_contains($html, 'name="key_name" type="hidden" value="Пётр"'), 'Ключ человека уезжает скрытым полем — и имя');

        // «Изменить» ведёт на карточку человека: адрес экрана вместе с его группой и ключ человека
        // в кодировке. Так правящий попадает в ту же группу, о которой страница, а не в свою
        // (решения 83 и 88). Кириллица в адресе карточки закодирована (§13).
        $card = $address . '/' . rawurlencode('Петров') . '/' . rawurlencode('Пётр');

        $runner->assertTrue(
            str_contains($html, '<a href="' . url($card) . '">Изменить</a>'),
            'Ссылка «Изменить» ведёт на карточку человека: адрес экрана и его ключ'
        );
        $runner->assertSame(2, substr_count($html, '>Изменить</a>'), 'И есть она у каждой строки: карточку правит всякий администратор группы');
        $runner->assertTrue(
            !str_contains($html, url($address) . '/Петров'),
            'Кириллица в адресе карточки закодирована, а не оставлена как есть (§13)'
        );

        // Себя из группы не убирают: право читается из базы на каждом запросе, вернуть его некому.
        $runner->assertSame(1, substr_count($html, 'value="remove"'), 'Кнопка «Удалить» есть только у чужой строки');
        $runner->assertSame(1, substr_count($html, 'это вы'), 'Своя строка помечена словом');
        $runner->assertTrue(
            str_contains($html, 'value="remove">Удалить</button>'),
            'Кнопка «Удалить» — внутри формы строки, а не рядом с ней'
        );

        // Список стал чтением: в строках ни одного поля ввода из тех, что правит карточка.
        // Галочка в списке была бы правкой через список, а её и убрали (решение 88).
        foreach (['surname', 'name', 'patronymic', 'status', 'email', 'phone', 'account', 'view', 'edit'] as $field) {
            $runner->assertTrue(
                !str_contains($html, 'name="' . $field . '"'),
                'Поля «' . $field . '» в строке нет: список только читают'
            );
        }
        $runner->assertTrue(!str_contains($html, 'name="admin"'), 'Галочки «Администрирование» нет: право не выдаётся этим экраном');
        $runner->assertTrue(!str_contains($html, 'name="service"'), 'Галочки «Техобслуживание» нет: право не выдаётся этим экраном');
        $runner->assertTrue(!str_contains($html, 'ПарольПоиск'), 'Ключ поиска пароля не печатается нигде (§10)');
        $runner->assertTrue(!str_contains($html, '<option'), 'Списка статусов на экране нет: статус ставит день (решение 91)');

        // Статус и пять флагов — словами: строка показывает и то, что не правит.
        $runner->assertTrue(str_contains($html, '<td>В отпуске</td>'), 'Статус человека напечатан словом');
        $runner->assertTrue(str_contains($html, '<td>ОК</td>'), 'И у второго человека — его статус');
        $runner->assertSame(5, substr_count($html, '<td>да</td>'), 'Флаги «да» — по пяти на каждого человека');
        $runner->assertSame(5, substr_count($html, '<td>нет</td>'), 'И «нет» — столько же: у каждого человека пять флагов');
        // У пароля своя пара слов — «задан» и «не задан», и она не спорит с флагами: у флага
        // «нет» значит «права нет», а у пароля — «пароля нет», и это разные вещи. Слово «нет»
        // в столбце пароля стояло раньше и считалось шестым флагом — разметка стала точнее.
        $runner->assertSame(1, substr_count($html, '<td>задан</td>'), 'Признак пароля — слово «задан», а не сам пароль');
        $runner->assertSame(1, substr_count($html, '<td>не задан</td>'), 'И пара к нему: «не задан» у того, кому пароль ещё не выдавали');
        $runner->assertSame(2, substr_count($html, '>Новый пароль</button>'), 'Пароль выдаётся кнопкой в строке — и у каждого она есть');

        // Слово о сделанном — одно и на успех, и на отказ; отказ тоже виден человеку.
        $withWords = self::html(self::markupRows(), 'Пароль выдан — Цех4.', ['Не сохранено: занято имя.'], [
            'Фамилия' => 'Иванов',
            'Имя' => 'Иван',
        ], $address);
        $runner->assertTrue(str_contains($withWords, '<p class="success">Пароль выдан — Цех4.</p>'), 'Слово о сделанном видно');
        $runner->assertTrue(str_contains($withWords, '<p class="error">Не сохранено: занято имя.</p>'), 'Отказ виден на экране');

        // Всё, что пришло снаружи, уезжает в разметку экранированным: и слово, и строка человека.
        $escaped = self::html([[
            'Фамилия' => '<b>Фамилия</b>', 'Имя' => 'Имя', 'Отчество' => '', 'Статус' => 'ОК',
            'Учёт' => 0, 'Email' => '', 'Телефон' => '', 'Просмотр' => 0, 'Изменение' => 0,
            'Администрирование' => 0, 'Техобслуживание' => 0, 'ПросмотрЧужой' => 0,
            'ИзменениеЧужой' => 0, 'АдминистрированиеЧужой' => 0, 'ПарольЗадан' => false,
        ]], '<i>злое слово</i>', ['<i>ошибка</i>'], ['Фамилия' => 'Никто', 'Имя' => 'Никто'], $address);
        $runner->assertTrue(str_contains($escaped, '<td>&lt;b&gt;Фамилия&lt;/b&gt;</td>'), 'Строка человека уезжает экранированной');
        $runner->assertTrue(str_contains($escaped, '&lt;i&gt;злое слово&lt;/i&gt;'), 'И слово — тоже');
        $runner->assertTrue(str_contains($escaped, '&lt;i&gt;ошибка&lt;/i&gt;'), 'И отказ — тоже');
        $runner->assertTrue(!str_contains($escaped, '<i>злое слово</i>'), 'Разметки в слове не остаётся');

        // Второй шаг выдачи пароля (решение 89): вопрос стоит в строке того человека, и скрытое
        // поле `confirm` есть только у неё. Без вопроса подтверждения на экране нет вовсе — иначе
        // оно уезжало бы с каждым нажатием, и пароль менялся бы молча.
        $runner->assertSame(0, substr_count($html, 'name="confirm"'), 'Без вопроса подтверждения на экране нет');

        $asking = self::html(self::markupRows(), null, [], ['Фамилия' => 'Никто', 'Имя' => 'Никто'], $address, [
            'Фамилия' => 'Иванов',
            'Имя' => 'Иван',
        ]);

        $runner->assertTrue(
            str_contains($asking, 'Пароль уже задан: новый отменит старый, и старый перестанет работать.'),
            'Вопрос о втором шаге задан там, где стоит дело'
        );
        $runner->assertSame(1, substr_count($asking, 'name="confirm"'), 'Подтверждение есть только у этого человека');
        $runner->assertSame(1, substr_count($asking, 'value="password">Выдать новый пароль</button>'), 'И кнопка названа заново: не «новый пароль», а «выдать новый»');
        $runner->assertSame(1, substr_count($asking, '>Новый пароль</button>'), 'У второго человека остаётся обычная кнопка');
        $runner->assertTrue(str_contains($asking, '>Отмена</a>'), 'От вопроса можно и отказаться');

        $confirmAt = strpos($asking, 'name="confirm"');
        $issueAt = strpos($asking, 'value="password">Выдать новый пароль</button>');

        $runner->assertTrue(
            $confirmAt !== false && $issueAt !== false && $confirmAt < $issueAt,
            'Подтверждение стоит в той же форме, что и кнопка: нажатие и подтверждение едут одним запросом'
        );

        // Пустая группа: таблицы нет вовсе, и это сказано словами.
        $empty = self::html([], null, [], ['Фамилия' => 'Иванов', 'Имя' => 'Иван'], $address);
        $runner->assertTrue(str_contains($empty, 'В группе «' . self::GROUP . '» пока никого нет.'), 'Пустая группа названа словом');
        $runner->assertTrue(!str_contains($empty, '<table'), 'Пустой таблицы на экране нет');
        $runner->assertTrue(!str_contains($empty, 'value="remove"'), 'И убирать некого');
    }

    /**
     * Разметка карточки человека — там, где выдаются старшие права (решения 84 и 86).
     *
     * Проверяется то, что видит человек, и с обеих сторон. Карточка правит человека: ФИО, контакты,
     * «Учёт», «Просмотр» и «Изменение» (решение 88) — и только их: поля «Статус» на ней нет вовсе,
     * потому что статус ставит день (решение 91). Старшие права идут отдельной формой и только
     * у держателя «Техобслуживания»: остальным те же пять прав видны словами, и формы им не
     * рисуется — за кнопкой был бы отказ (решения 84 и 86). Ключ человека идёт адресом, а не скрытым
     * полем, и своя карточка названа своей: себе фамилию и имя не меняют.
     */
    private static function card(CheckRunner $runner): void
    {
        $runner->group('Карточка человека: разметка');

        // Адрес списка — тот, с каким карточка зовётся: список вместе с группой, и карточка —
        // список вместе с ключом человека (решение 83). Вид приписывает к ним общий путь сам.
        $list = '/settings/users';
        $address = $list . '/' . rawurlencode('Петров') . '/' . rawurlencode('Пётр');

        $issuer = self::cardHtml(self::cardPerson(), $list, $address, true, false, null, []);

        // Форм две: одна правит человека, другая — старшие права. Двумя они стоят потому, что
        // права эти выдают разные люди: младшие — всякий администратор группы (§16), старшие —
        // только держатель «Техобслуживания» (решения 86 и 88).
        $runner->assertSame(2, substr_count($issuer, '<form'), 'У карточки две формы: человек и старшие права');
        $runner->assertSame(2, substr_count($issuer, 'name="_csrf"'), 'И у каждой — отметка страницы: без неё запрос не разбирается (§10)');

        // Человек: ФИО, контакты, «Учёт» и два младших права — ровно то, что пишет save().
        foreach (['surname', 'name', 'patronymic', 'email', 'phone', 'account', 'view', 'edit'] as $field) {
            $runner->assertTrue(str_contains($issuer, 'name="' . $field . '"'), 'Поле человека «' . $field . '» на карточке');
        }

        $runner->assertSame(1, substr_count($issuer, 'value="card"'), 'Кнопка сохранения человека названа словом «card»');
        $runner->assertTrue(!str_contains($issuer, 'name="status"'), 'Поля «Статус» на карточке нет: статус ставит день (решение 91)');
        $runner->assertTrue(str_contains($issuer, '<td>ОК <span class="note">'), 'А словом статус на карточке стоит');
        $runner->assertTrue(str_contains($issuer, '<span class="h">Человек: Петров Пётр</span>'), 'Заголовок карточки называет человека');

        // Галочки младших прав стоят по строке человека: что у него есть, то и отмечено.
        $runner->assertTrue(
            str_contains($issuer, 'name="view" type="checkbox" value="1" checked'),
            'Стоящий «Просмотр» отмечен'
        );
        $runner->assertTrue(
            str_contains($issuer, 'name="edit" type="checkbox" value="1">'),
            'А не стоящее «Изменение» — не отмечено'
        );

        // Пять старших прав — полями: пять колонок из пяти, ни одной лишней (решение 86).
        foreach (['admin', 'service', 'view_other', 'edit_other', 'admin_other'] as $field) {
            $runner->assertTrue(
                str_contains($issuer, 'name="' . $field . '"'),
                'Право «' . $field . '» показано галочкой тому, кто эти права выдаёт'
            );
        }

        $runner->assertTrue(
            str_contains($issuer, '<form method="post" action="' . url($address) . '">'),
            'Формы карточки уходят по адресу самой карточки: ключ человека идёт адресом'
        );
        $runner->assertTrue(
            str_contains($issuer, 'value="rights"'),
            'Кнопка сохранения прав названа словом «rights»'
        );
        $runner->assertTrue(
            !str_contains($issuer, 'name="key_surname"'),
            'Ключ человека скрытым полем не уезжает: подменить человека нечем'
        );

        // Галочки стоят по строке человека: что у него есть, то и отмечено.
        $runner->assertTrue(
            str_contains($issuer, 'name="admin" type="checkbox" value="1" checked'),
            'Стоящее право отмечено'
        );
        $runner->assertTrue(
            str_contains($issuer, 'name="service" type="checkbox" value="1">'),
            'А не стоящее — не отмечено'
        );

        // Своя карточка: сказано, что снять «Техобслуживание» с себя нельзя (решение 86),
        // и фамилия с именем стоят словами, а не полями (решение 88).
        $mine = self::cardHtml(self::cardPerson(), $list, $address, true, true, null, []);

        $runner->assertTrue(str_contains($mine, 'Это ваша карточка'), 'Своя карточка названа своей');
        $runner->assertTrue(str_contains($mine, 'снять нельзя'), 'И сказано, почему с себя право не снимается');
        $runner->assertTrue(!str_contains($mine, 'name="surname"'), 'Себе фамилию не меняют: поля нет, а не поле с отказом');
        $runner->assertTrue(!str_contains($mine, 'name="name"'), 'И имени — тоже');
        $runner->assertTrue(str_contains($mine, '<tr><td>Фамилия</td><td>Петров</td></tr>'), 'Фамилия себе показана словом');
        $runner->assertTrue(str_contains($mine, '(это вы)'), 'И карточка помечена словом «это вы»');
        $runner->assertTrue(str_contains($mine, 'name="patronymic"'), 'Остальное правится как у всех: отчество — полем');

        // Не держатель «Техобслуживания»: те же права — словами, и формы старших прав нет вовсе,
        // а форма человека есть: младшие права и контакты правит всякий администратор группы.
        $viewer = self::cardHtml(self::cardPerson(), $list, $address, false, false, null, []);

        $runner->assertSame(
            1,
            substr_count($viewer, '<form'),
            'Не держателю формы старших прав не рисуется: за кнопкой был бы отказ'
        );
        $runner->assertTrue(!str_contains($viewer, 'name="admin"'), 'И полей старших прав нет');
        $runner->assertTrue(!str_contains($viewer, 'value="rights"'), 'И кнопки их сохранения — тоже');
        $runner->assertTrue(
            str_contains($viewer, 'value="card"'),
            'А человека он правит: ФИО, контакты, «Учёт» и два младших права — его дело'
        );
        $runner->assertTrue(
            str_contains($viewer, '<td>ПросмотрЧужой</td><td>да</td>'),
            'Кто чем владеет — видно словами: это для сведения'
        );
        $runner->assertTrue(
            str_contains($viewer, '<td>АдминистрированиеЧужой</td><td>нет</td>'),
            'И снятое право — словом «нет», как у соседних'
        );
        $runner->assertTrue(
            str_contains($viewer, '← к списку музыкантов группы «' . self::GROUP . '»'),
            'К списку человек возвращается в ту же группу, о которой страница (решение 83)'
        );
        $runner->assertTrue(
            str_contains($viewer, 'href="' . url($list) . '"'),
            'И ведёт эта ссылка на адрес списка, а не карточки'
        );

        // Всё, что пришло снаружи, уезжает в разметку экранированным: и строка человека, и слово.
        $person = self::cardPerson();
        $person['Фамилия'] = '<b>Фамилия</b>';

        $escaped = self::cardHtml($person, $list, $address, true, false, '<i>злое слово</i>', ['<i>ошибка</i>']);

        $runner->assertTrue(
            str_contains($escaped, '&lt;b&gt;Фамилия&lt;/b&gt;'),
            'Строка человека уезжает экранированной'
        );
        $runner->assertTrue(str_contains($escaped, '&lt;i&gt;злое слово&lt;/i&gt;'), 'И слово — тоже');
        $runner->assertTrue(!str_contains($escaped, '<i>злое слово</i>'), 'Разметки в слове не остаётся');
    }

    /**
     * Адреса, которые печатает экран, названы маршрутами — иначе нажатие ведёт в 404.
     *
     * Случай заведён после того, как заказчик нажал «Изменить» в списке своей группы и получил
     * 404 (решение 109, 18.12.2026). Ложной была не ссылка: шаблон складывает её как «адрес
     * страницы плюс ключ человека», а страница без группы в адресе — это своя группа (решение 83),
     * поэтому адрес выходил `/settings/users/Бобков/Сергей`. Маршрут же знал карточку только вместе
     * с группой, и двух сегментов после `users` не разбирал ни один его шаблон.
     *
     * Прежние случаи этой ошибки увидеть не могли: они собирают ожидание из того же `$address`,
     * что и шаблон, и радуются той ссылке, какая бы она ни вышла. Поэтому здесь не разметка,
     * а сверка двух файлов: адреса берутся у экрана, а знает их роутер. Что список печатает
     * именно такой адрес, сторожит случай разметки — «Изменить» ведёт на адрес списка вместе
     * с ключом человека; а здесь сторожится, что такой адрес назван маршрутом. Врозь эти два
     * случая зелены — и как раз потому 404 и прошёл.
     *
     * Таблица маршрутов читается из точки входа текстом — так же, как её читает случай меню:
     * подключить `index.php` значит запустить всё приложение, а случаю нужен только список адресов.
     * Дальше она складывается в настоящий `Router`, и спрашивается у него то же, что спросит
     * запрос. Своего разбора шаблонов здесь нет нарочно: второй список адресов разошёлся бы
     * с первым молча — ровно так, как разошлись шаблон и маршрут.
     */
    private static function routes(CheckRunner $runner): void
    {
        $runner->group('Экран «Музыканты»: адреса и маршруты');

        $router = new Router();
        $named = 0;
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/index.php');

        foreach (explode('$router->', $source) as $call) {
            $end = strpos($call, ';');

            if ($end === false) {
                continue;
            }

            $call = substr($call, 0, $end);

            if (preg_match('/^(get|post)\(\s*\'([^\']+)\'/', $call, $m) !== 1) {
                continue;
            }

            $router->add(
                (string) ($m[1] ?? ''),
                (string) ($m[2] ?? ''),
                static function (): void {},
                self::word('/Rights::([A-Z_]+)/', $call),
                self::word('/Menu::([A-Z_]+)/', $call),
            );
            $named++;
        }

        // Порог нарочно с запасом: он говорит только о том, что разбор нашёл живой файл, а не
        // пустоту. Иначе проверка ниже молча зеленела бы на любом `index.php`.
        $runner->assertTrue($named >= 20, 'таблица маршрутов прочитана из index.php: маршрутов ' . $named);

        // Адреса — те же, что складывает шаблон: адрес страницы и он же плюс ключ человека
        // (`rawurlencode`, §13). Страниц две — своя группа и названная, — и карточка зовётся так же,
        // как страница, с которой на неё идут (решение 83). Карточку со списка своей группы
        // и открыл заказчик, когда получил 404.
        $pages = [
            '/settings/users',
            '/settings/users/' . rawurlencode('alt'),
        ];
        $key = '/' . rawurlencode('Петров') . '/' . rawurlencode('Пётр');

        foreach ($pages as $page) {
            $runner->assertNotNull($router->match('GET', $page), 'Список назван маршрутом: ' . $page);
            $runner->assertNotNull($router->match('POST', $page), 'И формы списка уходят по названному адресу: ' . $page);

            $card = $page . $key;

            $runner->assertNotNull(
                $router->match('GET', $card),
                'Карточка названа маршрутом — «Изменить» не ведёт в 404: ' . $card
            );
            $runner->assertNotNull(
                $router->match('POST', $card),
                'И формы карточки уходят по названному адресу: ' . $card
            );
        }

        // Экран один, и право у всех его адресов одно: карточка не отдельный экран, а его страница.
        // Сверяется с правом списка, чтобы имя права не выписывалось здесь второй раз: у списка оно
        // названо, у карточки обязано быть тем же.
        $list = $router->match('GET', $pages[0]);

        $runner->assertNotNull($list, 'Список своей группы назван маршрутом');
        $runner->assertTrue($list?->right !== null, 'У списка названо право: иначе адрес открыт всякому');
        $runner->assertTrue($list?->menu !== null, 'И пункт меню: иначе текущий пункт не отметить');

        foreach ($pages as $page) {
            $match = $router->match('GET', $page . $key);

            $runner->assertSame(
                $list?->right,
                $match?->right,
                'Право карточки — то же, что у списка: экран один'
            );
            $runner->assertSame($list?->menu, $match?->menu, 'И пункт меню тот же: «Управление группой»');
        }
    }

    /**
     * Имя постоянной из текста маршрута: «ADMIN» из `Rights::ADMIN`, «USERS» из `Menu::USERS`.
     *
     * Имена читаются из того же исходника, а не сравниваются с `Rights::ADMIN` напрямую: случай
     * сверяет два маршрута между собой, и знать, как право называется, ему незачем.
     */
    private static function word(string $pattern, string $call): ?string
    {
        if (preg_match($pattern, $call, $m) !== 1) {
            return null;
        }

        return (string) ($m[1] ?? '');
    }

    /**
     * Разметка карточки — ровно так, как её собирает сам контроллер.
     *
     * @param array{Фамилия: string, Имя: string, Отчество: string, Статус: string, Учёт: int,
     *              Email: string, Телефон: string, Просмотр: int, Изменение: int,
     *              Администрирование: int, Техобслуживание: int, ПросмотрЧужой: int,
     *              ИзменениеЧужой: int, АдминистрированиеЧужой: int, ПарольЗадан: bool} $person
     * @param list<string> $errors
     */
    private static function cardHtml(
        array $person,
        string $list,
        string $address,
        bool $canIssue,
        bool $self,
        ?string $flash,
        array $errors,
    ): string {
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);

        return $view->renderPartial('settings/card.php', SettingsUsersController::cardData(
            self::GROUP,
            $person,
            $list,
            $address,
            $canIssue,
            $self,
            $flash,
            $errors,
        ) + ['csrf' => self::CSRF]);
    }

    /**
     * Выдуманный человек для карточки: администратор группы с «ПросмотромЧужой», и всё.
     *
     * Нули на месте тестов предназначены разметке: по ним видно, что карточка не отмечает
     * галочкой то, чего у человека нет.
     *
     * @return array{Фамилия: string, Имя: string, Отчество: string, Статус: string, Учёт: int,
     *               Email: string, Телефон: string, Просмотр: int, Изменение: int,
     *               Администрирование: int, Техобслуживание: int, ПросмотрЧужой: int,
     *               ИзменениеЧужой: int, АдминистрированиеЧужой: int, ПарольЗадан: bool}
     */
    private static function cardPerson(): array
    {
        return [
            'Фамилия' => 'Петров', 'Имя' => 'Пётр', 'Отчество' => '', 'Статус' => self::OK,
            'Учёт' => 0, 'Email' => '', 'Телефон' => '', 'Просмотр' => 1, 'Изменение' => 0,
            'Администрирование' => 1, 'Техобслуживание' => 0, 'ПросмотрЧужой' => 1,
            'ИзменениеЧужой' => 0, 'АдминистрированиеЧужой' => 0, 'ПарольЗадан' => false,
        ];
    }

    /**
     * Выдуманные строки для разметки: Иванов — тот, кто смотрит на экран, Петров — чужой.
     *
     * Три «чужих» права здесь нулями: строка списка их не печатает вовсе — они видны и правятся
     * на карточке человека (решения 84 и 86), а строке списка о них знать незачем.
     *
     * @return list<array{Фамилия: string, Имя: string, Отчество: string, Статус: string, Учёт: int,
     *                    Email: string, Телефон: string, Просмотр: int, Изменение: int,
     *                    Администрирование: int, Техобслуживание: int, ПросмотрЧужой: int,
     *                    ИзменениеЧужой: int, АдминистрированиеЧужой: int, ПарольЗадан: bool}>
     */
    private static function markupRows(): array
    {
        return [
            [
                'Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Отчество' => 'Иванович', 'Статус' => self::OK,
                'Учёт' => 1, 'Email' => '', 'Телефон' => '', 'Просмотр' => 1, 'Изменение' => 0,
                'Администрирование' => 1, 'Техобслуживание' => 0, 'ПросмотрЧужой' => 0,
                'ИзменениеЧужой' => 0, 'АдминистрированиеЧужой' => 0, 'ПарольЗадан' => true,
            ],
            [
                'Фамилия' => 'Петров', 'Имя' => 'Пётр', 'Отчество' => '', 'Статус' => 'В отпуске',
                'Учёт' => 0, 'Email' => 'petrov@example.com', 'Телефон' => '8 000 000-00-00',
                'Просмотр' => 0, 'Изменение' => 1, 'Администрирование' => 0, 'Техобслуживание' => 1,
                'ПросмотрЧужой' => 0, 'ИзменениеЧужой' => 0, 'АдминистрированиеЧужой' => 0,
                'ПарольЗадан' => false,
            ],
        ];
    }

    /**
     * Разметка экрана — ровно так, как её собирает сам контроллер.
     *
     * Адрес подаётся снаружи, а не собирается шаблоном: он приходит в разметку уже вместе с группой
     * (решение 83), и проверка берёт его тот же, каким его отдал бы контроллер, — путём без базового
     * пути. Базовый путь приписывает шаблон, и ровно один раз: в ожидании он тоже один (решение 46).
     *
     * @param list<array{Фамилия: string, Имя: string, Отчество: string, Статус: string, Учёт: int,
     *                   Email: string, Телефон: string, Просмотр: int, Изменение: int,
     *                   Администрирование: int, Техобслуживание: int, ПросмотрЧужой: int,
     *                   ИзменениеЧужой: int, АдминистрированиеЧужой: int, ПарольЗадан: bool}> $rows
     * @param list<string> $errors
     * @param array{Фамилия: string, Имя: string} $me
     * @param array{Фамилия: string, Имя: string}|null $ask человек, у которого пароль уже есть
     *     и которого экран переспрашивает: его строка показывает вопрос и две кнопки (решение 89)
     */
    private static function html(
        array $rows,
        ?string $flash,
        array $errors,
        array $me,
        string $address,
        ?array $ask = null,
    ): string {
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);

        return $view->renderPartial('settings/users.php', SettingsUsersController::screenData(
            self::GROUP,
            $address,
            $rows,
            $flash,
            $errors,
            $me,
            $ask,
        ) + ['csrf' => self::CSRF]);
    }

    /**
     * Проверки на живой базе: выдуманные строки, свои чтения и записи, уборка за собой.
     */
    private static function base(CheckRunner $runner, PDO $pdo): void
    {
        $groups = (new GroupRepository($pdo))->all();

        if ($groups === []) {
            self::skipAll($runner, 'в копии нет ни одной группы — выдуманного человека не к чему отнести');

            return;
        }

        $sample = self::sample($pdo);

        if ($sample === null) {
            self::skipAll($runner, 'таблица «Музыканты» пуста — образца для выдуманной строки нет');

            return;
        }

        $group = (string) $groups[0]['Инструмент'];

        // Сначала чужие строки с нашей фамилией: увидев такую, проверка не трогает ничего —
        // ни своей уборки, ни заведения. Уборка за прошлым прогоном идёт уже после этого
        // и только тогда, когда чужих строк нет.
        if (self::strangers($pdo) > 0) {
            self::skipAll($runner, 'в копии есть человек с фамилией «' . self::SURNAME
                . '» без метки проверки — его строки проверка не трогает');

            return;
        }

        self::clear($pdo, $group);

        try {
            self::people($pdo, $sample, $group);
        } catch (Throwable $e) {
            self::skipAll($runner, 'выдуманные строки не завелись: ' . $e->getMessage());
            self::clear($pdo, $group);

            return;
        }

        try {
            self::attempt($runner, 'Заведение человека', static function () use ($runner, $pdo, $group): void {
                self::added($runner, $pdo, $group);
            });
            self::attempt($runner, 'Строки группы', static function () use ($runner, $pdo, $group): void {
                self::listed($runner, $pdo, $group);
            });
            self::attempt($runner, 'Порядок списка', static function () use ($runner, $pdo, $group): void {
                self::ordered($runner, $pdo, $group);
            });
            self::attempt($runner, 'Сохранение строки', static function () use ($runner, $pdo, $group): void {
                self::saved($runner, $pdo, $group);
            });
            self::attempt($runner, 'Старшие права', static function () use ($runner, $pdo, $group): void {
                self::rights($runner, $pdo, $group);
            });
            self::attempt($runner, 'Удаление человека', static function () use ($runner, $pdo, $group): void {
                self::removed($runner, $pdo, $group);
            });
            self::attempt($runner, 'Список статусов', static function () use ($runner, $pdo): void {
                self::statuses($runner, $pdo);
            });
        } finally {
            // Уборка — в finally: решение 70. Даже упав, проверка не оставляет за собой людей.
            self::clear($pdo, $group);
        }
    }

    /**
     * Заведение человека: умолчания строки и отказ завести второго такого же.
     */
    private static function added(CheckRunner $runner, PDO $pdo, string $group): void
    {
        $runner->group('Экран «Музыканты»: заведение человека');

        $musicians = new MusicianRepository($pdo);

        $runner->assertSame(true, $musicians->add($group, self::SURNAME, self::ADDED), 'Новый человек заводится');
        $runner->assertSame(
            false,
            $musicians->add($group, self::SURNAME, self::ADDED),
            'Второй раз тот же человек не заводится: ключ карточки — фамилия, имя и группа'
        );

        $row = self::raw($pdo, $group, self::ADDED);

        if ($row === null) {
            $runner->fail('Заведение человека', 'заведённого человека в базе нет');

            return;
        }

        $runner->assertSame(1, self::count($pdo, $group, self::ADDED), 'Строка в базе ровно одна');
        $runner->assertSame(self::OK, (string) $row['Статус'], 'Статус нового — «ОК»');
        $runner->assertSame(1, (int) $row['Учёт'], 'Новый человек считается в среднем');
        $runner->assertSame(1, (int) $row['Просмотр'], '«Просмотр» новому выдан сразу: иначе он не увидит ничего');
        $runner->assertSame(0, (int) $row['Изменение'], '«Изменение» новому не выдано — его выдают галочкой');
        $runner->assertSame(0, (int) $row['Администрирование'], '«Администрирование» не выдано: этого права у экрана нет (§16)');
        $runner->assertSame(0, (int) $row['Техобслуживание'], '«Техобслуживание» не выдано: и этого права у экрана нет (§16)');
        $runner->assertSame(1, (int) $row['Отображение'], 'Флаг «Отображение» выставлен: строку не потеряет работающая v2');
        $runner->assertSame('', (string) $row['Отчество'], 'Отчества у нового нет');
        $runner->assertSame('', (string) $row['Email'], 'Почты у нового нет');
        $runner->assertSame('', (string) $row['Телефон'], 'Телефона у нового нет');
        $runner->assertSame(null, $row['Пароль'], 'Пароля у нового нет: человек входит только после выдачи');
        $runner->assertSame(null, $row['ПарольПоиск'], 'И ключа поиска у него нет');

        // Строка заведения сразу помечается меткой: иначе прерванный прогон оставил бы строку,
        // которую следующая проверка приняла бы за чужую и отказалась бы убирать.
        $runner->assertSame(true, $musicians->save($group, self::SURNAME, self::ADDED, [
            'Фамилия' => self::SURNAME,
            'Имя' => self::ADDED,
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => '',
            'Телефон' => '',
            'Просмотр' => 1,
            'Изменение' => 0,
        ]), 'Сразу после заведения строка помечена меткой проверки');
    }

    /**
     * Чтение строк группы: экран видит и права, и контакты, и признак пароля — и только свою группу.
     */
    private static function listed(CheckRunner $runner, PDO $pdo, string $group): void
    {
        $runner->group('Экран «Музыканты»: строки группы');

        $musicians = new MusicianRepository($pdo);
        $rows = $musicians->forAdmin($group);

        // Состав тот же, что у формы дня: список показывает всех людей группы, а расходятся они
        // только порядком — у списка «Учёт» идёт впереди фамилии (решение 93), у формы дня нет.
        // Сверяется поэтому состав: по порядку списки сравнивать нельзя, а по составу — можно.
        $runner->assertSame(
            self::byAlphabet(self::names($musicians->all($group))),
            self::byAlphabet(self::names($rows)),
            'Люди в списке те же, что у формы дня, — расходятся только порядком'
        );

        $added = self::find($rows, self::ADDED);

        $runner->assertTrue($added !== null, 'Заведённый человек виден экрану');

        if ($added !== null) {
            $runner->assertSame(self::MARK, $added['Отчество'], 'Отчество читается из базы');
            $runner->assertSame(self::OK, $added['Статус'], 'Статус читается из карточки');
            $runner->assertSame(1, $added['Учёт'], 'Флаг «Учёт» читается');
            $runner->assertSame(1, $added['Просмотр'], 'Право «Просмотр» читается');
            $runner->assertSame(0, $added['Изменение'], 'Право «Изменение» читается');
            $runner->assertSame(false, $added['ПарольЗадан'], 'Пароля у заведённого нет — и это видно');
        }

        $withPassword = self::find($rows, self::WITH_PASSWORD);

        $runner->assertTrue($withPassword !== null, 'Человек с паролем виден экрану');

        if ($withPassword !== null) {
            $runner->assertSame(true, $withPassword['ПарольЗадан'], 'У кого пароль есть — признак «задан»');
            $runner->assertSame('почта@example.com', $withPassword['Email'], 'Почта читается');
            $runner->assertSame('+7 000 000-00-00', $withPassword['Телефон'], 'Телефон читается');
            $runner->assertSame(1, $withPassword['Администрирование'], 'Право «Администрирование» видно: это для сведения, не для правки');
            $runner->assertSame(0, $withPassword['Техобслуживание'], 'И «Техобслуживание» видно');
        }

        $without = self::find($rows, self::WITHOUT_PASSWORD);

        $runner->assertTrue($without !== null, 'Человек с пустым паролем виден экрану');

        if ($without !== null) {
            // Пустая строка на месте пароля — не пароль: так выглядит половина строк копии (§9),
            // и экран обязан сказать про них «нет», а не «задан» (решение 60).
            $runner->assertSame(false, $without['ПарольЗадан'], 'Пустая строка на месте пароля — это «пароля нет»');
            $runner->assertSame(1, $without['Техобслуживание'], 'Право «Техобслуживание» видно');
        }

        // Чужая группа: человек из неё на экране не появляется. Групп в копии обычно больше одной,
        // но если она одна, проверить нечего — и об этом говорится, а не умалчивается.
        $foreign = self::foreign($pdo, $group);

        if ($foreign === null) {
            $runner->skip('Чужая группа', 'в копии нет человека из другой группы — проверять не на ком');
        } else {
            $runner->assertTrue(
                !in_array($foreign, self::names($rows), true),
                'Человек из чужой группы на экране не виден: группу экран берёт у вошедшего, а не из запроса'
            );
        }

        // Разметка настоящих строк — та же, что на сайте, только данные из копии.
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);
        $html = $view->renderPartial('settings/users.php', SettingsUsersController::screenData(
            $group,
            '/settings/users',
            $rows,
            null,
            [],
            ['Фамилия' => self::SURNAME, 'Имя' => self::WITH_PASSWORD],
        ) + ['csrf' => self::CSRF]);

        $runner->assertTrue(str_contains($html, self::WITHOUT_PASSWORD), 'Строки группы попали на экран');
        $runner->assertSame(
            count($rows),
            substr_count($html, 'value="password"'),
            'Кнопка «Новый пароль» есть у каждой строки группы, и чужих кнопок нет'
        );
        $runner->assertSame(
            count($rows) - 1,
            substr_count($html, 'value="remove"'),
            'А «Удалить» — у всех, кроме своей строки: себя из группы не убирают'
        );
        $runner->assertSame(1, substr_count($html, 'это вы'), 'Своя строка на экране одна');
        $runner->assertTrue(
            !str_contains($html, 'value="save"'),
            'Кнопки сохранения в списке нет: строку списка не правят (решение 88)'
        );
        $runner->assertSame(
            count($rows),
            substr_count($html, '>Изменить</a>'),
            'С каждого человека ведёт «Изменить» — на его карточку, и никуда больше'
        );
    }

    /**
     * Порядок строк: сперва все, кто на учёте, и только потом снятые (решение 93).
     *
     * Заказчик 13.12.2026 попросил такой порядок, и проверяется он делом, а не чтением запроса:
     * у выдуманного человека снимается «Учёт», и он обязан уехать вниз — ниже последнего, кто
     * на учёте. Одной сортировки по фамилии для этого мало: выдуманная фамилия и так последняя,
     * и проверка одинаково проходила бы и с алфавитом, и с «учётом вперёд».
     *
     * Строка возвращается в исходное состояние: соседним случаям она нужна такой, какой была.
     * Снятие делается сохранением строки — другого способа снять «Учёт» у системы нет (решение 88).
     */
    private static function ordered(CheckRunner $runner, PDO $pdo, string $group): void
    {
        $runner->group('Экран «Музыканты»: порядок строк');

        $musicians = new MusicianRepository($pdo);

        // Общее правило — «снятые ниже работающих» — проверяется на том, что есть в группе: группы
        // бывают всякие, и снятых в этой может не быть вовсе.
        $droppedSeen = false;
        $mixed = false;

        foreach ($musicians->forAdmin($group) as $line) {
            if ((int) $line['Учёт'] === 0) {
                $droppedSeen = true;
            } elseif ($droppedSeen) {
                $mixed = true;
            }
        }

        $runner->assertTrue(!$mixed, 'Снятые с учёта стоят ниже работающих, а не вперемешку с ними');

        $person = $musicians->card($group, self::SURNAME, self::WITHOUT_PASSWORD);

        $runner->assertTrue($person !== null, 'Выдуманный человек на месте — с него и снимается «Учёт»');

        if ($person === null) {
            return;
        }

        $row = [
            'Фамилия' => $person['Фамилия'],
            'Имя' => $person['Имя'],
            'Отчество' => $person['Отчество'],
            'Учёт' => 0,
            'Email' => $person['Email'],
            'Телефон' => $person['Телефон'],
            'Просмотр' => $person['Просмотр'],
            'Изменение' => $person['Изменение'],
        ];

        $runner->assertSame(
            true,
            $musicians->save($group, self::SURNAME, self::WITHOUT_PASSWORD, $row),
            '«Учёт» снят — для проверки порядка'
        );

        $moved = null;
        $lastOn = null;

        foreach ($musicians->forAdmin($group) as $index => $line) {
            $isHim = (string) $line['Фамилия'] === self::SURNAME
                && (string) $line['Имя'] === self::WITHOUT_PASSWORD;

            if ($isHim) {
                $moved = $index;
            }

            if ((int) $line['Учёт'] === 1) {
                $lastOn = $index;
            }
        }

        $runner->assertTrue(
            $moved !== null && $lastOn !== null && $moved > $lastOn,
            'Снятый с учёта уходит ниже всех, кто на учёте: «Учёт» решает раньше фамилии (решение 93)'
        );

        // Возврат в исходное: соседние случаи живут ровно на этой строке.
        $row['Учёт'] = $person['Учёт'];

        $runner->assertSame(
            true,
            $musicians->save($group, self::SURNAME, self::WITHOUT_PASSWORD, $row),
            'И «Учёт» возвращён на место: строка остаётся такой, какой её застали'
        );
    }

    /**
     * Сохранение строки: правка всего, что экран правит, и молчание обо всём остальном.
     *
     * Статус в это «всё» не входит: его ставит день (решение 91), и правка телефона его не трогает.
     * Одно исключение — снятый «Учёт»: снятый с учёта не числится ни в отпуске, ни на больничном
     * и получает «ОК» (решение 92). Обе стороны правила проверяются ниже, вместе с правами, которых
     * экран не выдаёт.
     */
    private static function saved(CheckRunner $runner, PDO $pdo, string $group): void
    {
        $runner->group('Экран «Музыканты»: сохранение строки');

        $musicians = new MusicianRepository($pdo);

        $runner->assertSame(true, $musicians->save($group, self::SURNAME, self::ADDED, [
            'Фамилия' => self::SURNAME,
            'Имя' => self::ADDED,
            'Отчество' => 'Агафонович',
            'Учёт' => 0,
            'Email' => 'проверка@example.com',
            'Телефон' => '8 900 000-00-00',
            'Просмотр' => 0,
            'Изменение' => 1,
        ]), 'Строка сохраняется');

        $row = self::raw($pdo, $group, self::ADDED);

        if ($row === null) {
            $runner->fail('Сохранение строки', 'после сохранения человека в базе нет');

            return;
        }

        $runner->assertSame('Агафонович', (string) $row['Отчество'], 'Отчество сохранено');
        $runner->assertSame(0, (int) $row['Учёт'], 'Снятый «Учёт» сохранён');
        $runner->assertSame(self::OK, (string) $row['Статус'], 'А снятый «Учёт» поставил статус «ОК»: снятый с учёта не в отпуске (решение 92)');
        $runner->assertSame('проверка@example.com', (string) $row['Email'], 'Почта сохранена');
        $runner->assertSame('8 900 000-00-00', (string) $row['Телефон'], 'Телефон сохранён');
        $runner->assertSame(0, (int) $row['Просмотр'], 'Снятый «Просмотр» сохранён');
        $runner->assertSame(1, (int) $row['Изменение'], 'Выданное «Изменение» сохранено');
        $runner->assertSame(0, (int) $row['Администрирование'], '«Администрирование» правкой не появилось');
        $runner->assertSame(0, (int) $row['Техобслуживание'], '«Техобслуживание» правкой не появилось');

        // Статус — с другой стороны: сохранение его не трогает, и только снятый «Учёт» его ставит.
        self::keepsStatus($runner, $musicians, $pdo, $group);

        // Чужое право правка не снимает: его не трогают, а не «оставляют как было» по описке.
        self::keepsForeignRight($runner, $musicians, $pdo, $group);

        // Занятое имя: у одного человека новое имя — имя другого. База такого не даёт.
        $runner->assertSame(false, $musicians->save($group, self::SURNAME, self::WITHOUT_PASSWORD, [
            'Фамилия' => self::SURNAME,
            'Имя' => self::WITH_PASSWORD,
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => '',
            'Телефон' => '',
            'Просмотр' => 1,
            'Изменение' => 0,
        ]), 'Переименование в занятое имя не проходит');
        $runner->assertSame(1, self::count($pdo, $group, self::WITHOUT_PASSWORD), 'И человек остаётся под своим именем');
        $runner->assertSame(false, self::taken($pdo, $group), 'В группе по-прежнему нет двух строк с одним именем');

        // Переименование вообще: правится ключ карточки, а не заводится новая строка.
        $runner->assertSame(true, $musicians->save($group, self::SURNAME, self::WITHOUT_PASSWORD, [
            'Фамилия' => self::SURNAME,
            'Имя' => self::WITHOUT_PASSWORD . 'ий',
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => '',
            'Телефон' => '',
            'Просмотр' => 1,
            'Изменение' => 0,
        ]), 'Человек переименовывается');
        $runner->assertSame(0, self::count($pdo, $group, self::WITHOUT_PASSWORD), 'Старого имени в группе не осталось');
        $runner->assertSame(1, self::count($pdo, $group, self::WITHOUT_PASSWORD . 'ий'), 'А новое — есть');
        $runner->assertSame(true, $musicians->save($group, self::SURNAME, self::WITHOUT_PASSWORD . 'ий', [
            'Фамилия' => self::SURNAME,
            'Имя' => self::WITHOUT_PASSWORD,
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => '',
            'Телефон' => '',
            'Просмотр' => 1,
            'Изменение' => 0,
        ]), 'И возвращается обратно: дальше проверка ищет его по прежнему имени');

        // Метка проверки возвращается на место: строка правки её затирала, а строка без метки —
        // чужая, и следующая проверка отказалась бы её убирать.
        $runner->assertSame(true, $musicians->save($group, self::SURNAME, self::ADDED, [
            'Фамилия' => self::SURNAME,
            'Имя' => self::ADDED,
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => '',
            'Телефон' => '',
            'Просмотр' => 1,
            'Изменение' => 0,
        ]), 'Метка проверки возвращается на место');
    }

    /**
     * Старшие права: их выдают с карточки человека, и ровно пять колонок из пяти (решения 84 и 86).
     *
     * Проверка смотрит с двух сторон: выданное появилось, снятое — снято, а всё, что карточке
     * не показано (младшие права, флаг «Учёт», ФИО), записью не тронуто вовсе. Это и есть §16
     * наоборот: строку списка правят со списка, старшие права — только с карточки, и каждый
     * экран читает одни поля из тех же пяти колонок.
     *
     * Строка берётся та же, на которой дальше стоит соседний случай (человек без пароля), и после
     * записи возвращается в исходное состояние: проверка идёт на копии, где половина случаев живёт
     * ровно на этой строке.
     */
    private static function rights(CheckRunner $runner, PDO $pdo, string $group): void
    {
        $runner->group('Экран «Музыканты»: старшие права');

        $musicians = new MusicianRepository($pdo);
        $before = $musicians->card($group, self::SURNAME, self::WITHOUT_PASSWORD);

        if ($before === null) {
            $runner->fail('Старшие права', 'человека для карточки в базе нет');

            return;
        }

        $musicians->saveRights($group, self::SURNAME, self::WITHOUT_PASSWORD, [
            Rights::ADMIN => 1,
            Rights::SERVICE => 0,
            Rights::VIEW_OTHER => 1,
            Rights::EDIT_OTHER => 1,
            Rights::ADMIN_OTHER => 0,
        ]);

        $after = $musicians->card($group, self::SURNAME, self::WITHOUT_PASSWORD);

        if ($after === null) {
            $runner->fail('Старшие права', 'после выдачи прав человека в базе нет');

            return;
        }

        $runner->assertSame(1, $after['Администрирование'], '«Администрирование» выдано карточкой');
        $runner->assertSame(0, $after['Техобслуживание'], 'И «Техобслуживание» снято ею же');
        $runner->assertSame(1, $after['ПросмотрЧужой'], '«ПросмотрЧужой» выдан');
        $runner->assertSame(1, $after['ИзменениеЧужой'], '«ИзменениеЧужой» выдан');
        $runner->assertSame(0, $after['АдминистрированиеЧужой'], 'А «АдминистрированиеЧужой» — нет');
        $runner->assertSame(
            $before['Просмотр'],
            $after['Просмотр'],
            'Младший «Просмотр» карточкой не тронут: его выдают со списка'
        );
        $runner->assertSame($before['Изменение'], $after['Изменение'], 'И «Изменение» — тоже');
        $runner->assertSame($before['Учёт'], $after['Учёт'], 'И флаг «Учёт» — тоже: он не право, а учёт');
        $runner->assertSame($before['Отчество'], $after['Отчество'], 'И ФИО: карточка старших прав человека не правит');

        // Возврат в исходное: следующему случаю строка нужна такой, какой её застали.
        $musicians->saveRights($group, self::SURNAME, self::WITHOUT_PASSWORD, [
            Rights::ADMIN => $before['Администрирование'],
            Rights::SERVICE => $before['Техобслуживание'],
            Rights::VIEW_OTHER => $before['ПросмотрЧужой'],
            Rights::EDIT_OTHER => $before['ИзменениеЧужой'],
            Rights::ADMIN_OTHER => $before['АдминистрированиеЧужой'],
        ]);

        $restored = $musicians->card($group, self::SURNAME, self::WITHOUT_PASSWORD);
        $runner->assertSame(
            $before['Техобслуживание'],
            $restored === null ? null : $restored['Техобслуживание'],
            'Права возвращены в исходное: соседнему случаю строка нужна такой, какой была'
        );
    }

    /**
     * Удаление человека: база отдаёт только того, за кем нет записей.
     */
    private static function removed(CheckRunner $runner, PDO $pdo, string $group): void
    {
        $runner->group('Экран «Музыканты»: удаление человека');

        $musicians = new MusicianRepository($pdo);

        $runner->assertSame(true, $musicians->remove($group, self::SURNAME, self::ADDED), 'Человек без записей убирается');
        $runner->assertSame(0, self::count($pdo, $group, self::ADDED), 'И его строки в группе нет');
        $runner->assertSame(false, $musicians->remove($group, self::SURNAME, self::ADDED), 'Второй раз убирать некого');

        if (!self::employ($pdo, $group, self::WITHOUT_PASSWORD)) {
            $runner->skip(
                'Человек с записями',
                'в копии нет ни одной строки «Занятость» — образца для записи о работе нет'
            );

            return;
        }

        $runner->assertSame(
            false,
            $musicians->remove($group, self::SURNAME, self::WITHOUT_PASSWORD),
            'Человек с записями не убирается: база держит его ключом ON DELETE RESTRICT (§9)'
        );
        $runner->assertSame(1, self::count($pdo, $group, self::WITHOUT_PASSWORD), 'И остаётся в группе');
        $runner->assertSame(
            0,
            self::count($pdo, $group, self::ADDED),
            'Убранный человек не вернулся: отказ у одного не задел другого'
        );
    }

    /**
     * Список статусов: он берётся из таблицы «Статусы», а не зашит в код.
     *
     * Экран «Музыканты» его больше не показывает — статус ставит день, а не строка списка
     * (решение 91); читает его форма правки дня. Сверка остаётся здесь затем, что заведение
     * человека этим экраном пишет статус «ОК», и без строки в таблице оно бы не прошло.
     */
    private static function statuses(CheckRunner $runner, PDO $pdo): void
    {
        $runner->group('Статусы: таблица «Статусы»');

        $statuses = (new MusicianRepository($pdo))->statuses();

        $runner->assertTrue($statuses !== [], 'Список статусов не пуст');
        $runner->assertTrue(in_array(self::OK, $statuses, true), 'Статус «ОК» в списке есть: его и пишет заведение');
        $runner->assertSame(count($statuses), count(array_unique($statuses)), 'Статусы в списке не повторяются');
        $runner->assertSame([], array_filter($statuses, static fn (string $status): bool => trim($status) === ''), 'Пустого статуса в списке нет');
        // Порядок — из базы, и он не алфавитный: «ОК» идёт первым, потому что `Статус` объявлен
        // перечислением, а `ORDER BY` по перечислению идёт по номеру значения, а не по буквам (§13,
        // п. 34). Тот же список тем же порядком печатает форма правки дня, и расходиться им незачем.
        // Поэтому сверяется состав, а не порядок: список — ровно содержимое таблицы «Статусы».
        $runner->assertSame(
            self::sorted(self::statusTable($pdo)),
            self::sorted($statuses),
            'Список статусов — содержимое таблицы «Статусы», а не выписанный в коде перечень'
        );
    }

    /**
     * Право «Администрирование», стоящее у человека в копии, правкой не снимается.
     *
     * Это и есть §16, проверенный с другой стороны: экран не выдаёт этих прав, но и не трогает их.
     * Если бы сохранение писало их нулями, администратор группы снял бы их у соседа — и наоборот,
     * мог бы выдать себе: ни того, ни другого в запрос сохранения нет.
     */
    private static function keepsForeignRight(
        CheckRunner $runner,
        MusicianRepository $musicians,
        PDO $pdo,
        string $group,
    ): void {
        $before = self::raw($pdo, $group, self::WITH_PASSWORD);

        if ($before === null) {
            $runner->fail('Чужое право', 'человека с администрированием в базе нет');

            return;
        }

        $runner->assertSame(1, (int) $before['Администрирование'], 'У второго человека право «Администрирование» стоит');

        $runner->assertSame(true, $musicians->save($group, self::SURNAME, self::WITH_PASSWORD, [
            'Фамилия' => self::SURNAME,
            'Имя' => self::WITH_PASSWORD,
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => 'почта@example.com',
            'Телефон' => '+7 000 000-00-00',
            'Просмотр' => 1,
            'Изменение' => 1,
        ]), 'Строка второго сохраняется');

        $after = self::raw($pdo, $group, self::WITH_PASSWORD);

        if ($after === null) {
            $runner->fail('Чужое право', 'после сохранения человека в базе нет');

            return;
        }

        $runner->assertSame(1, (int) $after['Администрирование'], 'Право «Администрирование» правкой не снято');
        $runner->assertSame(0, (int) $after['Техобслуживание'], 'И «Техобслуживание» правкой не выдано');
        $runner->assertSame('почта@example.com', (string) $after['Email'], 'Остальное строки сохранено как было');
        $runner->assertSame(
            (string) $before['Пароль'],
            (string) $after['Пароль'],
            'Пароль правкой строки не трогается: его пишет только выдача пароля'
        );
    }

    /**
     * Выдуманные люди в группе: один с паролем, один без, оба с меткой проверки.
     *
     * @param array<string, mixed> $sample
     */
    private static function people(PDO $pdo, array $sample, string $group): void
    {
        // Кто с паролем: строка выглядит так, как после выдачи пароля — bcrypt и ключ поиска.
        self::add($pdo, $sample, self::WITH_PASSWORD, $group, [
            'Пароль' => PasswordHash::hash(self::PASSWORD, self::COST),
            'ПарольПоиск' => PasswordHash::lookupKey(self::PASSWORD, self::SECRET),
            'Статус' => self::OK,
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => 'почта@example.com',
            'Телефон' => '+7 000 000-00-00',
            'Просмотр' => 1,
            'Изменение' => 1,
            'Администрирование' => 1,
            'Техобслуживание' => 0,
        ]);

        // Кто без пароля: пустая строка на месте пароля — так выглядит половина строк копии (§9).
        self::add($pdo, $sample, self::WITHOUT_PASSWORD, $group, [
            'Пароль' => '',
            'ПарольПоиск' => null,
            'Статус' => self::OK,
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => '',
            'Телефон' => '',
            'Просмотр' => 1,
            'Изменение' => 0,
            'Администрирование' => 0,
            'Техобслуживание' => 1,
        ]);
    }

    /**
     * Статус: сохранение его не трогает, а снятый «Учёт» — ставит «ОК» (решения 91 и 92).
     *
     * Статус ставит день, и ставить его строкой списка значило бы спорить с днём. Поэтому проверка
     * ставит человеку чужой статус прямо в базе и смотрит с двух сторон: сохранение с целым «Учётом»
     * его оставляет, сохранение со снятым — меняет на «ОК». Без первой стороны правка телефона
     * стирала бы статус, поставленный днём; без второй снятый с учёта оставался бы в отпуске,
     * а отпуск человеку уже никто не вписывает (решение 92, §13).
     */
    private static function keepsStatus(
        CheckRunner $runner,
        MusicianRepository $musicians,
        PDO $pdo,
        string $group,
    ): void {
        $other = self::otherStatus($musicians->statuses(), self::OK);

        if ($other === null) {
            $runner->skip('Статус при сохранении', 'в «Статусах» только «ОК» — другого статуса для проверки нет');

            return;
        }

        self::setStatus($pdo, $group, self::ADDED, $other);

        $runner->assertSame(true, $musicians->save($group, self::SURNAME, self::ADDED, [
            'Фамилия' => self::SURNAME,
            'Имя' => self::ADDED,
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => '',
            'Телефон' => '',
            'Просмотр' => 1,
            'Изменение' => 0,
        ]), 'Строка сохраняется с целым «Учётом»');

        $kept = self::raw($pdo, $group, self::ADDED);
        $keptStatus = $kept === null ? null : (string) $kept['Статус'];

        $runner->assertSame($other, $keptStatus, 'Статус сохранением не тронут: его ставит день, а не строка списка');

        self::setStatus($pdo, $group, self::ADDED, $other);

        $runner->assertSame(true, $musicians->save($group, self::SURNAME, self::ADDED, [
            'Фамилия' => self::SURNAME,
            'Имя' => self::ADDED,
            'Отчество' => self::MARK,
            'Учёт' => 0,
            'Email' => '',
            'Телефон' => '',
            'Просмотр' => 1,
            'Изменение' => 0,
        ]), 'Строка сохраняется со снятым «Учётом»');

        $dropped = self::raw($pdo, $group, self::ADDED);
        $droppedStatus = $dropped === null ? null : (string) $dropped['Статус'];

        $runner->assertSame(self::OK, $droppedStatus, 'Со снятым «Учётом» статус становится «ОК» (решение 92)');

        // Обратно это не работает: вернув учёт, статус остаётся тем, что был.
        $runner->assertSame(true, $musicians->save($group, self::SURNAME, self::ADDED, [
            'Фамилия' => self::SURNAME,
            'Имя' => self::ADDED,
            'Отчество' => self::MARK,
            'Учёт' => 1,
            'Email' => '',
            'Телефон' => '',
            'Просмотр' => 1,
            'Изменение' => 0,
        ]), 'Учёт возвращён');

        $back = self::raw($pdo, $group, self::ADDED);
        $backStatus = $back === null ? null : (string) $back['Статус'];

        $runner->assertSame(self::OK, $backStatus, 'А обратно статус не возвращается: «ОК» остаётся «ОК» — правило работает в одну сторону');
    }

    /**
     * Записать человеку статус прямо в базе: так проверка подаёт строку такой, будто статус
     * поставил день, — минуя экран, который его и не правит.
     */
    private static function setStatus(PDO $pdo, string $group, string $name, string $status): void
    {
        $statement = $pdo->prepare(
            'UPDATE Музыканты SET Статус = ? WHERE Фамилия = ? AND Имя = ? AND Инструмент = ?'
        );
        $statement->execute([$status, self::SURNAME, $name, $group]);
    }

    /**
     * Записать выдуманного человека: колонки берутся из образца, подменяется только то, что нужно.
     *
     * Так же устроены проверки входа (`AuthChecks::add`): схема копии — не наша, и перечислять её
     * колонки списком значило бы сломать проверку от чужой правки схемы.
     *
     * @param array<string, mixed> $sample
     * @param array<string, mixed> $override
     */
    private static function add(PDO $pdo, array $sample, string $name, string $group, array $override): void
    {
        $override = $override + [
            'Фамилия' => self::SURNAME,
            'Имя' => $name,
            'Инструмент' => $group,
        ];

        $columns = self::columns($pdo, 'Музыканты');
        $values = [];

        foreach ($columns as $column) {
            $values[] = array_key_exists($column, $override) ? $override[$column] : ($sample[$column] ?? null);
        }

        $statement = $pdo->prepare(
            'INSERT INTO Музыканты (`' . implode('`, `', $columns) . '`) VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')'
        );
        $statement->execute($values);
    }

    /**
     * Записать человеку одну строку о работе — копией первой строки «Занятость».
     *
     * Ничего своего здесь не выдумывается: у записи о работе есть колонки, которых проверка знать
     * не обязана (нормы, часы, оплата), а строка копии — законный их образец. Нужен этой проверке
     * ровно один факт: за человеком стоит запись, и потому база его не отдаёт.
     *
     * @return bool false, если образца нет: тогда случай не проверяется, а пропускается с причиной
     */
    private static function employ(PDO $pdo, string $group, string $name): bool
    {
        $statement = $pdo->query('SELECT * FROM Занятость LIMIT 1');

        if ($statement === false) {
            return false;
        }

        /** @var array<string, mixed>|false $sample */
        $sample = $statement->fetch();

        if ($sample === false) {
            return false;
        }

        $override = [
            'Фамилия' => self::SURNAME,
            'Имя' => $name,
            'Инструмент' => $group,
            'Дата' => self::EMPLOYMENT_DATE,
            'Время' => 60,
            'Оплата' => 0,
        ];

        $columns = self::columns($pdo, 'Занятость');
        $values = [];

        foreach ($columns as $column) {
            $values[] = array_key_exists($column, $override) ? $override[$column] : ($sample[$column] ?? null);
        }

        $insert = $pdo->prepare(
            'INSERT INTO Занятость (`' . implode('`, `', $columns) . '`) VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')'
        );

        return $insert->execute($values);
    }

    /**
     * Убрать за собой всё, что проверка могла оставить: записи о работе, входы и самих людей.
     *
     * Порядок обратный тому, каким они заводились: сначала то, что держит человека ключом
     * (`ON DELETE RESTRICT`), потом сам человек. Входы убираются потому, что строка «Authentication»
     * ссылается на человека ключом, и пережить его ей нечем.
     */
    private static function clear(PDO $pdo, string $group): void
    {
        foreach (['Занятость', 'Корректировка'] as $table) {
            $statement = $pdo->prepare(
                'DELETE FROM ' . $table . ' WHERE Фамилия = ? AND Инструмент = ?'
            );
            $statement->execute([self::SURNAME, $group]);
        }

        $statement = $pdo->prepare('DELETE FROM Authentication WHERE Фамилия = ? AND Инструмент = ?');
        $statement->execute([self::SURNAME, $group]);

        $statement = $pdo->prepare('DELETE FROM Музыканты WHERE Фамилия = ? AND Инструмент = ?');
        $statement->execute([self::SURNAME, $group]);
    }

    /**
     * Строка человека, как она лежит в базе: так проверяется то, что записано, а не то, что прочитано.
     *
     * @return array<string, mixed>|null
     */
    private static function raw(PDO $pdo, string $group, string $name): ?array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM Музыканты WHERE Фамилия = ? AND Имя = ? AND Инструмент = ?'
        );
        $statement->execute([self::SURNAME, $name, $group]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Сколько строк с этим именем в группе: ключ карточки — фамилия, имя и группа.
     */
    private static function count(PDO $pdo, string $group, string $name): int
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) AS N FROM Музыканты WHERE Фамилия = ? AND Имя = ? AND Инструмент = ?'
        );
        $statement->execute([self::SURNAME, $name, $group]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return is_array($row) ? (int) $row['N'] : 0;
    }

    /**
     * Есть ли в копии чужой человек с выдуманной фамилией — тот, чьи строки трогать нельзя.
     *
     * Признак свой — метка в отчестве (решение 71: старые строки не удаляются, и человек с этой
     * фамилией в копии может быть). Увидев такого, проверка не делает ничего: своя база ей
     * не принадлежит.
     */
    private static function strangers(PDO $pdo): int
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) AS N FROM Музыканты WHERE Фамилия = ? AND (Отчество IS NULL OR Отчество <> ?)'
        );
        $statement->execute([self::SURNAME, self::MARK]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return is_array($row) ? (int) $row['N'] : 0;
    }

    /**
     * Двух строк с одним именем в группе быть не может: это ключ карточки.
     */
    private static function taken(PDO $pdo, string $group): bool
    {
        $statement = $pdo->prepare(
            'SELECT Имя FROM Музыканты WHERE Фамилия = ? AND Инструмент = ? GROUP BY Имя HAVING COUNT(*) > 1'
        );
        $statement->execute([self::SURNAME, $group]);

        return $statement->fetch() !== false;
    }

    /**
     * Человек из чужой группы — тот, кого экран видеть не должен.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function foreign(PDO $pdo, string $group): ?array
    {
        $statement = $pdo->prepare(
            'SELECT Фамилия, Имя FROM Музыканты WHERE Инструмент <> ? ORDER BY Фамилия, Имя LIMIT 1'
        );
        $statement->execute([$group]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        if ($row === false) {
            return null;
        }

        return [(string) $row['Фамилия'], (string) $row['Имя']];
    }

    /**
     * Образец строки: колонки таблицы — из него же, поэтому схему копии проверка не знает.
     *
     * @return array<string, mixed>|null
     */
    private static function sample(PDO $pdo): ?array
    {
        $statement = $pdo->query('SELECT * FROM Музыканты ORDER BY Фамилия, Имя, Инструмент LIMIT 1');

        if ($statement === false) {
            return null;
        }

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Колонки таблицы — по порядку, как они объявлены.
     *
     * @return list<string>
     */
    private static function columns(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION'
        );
        $statement->execute([$table]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $columns = [];
        foreach ($rows as $row) {
            $columns[] = (string) $row['COLUMN_NAME'];
        }

        return $columns;
    }

    /**
     * Фамилия и имя каждой строки — то, чем строки сравниваются между чтениями.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function names(array $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            $names[] = [(string) $row['Фамилия'], (string) $row['Имя']];
        }

        return $names;
    }

    /**
     * Фамилии и имена по алфавиту — для сверки состава там, где у двух экранов разный порядок.
     *
     * У формы дня он свой (по фамилии и имени), у списка «Музыканты» — свой («Учёт» вперёд,
     * решение 93). Сверяется поэтому состав, а не порядок: те же люди, только расставленные
     * по-разному.
     *
     * @param list<array{0: string, 1: string}> $names
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function byAlphabet(array $names): array
    {
        $sorted = $names;
        sort($sorted);

        return $sorted;
    }

    /**
     * Строка человека с этим именем — или null, если такого в списке нет.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>|null
     */
    private static function find(array $rows, string $name): ?array
    {
        foreach ($rows as $row) {
            if ((string) $row['Фамилия'] === self::SURNAME && (string) $row['Имя'] === $name) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Статус, отличный от «ОК»: на нём проверяется, что сохранение статус не трогает (решение 91).
     *
     * @param list<string> $statuses
     */
    private static function otherStatus(array $statuses, string $status): ?string
    {
        foreach ($statuses as $candidate) {
            if ($candidate !== $status) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Содержимое таблицы «Статусы» — то, откуда экран берёт список статусов.
     *
     * @return list<string>
     */
    private static function statusTable(PDO $pdo): array
    {
        $statement = $pdo->query('SELECT Статус FROM Статусы');

        if ($statement === false) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $statuses = [];
        foreach ($rows as $row) {
            $statuses[] = (string) $row['Статус'];
        }

        return $statuses;
    }

    /**
     * Список по алфавиту — чтобы сверять состав там, где порядок задаёт база, а не код.
     *
     * @param list<string> $statuses
     *
     * @return list<string>
     */
    private static function sorted(array $statuses): array
    {
        $sorted = $statuses;
        sort($sorted);

        return $sorted;
    }

    /**
     * Выполнить случай: беда внутри него — это его непройденность, а не конец остальным.
     *
     * @param callable(): void $body
     */
    private static function attempt(CheckRunner $runner, string $name, callable $body): void
    {
        try {
            $body();
        } catch (Throwable $e) {
            $runner->fail($name, 'не проверено: ' . $e->getMessage());
        }
    }

    /**
     * Случаи без базы: они не выполнялись, и это сказано причиной, а не молчанием.
     */
    private static function skipAll(CheckRunner $runner, string $reason): void
    {
        $runner->group('Экран «Музыканты»: заведение человека');
        $runner->skip('Заведение человека', $reason);
        $runner->group('Экран «Музыканты»: строки группы');
        $runner->skip('Строки группы', $reason);
        $runner->group('Экран «Музыканты»: сохранение строки');
        $runner->skip('Сохранение строки', $reason);
        $runner->group('Экран «Музыканты»: старшие права');
        $runner->skip('Старшие права', $reason);
        $runner->group('Экран «Музыканты»: удаление человека');
        $runner->skip('Удаление человека', $reason);
        $runner->group('Статусы: таблица «Статусы»');
        $runner->skip('Список статусов', $reason);
    }
}
