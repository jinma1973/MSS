<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Auth\Rights;
use App\Domain\Auth\User;
use App\Http\Middleware\DevGateway;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MetaRepository;
use App\Infrastructure\Database\UserRepository;
use App\Support\Security\Csrf;
use App\Support\Security\PasswordHash;
use App\Support\Session\Identity;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;
use ValueError;

/**
 * Проверки входа, прав и сессии: пункты 8–16 плана (sql-layer/11), решения 57–69 записки §10.
 *
 * Проверяется не «вход вообще», а те места, где ошибка стоит дорого и где её не видно ни на одном
 * экране: ключ поиска и перебор, старый хэш в двух вариантах кодировки, пара людей с одним паролем,
 * пустой пароль, права и охват групп, содержимое сессии, отметка от подделки, строка журнала,
 * закрытая база. Каждый случай собран по ветви решения, а не по таблице.
 *
 * Правила записаны здесь ЗАНОВО — своим счётом и своими словами: длина ключа, число вариантов
 * старого хэша, шесть знаков у выданного пароля, состав сессии. Проверка, которая зовёт тот же
 * PasswordHash и сверяет его ответ с его же ответом, осталась бы зелёной при любой ошибке в нём;
 * проверка, которая повторяет правило, ломается вместе с ним.
 *
 * Контроллер входа и проверка прав через точку входа здесь НЕ зовутся: они отвечают заголовком
 * Location, меняют номер сессии и закрывают соединение — проверка, зовущая их, уводила бы браузер
 * со страницы /_tests, а её ответ зависел бы от того, кто её открыл. Случаи проверяют то, из чего
 * контроллер собран: PasswordHash, UserRepository, Identity, Csrf и шаблон формы.
 *
 * Часть случаев — на выдуманных людях в копии базы: строка со старым хэшем, строка без пароля
 * и пара людей с одним паролем есть в копии не всегда, а собрать их на настоящих людях значило бы
 * менять пароли живым. Выдуманная фамилия одна («Цехпроверкин») и с отчеством-меткой, так что
 * за собой убирается всё, что заведено, — и в любом случае, даже если случай упал. Если в копии
 * уже есть человек с такой фамилией, проверка ничего не трогает и честно пропускается.
 *
 * Без базы выдуманные случаи и разметка выполняются, а случаи на копии помечаются пропущенными:
 * страница /_tests должна открываться и там, где копии нет.
 */
final class AuthChecks
{
    /**
     * Выдуманная фамилия. Одна на все выдуманные строки, чтобы уборка была по одному условию.
     */
    private const SURNAME = 'Цехпроверкин';

    /**
     * Отчество-метка: по нему видно, что строка наша, и по нему же строка убирается.
     */
    private const MARK = 'Автопроверка';

    /**
     * Секрет ключа поиска — свой, а не из настроек: проверка не должна зависеть от того, задан ли
     * секрет на этой копии. Второй секрет нужен, чтобы увидеть, что при смене секрета ключи другие.
     */
    private const SECRET = 'секрет-проверки';
    private const OTHER_SECRET = 'секрет-проверки-другой';

    /**
     * Стоимость bcrypt в проверках. Та же, что умолчанием в настройках: ниже — проверка ничего
     * не доказывала бы, выше — прогон стоял бы секундами на ровном месте.
     */
    private const COST = 10;

    /**
     * Пароли выдуманных людей.
     */
    private const PASSWORD = 'Пароль1';
    private const TWIN = 'Пароль2';
    private const MISSING = 'Пароль3';

    /**
     * Имена выдуманных людей: по одному на каждый случай поиска. Все с одной фамилией и разными
     * именами — так же, как ищет сама база (Фамилия, Имя, Инструмент).
     */
    private const BY_KEY = 'Аарон';        // строка в новом виде: bcrypt и ключ поиска
    private const BY_HASH = 'Борис';       // строка со старым md5
    private const BY_OTHER_HASH = 'Виктор'; // тот же пароль, но хэш от другой кодировки
    private const NO_PASSWORD = 'Галина';  // пароля нет вовсе

    /**
     * Права выдуманного человека: «Просмотр» и «Изменение» есть, «Техобслуживание» нет. Так видно,
     * что права читаются из той же строки, что и человек, и что чужого права у него не появилось.
     *
     * Три «чужих» права здесь не заданы нарочно: их колонок в строке нет вовсе, и берут они своё
     * умолчание у схемы — так выглядит строка на копии до применения блока 7 §9 (решение 84).
     */
    private const RIGHTS = ['Просмотр' => 1, 'Изменение' => 1, 'Администрирование' => 0, 'Техобслуживание' => 0];

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        self::password($runner);
        self::rights($runner);
        self::session($runner);

        try {
            self::form($runner);
        } catch (Throwable $e) {
            $runner->fail('Форма входа', 'разметка не собрана: ' . $e->getMessage());
        }

        try {
            self::animation($runner);
        } catch (Throwable $e) {
            $runner->fail('Анимация экрана входа', 'скрипт и разметка не сверены: ' . $e->getMessage());
        }

        if ($pdo === null) {
            self::skipAll($runner, 'нет соединения с базой');

            return;
        }

        try {
            self::base($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Вход по строке музыканта в копии', 'не проверено: ' . $e->getMessage());
        }
    }

    /**
     * Случаи на копии базы: поиск строки, журнал, закрытая база.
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

        // Сначала чужие строки с нашей фамилией: если они есть, проверка не трогает ничего. Только
        // после этого — уборка за прошлым прогоном, который мог не дойти до конца.
        if (self::strangers($pdo) > 0) {
            self::skipAll($runner, 'в копии есть человек с фамилией «' . self::SURNAME . '» — его строки проверка не трогает');

            return;
        }

        self::clear($pdo);

        try {
            self::people($pdo, $group, $sample);
        } catch (Throwable $e) {
            self::skipAll($runner, 'выдуманные строки не завелись: ' . $e->getMessage());
            self::clear($pdo);

            return;
        }

        try {
            try {
                self::search($runner, $pdo, $group);
            } catch (Throwable $e) {
                $runner->fail('Поиск строки по паролю', 'не проверено: ' . $e->getMessage());
            }

            try {
                self::journal($runner, $pdo, $group);
            } catch (Throwable $e) {
                $runner->fail('Строка журнала и адрес в ней', 'не проверено: ' . $e->getMessage());
            }

            try {
                self::switch($runner, $pdo);
            } catch (Throwable $e) {
                $runner->fail('Переключатель техобслуживания', 'не проверено: ' . $e->getMessage());
            }
        } finally {
            self::clear($pdo);
        }
    }

    /**
     * Все случаи на копии пропускаются с одной причиной.
     */
    private static function skipAll(CheckRunner $runner, string $reason): void
    {
        $runner->group('Вход: строка музыканта в копии');
        $runner->skip('Поиск строки по паролю', $reason);

        $runner->group('Вход: журнал и адрес в нём');
        $runner->skip('Строка журнала', $reason);

        $runner->group('Вход: закрытая база');
        $runner->skip('Переключатель техобслуживания', $reason);
    }

    // ── Пароль и ключ поиска ──────────────────────────────────────────────────────────────────

    /**
     * Пароль и ключ поиска: решения 57–58, 60, 63, 66.
     */
    private static function password(CheckRunner $runner): void
    {
        $runner->group('Вход: пароль и ключ поиска');

        // Ключ поиска — шестьдесят четыре знака шестнадцатеричного sha256, ровно по ширине колонки
        // «ПарольПоиск». Считается он от пароля и секрета: секрет и держит уникальность ключа,
        // поэтому сменился секрет — ключи у всех строк стали другими, и вход идёт перебором (58).
        $key = PasswordHash::lookupKey(self::PASSWORD, self::SECRET);
        $runner->assertSame(64, strlen($key), 'ключ поиска — 64 знака, по ширине колонки');
        $runner->assertSame(1, preg_match('/^[0-9a-f]{64}$/', $key), 'ключ поиска — шестнадцатеричный');
        $runner->assertSame($key, PasswordHash::lookupKey(self::PASSWORD, self::SECRET), 'тот же пароль и секрет — тот же ключ');
        $runner->assertTrue(PasswordHash::lookupKey(self::TWIN, self::SECRET) !== $key, 'другой пароль — другой ключ');
        $runner->assertTrue(PasswordHash::lookupKey(self::PASSWORD, self::OTHER_SECRET) !== $key, 'сменился секрет — ключ другой');
        $runner->assertSame('', PasswordHash::lookupKey(self::PASSWORD, ''), 'без секрета ключа нет: остаётся перебор');

        // Выдача пароля — словами v2: шесть знаков, и в наборе нет большой «I» и маленькой «l»,
        // чтобы выданный пароль нельзя было прочитать двумя способами (решение 63).
        $issued = PasswordHash::issue();
        $runner->assertSame(PasswordHash::LENGTH, strlen($issued), 'выданный пароль — шесть знаков');
        $runner->assertSame(0, preg_match('/[Il]/', $issued), 'в выданном пароле нет большой «I» и маленькой «l»');
        $runner->assertTrue($issued !== PasswordHash::issue(), 'две выдачи подряд не совпадают');

        // Старый хэш — md5: тридцать два знака, регистр не важен (v2 писала строчными).
        $old = md5(self::PASSWORD);
        $runner->assertSame(true, PasswordHash::isOld($old), 'md5 из 32 знаков — старый хэш');
        $runner->assertSame(true, PasswordHash::isOld(strtoupper($old)), 'заглавными — тоже старый хэш');
        $runner->assertSame(false, PasswordHash::isOld(str_repeat('a', 31)), 'тридцать один знак — не старый хэш');
        $runner->assertSame(false, PasswordHash::isOld(''), 'пустая строка — не старый хэш');
        $runner->assertSame(false, PasswordHash::isOld(PasswordHash::hash(self::PASSWORD, self::COST)), 'bcrypt — не старый хэш');

        // Старый вход искал строку по хэшу и принимал оба варианта кодировки: `utf8_encode` стоял
        // в генераторе паролей, а пароль, набранный руками, преобразования не проходил (66).
        $candidates = PasswordHash::oldCandidates(self::PASSWORD);
        $encoded = md5(mb_convert_encoding(self::PASSWORD, 'UTF-8', 'ISO-8859-1'));

        $runner->assertSame([$old, $encoded], $candidates, 'вариантов два: md5 как есть и md5 от преобразованной строки');
        $runner->assertTrue($old !== $encoded, 'варианты разные: в пароле есть кириллица');
        $runner->assertSame(true, PasswordHash::matches($old, self::PASSWORD), 'пароль подходит к своему старому хэшу');
        $runner->assertSame(true, PasswordHash::matches($encoded, self::PASSWORD), 'и к старому хэшу от преобразованной строки');
        $runner->assertSame(true, PasswordHash::matches(strtoupper($old), self::PASSWORD), 'старый хэш заглавными тоже подходит');
        $runner->assertSame(false, PasswordHash::matches($old, self::TWIN), 'чужой пароль к старому хэшу не подходит');

        // bcrypt: шестьдесят знаков, своя соль у каждой записи.
        $hash = PasswordHash::hash(self::PASSWORD, self::COST);
        $runner->assertSame(60, strlen($hash), 'bcrypt — 60 знаков');
        $runner->assertSame(true, PasswordHash::matches($hash, self::PASSWORD), 'bcrypt подходит своему паролю');
        $runner->assertSame(false, PasswordHash::matches($hash, self::TWIN), 'bcrypt не подходит чужому паролю');
        $runner->assertTrue($hash !== PasswordHash::hash(self::PASSWORD, self::COST), 'две записи одного пароля разные: соль своя');

        // Стоимость приходит из настроек, а настройки правятся руками: границы держит сам класс.
        // Нижняя граница проверяется делом — стоимость 4 считается мгновенно, — и та же функция
        // прижимает оба конца, так что границы держатся одним правилом.
        $runner->assertSame(4, password_get_info(PasswordHash::hash(self::PASSWORD, 0))['options']['cost'], 'стоимость ниже 4 — берётся 4');
        $runner->assertSame(4, password_get_info(PasswordHash::hash(self::PASSWORD, -9))['options']['cost'], 'стоимость с минусом — тоже 4');

        // Значение ниже верхней границы проходит как есть — это видно по самой записи.
        $runner->assertSame(12, password_get_info(PasswordHash::hash(self::PASSWORD, 12))['options']['cost'], 'стоимость ниже границы берётся как есть');

        // А верхняя граница делом не проверяется, и это не лень: `password_hash` со стоимостью 31
        // считался бы в два миллиона раз дольше стоимости 10 — больше суток. Так проверка и повисла
        // 10.12.2026: прогон встал намертво ровно на этом месте. Стоимость 31 остаётся непроверенной
        // в отчёте — с причиной, а не молча.
        $runner->skip('Стоимость выше 31', 'стоимость 31 — это больше суток счёта: граница не проверяется делом, только чтением класса');

        // Зато видно, почему граница нужна: PHP сам не принимает стоимость за границами, и без
        // прижатия выдача пароля упала бы на настройках, поправленных руками.
        $runner->assertThrows(
            ValueError::class,
            static fn (): string => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 32]),
            'PHP не принимает стоимость выше 31'
        );
        $runner->assertThrows(
            ValueError::class,
            static fn (): string => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 3]),
            'PHP не принимает стоимость ниже 4'
        );

        // Перехэш: старый хэш и дешёвый bcrypt переписываются, свежий — нет (решение 58).
        $runner->assertSame(true, PasswordHash::needsRehash($old, self::COST), 'старый хэш переписывается');
        $runner->assertSame(true, PasswordHash::needsRehash(PasswordHash::hash(self::PASSWORD, 4), self::COST), 'дешёвый bcrypt переписывается');
        $runner->assertSame(false, PasswordHash::needsRehash($hash, self::COST), 'свежий bcrypt не переписывается');

        // Пустой пароль не подходит ни к чему. Так шестнадцать строк копии с пустым паролем
        // не пускают никого, и так же не пускает пустое поле формы (решение 60).
        $runner->assertSame(false, PasswordHash::matches('', self::PASSWORD), 'пустая строка в базе не пускает никого');
        $runner->assertSame(false, PasswordHash::matches($old, ''), 'пустое поле формы не подходит ни к чему');
        $runner->assertSame(false, PasswordHash::matches(md5(''), ''), 'пустой пароль не подходит и к своему старому хэшу');
        $runner->assertSame(false, PasswordHash::matches(PasswordHash::hash('', self::COST), ''), 'и к своему bcrypt');
    }

    // ── Права и охват групп ──────────────────────────────────────────────────────────────────

    /**
     * Права и охват групп: решения 67, 83, 84 и 85 (кто какие группы видит — §16).
     *
     * Право и группа спрашиваются **одним** вопросом — `covers(право, группа, своя группа)`: здесь
     * же видно, почему их нельзя спрашивать порознь. «Своя группа без права» и «право без группы» —
     * ровно те два ответа, ради которых этот вопрос и заведён (решение 83).
     */
    private static function rights(CheckRunner $runner): void
    {
        $runner->group('Вход: права и охват групп');

        // Права приходят из строки базы по одному на каждое право; незаданное право — нет.
        // «Чужих» колонок в строке три, и читаются они так же, как четыре соседних (решение 84).
        $viewer = Rights::fromRow([
            'Просмотр' => 1,
            'Изменение' => 0,
            'Администрирование' => '0',
            'Техобслуживание' => null,
            'ПросмотрЧужой' => '1',
            'ИзменениеЧужой' => null,
            'АдминистрированиеЧужой' => 0,
        ]);

        $runner->assertSame(true, $viewer->has(Rights::VIEW), '«Просмотр» из строки прочитан');
        $runner->assertSame(false, $viewer->has(Rights::EDIT), 'нуля в строке хватает, чтобы права не было');
        $runner->assertSame(false, $viewer->has(Rights::ADMIN), 'строка «0» — тоже нет права');
        $runner->assertSame(false, $viewer->has(Rights::SERVICE), 'пустое значение — права нет');
        $runner->assertSame(true, $viewer->has(Rights::VIEW_OTHER), '«чужой просмотр» читается из своей колонки');
        $runner->assertSame(false, $viewer->has(Rights::EDIT_OTHER), 'пустая «чужая» колонка — права нет');
        $runner->assertSame(false, $viewer->has(Rights::ADMIN_OTHER), 'ноль в «чужой» колонке — тоже нет права');
        $runner->assertSame(
            [Rights::VIEW, Rights::VIEW_OTHER],
            $viewer->names(),
            'перечислены только имеющиеся права, в порядке колонок таблицы'
        );

        // Права называются теми же словами, что колонки «Музыкантов»: своих имён у них нет.
        $runner->assertSame('Просмотр', Rights::VIEW, 'право просмотра — «Просмотр»');
        $runner->assertSame('Изменение', Rights::EDIT, 'право изменения — «Изменение»');
        $runner->assertSame('Администрирование', Rights::ADMIN, 'право администрирования — «Администрирование»');
        $runner->assertSame('Техобслуживание', Rights::SERVICE, 'право техобслуживания — «Техобслуживание»');
        $runner->assertSame('ПросмотрЧужой', Rights::VIEW_OTHER, 'право просмотра чужой группы — «ПросмотрЧужой»');
        $runner->assertSame('ИзменениеЧужой', Rights::EDIT_OTHER, 'право изменения чужой группы — «ИзменениеЧужой»');
        $runner->assertSame(
            'АдминистрированиеЧужой',
            Rights::ADMIN_OTHER,
            'право администрирования чужой группы — «АдминистрированиеЧужой»'
        );

        $full = Rights::fromRow([
            'Просмотр' => 1, 'Изменение' => 1, 'Администрирование' => 1, 'Техобслуживание' => 1,
            'ПросмотрЧужой' => 1, 'ИзменениеЧужой' => 1, 'АдминистрированиеЧужой' => 1,
        ]);
        $runner->assertSame(true, $full->has(Rights::SERVICE), 'старшее право читается');
        $runner->assertSame(true, $full->has(Rights::EDIT_OTHER), 'и «чужие» права читаются');
        $runner->assertSame(7, count($full->names()), 'перечислены все семь');

        // Строка без «чужих» колонок — так выглядит копия до применения блока 7 §9: три «чужих»
        // права просто отсутствуют, и прогон на такой копии обязан идти дальше, а не падать.
        $old = Rights::fromRow(self::RIGHTS);
        $runner->assertSame(false, $old->has(Rights::VIEW_OTHER), 'без «чужой» колонки права нет');
        $runner->assertSame(
            [Rights::VIEW, Rights::EDIT],
            $old->names(),
            'и перечисляются только те права, что есть в строке'
        );

        // Охват: «Техобслуживание» покрывает и право, и группу, «чужое» право заменяет своё, а не
        // добавляется к нему, и ни одно право не даёт другого (решения 84 и 85). Первый довод —
        // право маршрута, второй — группа страницы, третий — своя группа человека.
        $own = Rights::fromRow(['Просмотр' => 1]);
        $runner->assertSame(true, $own->covers(Rights::VIEW, 'Скрипка', 'Скрипка'), 'своя группа — своим правом');
        $runner->assertSame(false, $own->covers(Rights::VIEW, 'Альт', 'Скрипка'), 'чужую группу своё право не открывает');
        $runner->assertSame(
            false,
            $own->covers(Rights::EDIT, 'Скрипка', 'Скрипка'),
            'одно право не даёт другого: «Просмотр» не пускает править'
        );
        $runner->assertSame(
            false,
            $own->covers(Rights::ADMIN, 'Скрипка', 'Скрипка'),
            'и «Администрирования» не даёт'
        );
        $runner->assertSame(
            false,
            $own->covers(Rights::VIEW, '', 'Скрипка'),
            'группа страницы не названа — права на неё не выдают'
        );
        $runner->assertSame(
            false,
            $own->covers(Rights::VIEW, '', ''),
            'а у человека без группы не названо ни то, ни другое'
        );

        // «Чужое» право — не добавка к своему, а его замена: у кого только оно, тот свою группу
        // не видит этим правом вовсе (решение 84). Проверяется это на человеке без своего права.
        $foreign = Rights::fromRow(['ПросмотрЧужой' => 1]);
        $runner->assertSame(true, $foreign->covers(Rights::VIEW, 'Альт', 'Скрипка'), '«чужой просмотр» открывает чужую группу');
        $runner->assertSame(
            false,
            $foreign->covers(Rights::VIEW, 'Скрипка', 'Скрипка'),
            'и не открывает свою: «чужое» право заменяет своё, а не добавляется к нему'
        );
        $runner->assertSame(
            false,
            $foreign->covers(Rights::EDIT, 'Альт', 'Скрипка'),
            '«ПросмотрЧужой» не даёт править: одно право из другого не следует'
        );

        // Старшинство «Техобслуживания» (решение 85, уточняет решение 74): им одним покрыты
        // и право маршрута, и любая группа — иначе первый администратор не выдал бы себе прав сам.
        $service = Rights::fromRow(['Техобслуживание' => 1]);
        $runner->assertSame(true, $service->covers(Rights::ADMIN, 'Альт', 'Скрипка'), '«Техобслуживание» покрывает и право, и чужую группу');
        $runner->assertSame(true, $service->covers(Rights::VIEW, 'Скрипка', 'Скрипка'), 'в том числе своё право и свою группу');
        $runner->assertSame(true, $service->covers(Rights::ADMIN, '', 'Скрипка'), 'и пустое имя группы: оно и так на все группы');

        // Группы сравниваются как строки базы: лишний пробел — уже чужая группа.
        $runner->assertSame(false, $own->covers(Rights::VIEW, ' Скрипка ', 'Скрипка'), 'охват сверяется точно, а не «похоже»');
        $runner->assertSame(false, $own->covers(Rights::VIEW, 'Скрипка', ' Скрипка '), 'и своя группа сверяется точно');

        // Без прав вход закрыт правом, а не группой: `covers()` отвечает и про право, и про группу
        // сразу (решение 83). Раньше здесь стояло выдуманное правило «своя группа покрыта и без
        // прав» — прогон 10.12.2026 и был про него.
        $none = new Rights(false, false, false, false);
        $runner->assertSame(false, $none->has(Rights::VIEW), 'без прав нет и просмотра');
        $runner->assertSame([], $none->names(), 'у пустых прав нечего перечислить');
        $runner->assertSame(false, $none->covers(Rights::VIEW, 'Скрипка', 'Скрипка'), 'своей группы мало: без права вход закрыт');
        $runner->assertSame(false, $none->covers(Rights::VIEW, 'Альт', 'Скрипка'), 'и чужой группы — тоже');

        // Чужое имя права — ошибка в коде, а не «права нет»: молча возвращать «нет» значило бы
        // прятать опечатку до того дня, когда она станет дырой. В охвате — так же, и с двух сторон.
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): bool => $full->has('Правка'),
            'чужое имя права — ошибка в коде, а не отказ'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): bool => $own->covers('Правка', 'Скрипка', 'Скрипка'),
            'и в охвате опечатка в праве видна сразу, а не превращается в отказ'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): bool => $own->covers('Правка', 'Альт', 'Скрипка'),
            'опечатка в праве видна и на чужой группе'
        );
        // «ТехобслуживаниеЧужого» не бывает: оно и так на все группы. Маршрут, спросивший его,
        // придумал право, которого нет, — и это видно ошибкой, а не тихим «да».
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): bool => $own->covers(Rights::SERVICE, 'Альт', 'Скрипка'),
            'у «Техобслуживания» чужого права нет: такого маршрута быть не может'
        );

        // Человек: три колонки личности, права из той же строки и тот же вопрос об охвате — свою
        // группу подставляет сам человек, второго места, где она берётся, не заводится.
        $user = new User(self::SURNAME, self::BY_KEY, 'Скрипка', $viewer);
        $runner->assertSame(self::SURNAME, $user->surname(), 'фамилия человека');
        $runner->assertSame(self::BY_KEY, $user->name(), 'имя человека');
        $runner->assertSame(self::SURNAME . ' ' . self::BY_KEY, $user->fullName(), 'подпись человека — «Фамилия Имя»');
        $runner->assertSame('Скрипка', $user->group(), 'группа человека — своя');
        // Сами объекты прав сравнивать нельзя: `assertSame` — это `===`, а два разных объекта
        // одного класса им не равны; вдобавок прогонщик показывает значение через `(string)` и на
        // объекте без `__toString` падает сам — страница проверок отвечала 500 вместо показа
        // случая (10.12.2026). Сверяется то, что видно: перечень имён.
        $runner->assertSame($viewer->names(), $user->rights()->names(), 'права человека — те же, что прочитаны из строки');
        $runner->assertSame(true, $user->can(Rights::VIEW), 'право спрашивается у человека');
        $runner->assertSame(false, $user->can(Rights::EDIT), 'и чужого права у него нет');
        $runner->assertSame(true, $user->covers(Rights::VIEW, 'Скрипка'), 'своя группа — своим правом');
        $runner->assertSame(true, $user->covers(Rights::VIEW, 'Альт'), 'чужая — «чужим»: оно у него тоже есть');
        $runner->assertSame(false, $user->covers(Rights::EDIT, 'Скрипка'), 'править свою группу ему нечем: «Изменения» не выдано');
        $runner->assertSame(false, $user->covers(Rights::EDIT, 'Альт'), 'и чужую — тоже: «ИзменениеЧужой» не выдано');
    }

    // ── Сессия и подделка запроса ────────────────────────────────────────────────────────────

    /**
     * Сессия, личность и отметка от подделки: решения 61–62, 69.
     */
    private static function session(CheckRunner $runner): void
    {
        $runner->group('Вход: сессия и подделка запроса');

        // Сессия заводится здесь, если её ещё нет. Со страницы `/_tests` проверка приходит
        // с уже начатой сессией — её не перезапускают: перезапуск выкинул бы самого разработчика.
        // В консоли сессии нет вовсе, а без неё номер сессии — пустая строка, и смену номера
        // при входе проверять не на чем.
        $saved = $_SESSION ?? [];

        if (session_status() !== PHP_SESSION_ACTIVE && self::canStartSession()) {
            session_start();
        }

        // Отметка от подделки — тридцать два байта случайности, шестнадцатеричными знаками.
        $token = Csrf::token();
        $runner->assertSame(64, strlen($token), 'отметка от подделки — 64 знака');
        $runner->assertSame(1, preg_match('/^[0-9a-f]{64}$/', $token), 'отметка — шестнадцатеричная');
        $runner->assertSame($token, Csrf::token(), 'отметка на месте: второй раз та же');
        $runner->assertSame(true, Csrf::check($token), 'своя отметка проходит');
        $runner->assertSame(false, Csrf::check(''), 'пустая отметка не проходит');
        $runner->assertSame(false, Csrf::check(null), 'отсутствующая отметка не проходит');
        $runner->assertSame(false, Csrf::check(str_repeat('0', 64)), 'чужая отметка не проходит');

        // Личность: что именно ложится в сессию. Прав здесь нет — они читаются из базы на каждом
        // запросе (67), и отобранное право перестаёт работать сразу.
        // Место в сессии названо здесь словами: у самого класса оно закрыто, а проверке важно
        // именно то, что ложится в $_SESSION, — заодно и имя места.
        $identity = Identity::put(self::SURNAME, self::BY_KEY, 'Скрипка');
        $stored = $_SESSION['_identity'] ?? null;
        $runner->assertSame(true, is_array($stored), 'личность положена в сессию');
        $runner->assertSame(
            ['surname', 'name', 'instrument', 'hash', 'since'],
            is_array($stored) ? array_keys($stored) : [],
            'в сессии только личность: фамилия, имя, группа, номер и время входа'
        );

        $runner->assertSame(self::SURNAME, $identity->surname(), 'положенная фамилия читается обратно');
        $runner->assertSame(self::BY_KEY, $identity->name(), 'положенное имя читается обратно');
        $runner->assertSame('Скрипка', $identity->instrument(), 'положенная группа читается обратно');
        $runner->assertSame($identity->hash(), Identity::get()?->hash(), 'номер сессии читается из сессии');
        $runner->assertSame($identity->hash(), Identity::hashOfSession(), 'номер сессии в базе — тот же, что в сессии');
        $runner->assertSame(true, $identity->since() > 0, 'время входа записано');

        // В журнал идёт не сам номер сессии, а `md5` от него: тридцать два знака, по ширине
        // колонки `Authentication.Hash`, и самого номера сессии в базе нет (62).
        $runner->assertSame(32, strlen($identity->hash()), 'отметка сессии — 32 знака, по ширине колонки журнала');
        $runner->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $identity->hash()), 'отметка сессии — шестнадцатеричная');
        $runner->assertSame(false, str_contains($identity->hash(), self::PASSWORD), 'в отметке сессии нет пароля');

        // Вход заводит новый номер, выход его забывает: старый номер из чужого браузера больше
        // не годится — ни для входа, ни для журнала (69).
        if (session_id() === '') {
            $runner->skip('Смена номера сессии', 'сессия не начата: номера сессии нет, и менять нечего');
        } else {
            $first = $identity->hash();
            $second = Identity::put(self::SURNAME, self::BY_KEY, 'Скрипка');
            $runner->assertTrue($second->hash() !== $first, 'вход заводит новый номер сессии');
            $runner->assertSame($second->hash(), Identity::hashOfSession(), 'в сессии лежит новый номер');
        }

        Identity::forget();
        $runner->assertSame(null, Identity::get(), 'после выхода личности нет');
        $runner->assertSame(false, isset($_SESSION['_identity']), 'место в сессии очищено, а не заслонено');

        // Что было в сессии до проверки, возвращается на место: прогон со страницы `/_tests`
        // не должен оставлять разработчика без входа. Упавший случай исключения не бросает —
        // он записывается и идёт дальше, — поэтому возврат стоит здесь, а не в `finally`.
        $_SESSION = $saved;
    }

    /**
     * Есть ли куда завести сессию. В консоли `session.save_path` бывает каталогом, которого нет или
     * в который не пишут (`/var/lib/php/session`): `session_start()` тогда отвечает двумя
     * предупреждениями прямо в вывод прогона, а толку с них — ничего. Проверке и без сессии есть что
     * сверять: номер сессии остаётся пустой строкой, и случай со сменой номера честно пропускается.
     */
    private static function canStartSession(): bool
    {
        $path = (string) session_save_path();

        return $path === '' || is_writable($path);
    }

    // ── Форма входа ──────────────────────────────────────────────────────────────────────────

    /**
     * Разметка формы входа: собирается настоящим шаблоном, а не повторяется словами.
     *
     * Слова формы — слова v2 (`login.php`), и проверяются они здесь потому, что увидеть их можно
     * только на самой форме: без базы формы нет вовсе, а при закрытой базе форма остаётся на месте
     * и над ней стоит слово о техобслуживании (расхождение 65).
     */
    private static function form(CheckRunner $runner): void
    {
        $runner->group('Вход: форма входа');

        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);

        // Обычная форма: строка v2 целиком — слова «Пароль:», поле и кнопка вплотную, без абзацев,
        // подписи и заголовка (решение 140), поле на шесть знаков, отметка от подделки.
        $html = self::formHtml($view, []);
        $runner->assertSame(0, preg_match('/<h1\b/', $html), 'заголовка «Вход» на экране нет, как в v2');
        // Кнопка носит имя (`id: submit_button`) не для красоты: по нему её находит скрипт анимации
        // и выключает на время отправки формы (assets/login.js, решение 139).
        $runner->assertTrue(
            str_contains($html, '<button type="submit" id="submit_button">Вход</button>'),
            'кнопка — «Вход», и имя у неё то, которое ищет скрипт'
        );
        // Строка одна и в разметке: поле и кнопка стоят рядом, между ними ровно пробел — в v2 они
        // стояли вплотную, а пробел добавлен по слову заказчика (решение 141). Абзац или подпись
        // между ними развели бы их по строкам — а это уже не прямоугольник v2, а столбик.
        $runner->assertSame(
            1,
            preg_match('/Пароль: <input id="pwd"[^>]*> <button type="submit"/', $html),
            'слова, поле и кнопка стоят одной строкой, а между полем и кнопкой — пробел (решение 141)'
        );
        $runner->assertTrue(str_contains($html, 'name="_csrf" value="отметка-проверки"'), 'отметка от подделки уходит скрытым полем');
        $runner->assertTrue(str_contains($html, 'maxlength="6"'), 'поле пароля — на шесть знаков, как выдаёт выдача');
        $runner->assertTrue(str_contains($html, 'action="' . url('/login') . '"'), 'форма отправляется на /login');
        $runner->assertTrue(str_contains($html, 'autocomplete="current-password"'), 'поле помечено как пароль для менеджера паролей');
        $runner->assertTrue(str_contains($html, 'type="password"'), 'набранное не показывается на экране');

        // Нет соединения с базой: формы нет вовсе — проверять пароль не по чему.
        $html = self::formHtml($view, ['problem' => 'Ошибка при подключении к базе данных.']);
        $runner->assertTrue(str_contains($html, 'Ошибка при подключении к базе данных.'), 'слово о базе напечатано');
        $runner->assertTrue(!str_contains($html, '<form'), 'без базы формы нет: проверять пароль не по чему');

        // База закрыта на техобслуживание: слово над формой, а форма остаётся на месте
        // (расхождение 65) — иначе из закрытой базы не вошёл бы и тот, кто может её открыть.
        $html = self::formHtml($view, ['notice' => 'База данных закрыта на техническое обслуживание.']);
        $runner->assertTrue(str_contains($html, 'База данных закрыта на техническое обслуживание.'), 'слово о закрытой базе напечатано');
        $runner->assertTrue(str_contains($html, '<form'), 'при закрытой базе форма остаётся');
        $runner->assertTrue(str_contains($html, 'Вход'), 'и кнопка входа на месте');

        // Неудача входа: слово об отказе и подсказка v2 про раскладку и cookies.
        $html = self::formHtml($view, ['error' => 'Неверный пароль. Попробуйте войти ещё раз.']);
        $runner->assertTrue(str_contains($html, 'Неверный пароль.'), 'слово об отказе напечатано');
        $runner->assertTrue(str_contains($html, 'Caps Lock'), 'подсказка о раскладке на месте');
        $runner->assertTrue(str_contains($html, 'cookies'), 'подсказка о cookies на месте');
        $runner->assertTrue(str_contains($html, '<form'), 'после отказа форма показывается заново');

        // Слова приходят из настроек и из базы, а не из разметки: они экранируются.
        $html = self::formHtml($view, ['problem' => '<b>беда</b>']);
        $runner->assertTrue(!str_contains($html, '<b>беда</b>'), 'слово не печатается разметкой');
        $runner->assertTrue(str_contains($html, '&lt;b&gt;беда&lt;/b&gt;'), 'слово экранировано');
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function formHtml(View $view, array $data): string
    {
        return $view->renderPartial('login/form.php', array_merge([
            'problem' => null,
            'notice' => null,
            'error' => null,
            'csrf' => 'отметка-проверки',
        ], $data));
    }

    /**
     * Анимация экрана входа: скрипт `assets/login.js`, разметка, у которой он спрашивает имена,
     * и оформление, которое ставит слой и полосу (решение 139).
     *
     * Анимация живёт в трёх файлах сразу: шаблон печатает имена, скрипт их спрашивает, оформление
     * ставит по ним слой с полосой. Расходятся они молча — имя, разошедшееся на одну букву, не
     * видно ни на одном экране, анимация просто не идёт, а прогон остаётся зелёным (урок 404,
     * журнал 109). Поэтому случай читает все три файла текстом и сверяет имена, числа и цвета —
     * те самые, что названы в v2 (`login.php`): 14 клеток в строке, 21 строка, клетка раз в 50 мс,
     * полоса спрятана на две секунды, одна клетка из десяти — цвет правила `.ill`.
     */
    private static function animation(CheckRunner $runner): void
    {
        $runner->group('Вход: анимация экрана входа');

        $root = dirname(__DIR__, 2);
        $script = (string) file_get_contents($root . '/assets/login.js');
        $css = (string) file_get_contents($root . '/assets/main.css');
        $html = self::formHtml(new View($root . '/views', 'layout.php', []), []);

        // Файл зовёт сама разметка: без этой строки скрипт лежал бы на сервере мёртвым грузом,
        // и заметить это было бы негде — экран входа выглядел бы просто спокойным.
        $runner->assertTrue(str_contains($html, 'login.js'), 'разметка зовёт скрипт анимации');

        // `.js` отдаётся без указания кодировки, и телефон угадывает windows-1251 (architecture/01):
        // русская буква в имени или даже в комментарии приехала бы мусором.
        $runner->assertSame(0, preg_match('/[^\x00-\x7F]/', $script), 'в скрипте нет ни одного не-ASCII знака');

        // Имена: каждое, которое скрипт спрашивает у страницы, обязано быть в разметке — и все
        // четыре обязаны быть, чтобы скрипт не нашёл половину экрана.
        $found = [];
        preg_match_all("/getElementById\\('([^']+)'\\)/", $script, $found);
        /** @var list<string> $names */
        $names = array_values(array_unique($found[1]));
        sort($names);
        $runner->assertSame(
            ['color_table', 'login_form', 'password_div', 'submit_button'],
            $names,
            'скрипт спрашивает у страницы четыре имени — те же, что в v2'
        );

        foreach ($names as $name) {
            $runner->assertTrue(str_contains($html, 'id="' . $name . '"'), 'в разметке есть «' . $name . '»');
        }

        // Числа v2 названы здесь заново, своим счётом: случаю незачем верить, что в скрипте стоит
        // то самое число, — он его и проверяет. 50 мс и две секунды — это то, что видит глаз:
        // полторы тысячи клеток (14 на 21) заливаются цветом за считаные секунды.
        $runner->assertSame(1, preg_match('/var WIDTH = 14;/', $script), 'в строке 14 клеток, как в v2');
        $runner->assertSame(1, preg_match('/var HEIGHT = 21;/', $script), 'строк 21, как в v2');
        $runner->assertSame(1, preg_match('/var STEP_MS = 50;/', $script), 'клетка красится раз в 50 мс, как в v2');
        $runner->assertSame(
            1,
            preg_match('/var HIDE_MS = 2000;/', $script),
            'полоса со словами спрятана на две секунды, как в v2'
        );

        // Клетка «не работал» носит одну краску в двух местах — в скрипте и в правиле `.ill`
        // оформления, — и разойтись они могут молча: глазами эти клетки стоят на разных экранах,
        // и сравнивать их некому. Цвет берётся из обоих файлов и сверяется по буквам.
        $ill = [];
        $rule = [];
        $runner->assertSame(
            1,
            preg_match("/var ILL_COLOR = '([0-9a-f]{6})';/", $script, $ill),
            'цвет клетки «не работал» назван в скрипте'
        );
        $runner->assertSame(
            1,
            preg_match('/\.ill[^{]*\{[^}]*#([0-9A-Fa-f]{6})/', $css, $rule),
            'тот же цвет назван правилом .ill'
        );
        $runner->assertSame(
            strtolower((string) ($ill[1] ?? '')),
            strtolower((string) ($rule[1] ?? '')),
            'это один и тот же цвет'
        );

        // Слой и полоса. Имена в оформлении те же, что спрашивает скрипт, и слой прибит к окну:
        // таблицу ставит сам скрипт, по-в2шному (`position: absolute`), и на прокручиваемой
        // странице без `fixed` клетки уехали бы вверх вместе с ней.
        $runner->assertSame(1, preg_match('/#color_table\s*\{[^}]*position:\s*fixed/', $css), 'слой клеток прибит к окну');
        $runner->assertSame(1, preg_match('/#password_div\s*\{/', $css), 'у полосы со словами есть своё правило');
        // Прямоугольник входа — сама форма, числами v2 (решение 140): в v2 он и был формой, а полоса
        // вокруг него была прозрачной. Перенос фона на полосу вернул бы широкую полосу вместо строки.
        $runner->assertSame(
            1,
            preg_match('/#login_form\s*\{[^}]*background-color:\s*#F0F0F0/', $css),
            'прямоугольник входа — форма, как в v2'
        );
        $runner->assertTrue(
            str_contains($script, "'position: absolute; width: 100%; height: 100%'"),
            'таблицу внутри слоя ставит скрипт, как в v2'
        );
    }

    // ── Строка музыканта в копии ─────────────────────────────────────────────────────────────

    /**
     * Поиск строки по паролю: решения 57–60, 64–66.
     */
    private static function search(CheckRunner $runner, PDO $pdo, string $group): void
    {
        $runner->group('Вход: строка музыканта в копии');

        // Ключ поиска находит строку одним обращением, без единого bcrypt (57).
        $users = new UserRepository($pdo, self::SECRET, self::COST);
        $found = $users->byPassword(self::PASSWORD);

        $runner->assertSame(1, count($found), 'по ключу поиска находится ровно одна строка');
        $runner->assertSame(self::BY_KEY, self::first($found), 'найдена строка, у которой стоит ключ');
        $runner->assertSame($group, $found === [] ? '' : $found[0]->group(), 'вместе со строкой прочитана своя группа');
        $runner->assertSame(true, $found !== [] && $found[0]->can(Rights::EDIT), 'права прочитаны из той же строки');
        $runner->assertSame(false, $found !== [] && $found[0]->can(Rights::SERVICE), 'чужого права у неё нет');

        // Неверный пароль не находит никого — ни по ключу, ни перебором.
        $runner->assertSame([], $users->byPassword(self::TWIN . '9'), 'чужой пароль не находит никого');
        $runner->assertSame([], $users->byPassword(''), 'пустое поле формы не находит никого');

        // Без секрета вход работает перебором (58): строку находит password_verify.
        $blind = new UserRepository($pdo, '', self::COST);
        $found = $blind->byPassword(self::PASSWORD);
        $runner->assertSame(1, count($found), 'без секрета строка находится перебором');
        $runner->assertSame(self::BY_KEY, self::first($found), 'перебор нашёл того же человека');

        // Сменился секрет — ключи у всех строк стали другими, и вход снова идёт перебором (57).
        $renewed = new UserRepository($pdo, self::OTHER_SECRET, self::COST);
        $found = $renewed->byPassword(self::PASSWORD);
        $runner->assertSame(1, count($found), 'после смены секрета строка находится перебором');
        $runner->assertSame(self::BY_KEY, self::first($found), 'и это тот же человек');

        // Старый хэш: ищем его отдельным запросом (66) и признаём оба варианта кодировки — иначе
        // половина пары «два человека с одним паролем» была бы невидима.
        $found = $users->byPassword(self::TWIN);
        $runner->assertSame(2, count($found), 'старый хэш в двух вариантах кодировки — видны оба человека');
        $runner->assertSame(
            [self::BY_HASH, self::BY_OTHER_HASH],
            array_map(static fn (User $user): string => $user->name(), $found),
            'оба названы поимённо: половина пары не спрятана'
        );

        // Двое с одним паролем: войти может любой, но запись нового хэша достаётся только одному —
        // ключ поиска уникальный, и второму он не отдаётся (59, 64).
        $first = $found[0] ?? null;
        $second = $found[1] ?? null;

        if ($first !== null && $second !== null) {
            $runner->assertSame(true, $users->refresh($first, self::TWIN), 'первому из пары пароль записывается');
            $runner->assertSame(false, $users->refresh($second, self::TWIN), 'второму с тем же паролем — отказ: ключ занят');

            $after = $users->byPassword(self::TWIN);
            $runner->assertSame(2, count($after), 'после записи ключа видны всё ещё оба: старый хэш ищется отдельно');
        } else {
            $runner->fail('Двое с одним паролем', 'пара со старым хэшем не найдена');
        }

        // Занятый ключ отвергает сама база — на это опирается решение 65: вход отвечает отказом,
        // а не страницей 500. Проверяем прямо, минуя код: пишем второму ключ первого.
        if (!self::uniqueKey($pdo, 'Музыканты', 'ПарольПоиск')) {
            $runner->skip('Занятый ключ отвергает база', 'уникального ключа по «ПарольПоиск» нет: правка блока 5 (§9) применена не до конца');
        } elseif ($second === null) {
            $runner->fail('Занятый ключ отвергает база', 'второго из пары нет — писать ключ некому');
        } else {
            $runner->assertSame('23000', self::taken($pdo, $second, self::TWIN), 'занятый ключ отвергает база, кодом 23000');
        }

        // Строка по трём колонкам — так её ищет выдача пароля.
        $runner->assertSame(true, $users->byName(self::SURNAME, self::NO_PASSWORD, $group) !== null, 'человек находится по фамилии, имени и инструменту');
        $runner->assertSame(null, $users->byName(self::SURNAME, 'Такого', $group), 'чужое имя не находит никого');
        $runner->assertSame(null, $users->byName('Такого', self::BY_KEY, $group), 'чужая фамилия не находит никого');
        $runner->assertSame(null, $users->byName(self::SURNAME, self::BY_KEY, 'Такой группы'), 'чужая группа не находит никого');

        // Кому войти нечем: пароль пустой (60). Ключ у нашей строки есть, и это нарочно —
        // ключ без пароля не пускает никого, ключ не заменяет пароль.
        $need = [];
        foreach ($users->withoutPassword() as $user) {
            if ($user->surname() === self::SURNAME) {
                $need[] = $user->name();
            }
        }

        $runner->assertSame([self::NO_PASSWORD], $need, 'без пароля — только тот, у кого пароль пустой');
        $runner->assertSame([], $users->byPassword(self::MISSING), 'ключ без пароля не пускает никого');
    }

    // ── Журнал входов ────────────────────────────────────────────────────────────────────────

    /**
     * Строка журнала и адрес в ней: решение 62, §9 (журнал копит строки).
     */
    private static function journal(CheckRunner $runner, PDO $pdo, string $group): void
    {
        $runner->group('Вход: журнал и адрес в нём');

        // Адрес вошедшего: впереди nginx, поэтому X-Real-Ip важнее REMOTE_ADDR, а негодное
        // значение заголовка не должно подставляться в журнал (62).
        $server = self::swapServer('HTTP_X_REAL_IP', '203.0.113.7');

        try {
            $_SERVER['REMOTE_ADDR'] = '198.51.100.9';
            $runner->assertSame('203.0.113.7', DevGateway::clientIp(), 'адрес берётся из X-Real-Ip');

            $_SERVER['HTTP_X_REAL_IP'] = 'не адрес';
            $runner->assertSame('198.51.100.9', DevGateway::clientIp(), 'X-Real-Ip не адрес — берётся REMOTE_ADDR');

            unset($_SERVER['HTTP_X_REAL_IP']);
            $runner->assertSame('198.51.100.9', DevGateway::clientIp(), 'без X-Real-Ip берётся REMOTE_ADDR');

            $_SERVER['HTTP_X_REAL_IP'] = '203.0.113.7';

            $users = new UserRepository($pdo, self::SECRET, self::COST);
            $user = $users->byName(self::SURNAME, self::BY_KEY, $group);

            if ($user === null) {
                $runner->fail('Строка журнала', 'выдуманного человека нет — журнал не по чему проверить');

                return;
            }

            // Номер сессии берётся у самой сессии, а не выдумывается: в журнал идёт именно он.
            $hash = Identity::hashOfSession();
            $users->logLogin($user, DevGateway::clientIp(), 'Проверка: браузер', $hash);

            $row = self::journalRow($pdo, $hash);
            $runner->assertSame(true, $row !== null, 'вход попал в журнал');

            if ($row === null) {
                return;
            }

            $runner->assertSame(self::SURNAME, (string) $row['Фамилия'], 'в журнале — фамилия вошедшего');
            $runner->assertSame(self::BY_KEY, (string) $row['Имя'], 'в журнале — имя вошедшего');
            $runner->assertSame($group, (string) $row['Инструмент'], 'в журнале — его группа');
            $runner->assertSame('203.0.113.7', (string) $row['IP'], 'в журнале — адрес из X-Real-Ip');
            $runner->assertSame('Проверка: браузер', (string) $row['UserAgent'], 'в журнале — строка браузера');
            $runner->assertSame($hash, (string) $row['Hash'], 'в журнале — номер сессии');
            $runner->assertSame(date('Y-m-d'), substr((string) $row['Дата'], 0, 10), 'в журнале — сегодняшний день');
            // Колонка `Timestamp` — `varchar(30)`, и v2 писал в неё голый `microtime()`: строку вида
            // «0.12345600 1765362041», а не число (`microtime(true)` дал бы одно число без пробела).
            // Пишется ровно такая же строка — чтобы старый вход видел свой журнал таким, каким
            // оставлял (v2: `lib/classSecurityManager.php`). Прогон 10.12.2026: правило «числом»
            // было выдумано проверкой и исправлено здесь.
            $runner->assertSame(
                1,
                preg_match('/^\d+\.\d+ \d+$/', (string) $row['Timestamp']),
                'в журнале — момент входа строкой `microtime()`, как в v2'
            );

            // Тот же номер сессии — та же строка: номер сессии первичный ключ журнала, и повторная
            // запись обновляет её, а не заводит вторую.
            $users->logLogin($user, '198.51.100.9', 'Другой браузер', $hash);
            $runner->assertSame(1, self::journalByHash($pdo, $hash), 'тот же номер сессии — та же строка');

            $again = self::journalRow($pdo, $hash);
            $runner->assertSame('198.51.100.9', $again === null ? '' : (string) $again['IP'], 'адрес в строке обновился');
            $runner->assertSame('Другой браузер', $again === null ? '' : (string) $again['UserAgent'], 'и строка браузера');

            // Другой вход — другая строка: журнал копит входы (§9, блок 3). Пока в «Authentication»
            // стоит уникальный ключ «один вход на человека», строки остаются одной — это не наша
            // беда, а невыполненная правка схемы, и случай честно пропускается.
            $users->logLogin($user, '198.51.100.9', 'Второй браузер', md5('второй-номер-проверки'));

            $oneEntry = self::oneEntryKey($pdo);

            if ($oneEntry === true) {
                $runner->skip('Второй вход — вторая строка', 'в «Authentication» стоит уникальный ключ «один вход на человека»: снимается правкой §9, блок 3');
            } elseif ($oneEntry === null) {
                $runner->skip('Второй вход — вторая строка', 'состав ключей «Authentication» не разобран');
            } else {
                $runner->assertSame(2, self::journalBySurname($pdo, self::SURNAME), 'второй вход — вторая строка журнала');
            }
        } finally {
            self::restoreServer($server);
        }
    }

    // ── Закрытая база ────────────────────────────────────────────────────────────────────────

    /**
     * Переключатель техобслуживания: решение 68, §9 (переключатель — одна строка).
     */
    private static function switch(CheckRunner $runner, PDO $pdo): void
    {
        $runner->group('Вход: закрытая база');

        $meta = new MetaRepository($pdo);
        $before = $meta->maintenance();

        // Пока переключатель включён, дальше прав проходят только держатели «Техобслуживания»
        // (68), поэтому трогаем его откатываемой сделкой: сайт в это время работает как обычно,
        // а прежнее значение возвращает откат — что бы ни случилось внутри.
        if (self::transactional($pdo, 'Maintenance')) {
            $pdo->beginTransaction();

            try {
                self::write($pdo, 1);
                $runner->assertSame(true, $meta->maintenance(), 'включённый переключатель — база закрыта');

                self::write($pdo, 0);
                $runner->assertSame(false, $meta->maintenance(), 'выключенный переключатель — база открыта');

                // Переключатель не заводится и не удаляется: пропавшая строка — «база открыта»,
                // а не «закрыта» (иначе одна потерянная строка заперла бы сайт).
                $pdo->exec('DELETE FROM Maintenance');
                $runner->assertSame(false, $meta->maintenance(), 'строки нет — база открыта');
            } finally {
                $pdo->rollBack();
            }

            $runner->assertSame($before, $meta->maintenance(), 'после отката переключатель такой же, как был');

            return;
        }

        // Таблица без отката: правим и возвращаем в любом случае, а единственную строку
        // не трогаем вовсе — удалять её на живой базе нельзя.
        try {
            self::write($pdo, 1);
            $runner->assertSame(true, $meta->maintenance(), 'включённый переключатель — база закрыта');

            self::write($pdo, 0);
            $runner->assertSame(false, $meta->maintenance(), 'выключенный переключатель — база открыта');
        } finally {
            self::write($pdo, $before ? 1 : 0);
        }

        $runner->assertSame($before, $meta->maintenance(), 'переключатель возвращён как был');
        $runner->skip('Строки нет — база открыта', 'таблица «Maintenance» без отката: удалять единственную строку переключателя нельзя');
    }

    // ── Выдуманные строки ────────────────────────────────────────────────────────────────────

    /**
     * Завести выдуманных людей: четыре строки, по одной на каждый случай поиска.
     *
     * Строка собирается по образцу настоящей: колонок в «Музыкантах» больше, чем нужно проверке,
     * и перечислять их здесь значило бы завести вторую копию схемы — она разошлась бы с настоящей,
     * а строка без обязательной колонки в строгом режиме просто не записалась бы. Поэтому колонки
     * берутся у самой базы, значения — у образца, а нужные подменяются.
     *
     * @param array<string, mixed> $sample
     */
    private static function people(PDO $pdo, string $group, array $sample): void
    {
        // Пароль «в новом виде»: bcrypt и ключ поиска — так выглядит строка после первого входа.
        self::add($pdo, $sample, self::BY_KEY, $group, PasswordHash::hash(self::PASSWORD, self::COST), PasswordHash::lookupKey(self::PASSWORD, self::SECRET));

        // Старый хэш в двух вариантах кодировки: md5 пароля как есть и md5 от преобразованной строки
        // — так выглядит строка, записанная старым входом. Оба варианта принимает поиск (66).
        self::add($pdo, $sample, self::BY_HASH, $group, md5(self::TWIN), null);
        self::add(
            $pdo,
            $sample,
            self::BY_OTHER_HASH,
            $group,
            md5(mb_convert_encoding(self::TWIN, 'UTF-8', 'ISO-8859-1')),
            null
        );

        // Пароля нет вовсе: пустая строка — так выглядят шестнадцать строк копии (60).
        self::add($pdo, $sample, self::NO_PASSWORD, $group, '', PasswordHash::lookupKey(self::MISSING, self::SECRET));
    }

    /**
     * @param array<string, mixed> $sample
     */
    private static function add(PDO $pdo, array $sample, string $name, string $group, string $password, ?string $key): void
    {
        $columns = self::columns($pdo, 'Музыканты');

        $override = [
            'Фамилия' => self::SURNAME,
            'Имя' => $name,
            'Отчество' => self::MARK,
            'Инструмент' => $group,
            'Пароль' => $password,
            'ПарольПоиск' => $key,
        ] + self::RIGHTS;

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
     * Образец настоящей строки: по нему собираются выдуманные. Какая именно строка — не важно:
     * из неё нужны только те колонки, которых проверка не подменяет.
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
     * Колонки таблицы по порядку — как их отдаёт сама база.
     *
     * @return list<string>
     */
    private static function columns(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare(
            'SELECT COLUMN_NAME AS Колонка FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION'
        );
        $statement->execute([$table]);

        $columns = [];
        foreach ($statement->fetchAll() as $row) {
            $columns[] = (string) $row['Колонка'];
        }

        return $columns;
    }

    /**
     * Чужие строки с нашей выдуманной фамилией: с ними проверка ничего не трогает и пропускается.
     */
    private static function strangers(PDO $pdo): int
    {
        return self::countRows(
            $pdo,
            'Музыканты',
            'Фамилия = ? AND (Отчество IS NULL OR Отчество <> ?)',
            [self::SURNAME, self::MARK]
        );
    }

    /**
     * Убрать за собой: строки музыкантов и строки журнала по выдуманной фамилии.
     *
     * Убирается только наша фамилия, и только после того, как проверено, что чужих строк с ней нет.
     * Журнал чистится первым: строки журнала ссылаются на человека, а не наоборот.
     */
    private static function clear(PDO $pdo): void
    {
        foreach (['Authentication', 'Музыканты'] as $table) {
            $pdo->prepare('DELETE FROM ' . $table . ' WHERE Фамилия = ?')->execute([self::SURNAME]);
        }
    }

    /**
     * @param list<mixed> $params
     */
    private static function countRows(PDO $pdo, string $table, string $where, array $params): int
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $where);
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    // ── Журнал: чтение и запись ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>|null
     */
    private static function journalRow(PDO $pdo, string $hash): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM Authentication WHERE Hash = ? LIMIT 1');
        $statement->execute([$hash]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    private static function journalByHash(PDO $pdo, string $hash): int
    {
        return self::countRows($pdo, 'Authentication', 'Hash = ?', [$hash]);
    }

    private static function journalBySurname(PDO $pdo, string $surname): int
    {
        return self::countRows($pdo, 'Authentication', 'Фамилия = ?', [$surname]);
    }

    /**
     * Прямая попытка записать второму человеку ключ первого: так проверяется, что занятый ключ
     * отвергает сама база, а не только код. Возвращается код ошибки базы, а пустая строка —
     * «записалось», то есть ключ не уникальный.
     */
    private static function taken(PDO $pdo, User $user, string $password): string
    {
        $statement = $pdo->prepare(
            'UPDATE Музыканты SET ПарольПоиск = ? WHERE Фамилия = ? AND Имя = ? AND Инструмент = ?'
        );

        try {
            $statement->execute([PasswordHash::lookupKey($password, self::SECRET), $user->surname(), $user->name(), $user->group()]);

            // Записалось: ключ не уникальный. Возвращаем строку как была, чтобы не портить её
            // для остальных случаев.
            $pdo->prepare('UPDATE Музыканты SET ПарольПоиск = NULL WHERE Фамилия = ? AND Имя = ? AND Инструмент = ?')
                ->execute([$user->surname(), $user->name(), $user->group()]);

            return '';
        } catch (PDOException $e) {
            return (string) $e->getCode();
        }
    }

    // ── Схема ────────────────────────────────────────────────────────────────────────────────

    /**
     * Уникальные ключи таблицы: имя ключа → столбцы по порядку.
     *
     * @return array<string, list<string>>
     */
    private static function uniqueKeys(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare(
            'SELECT INDEX_NAME AS Ключ, COLUMN_NAME AS Колонка FROM information_schema.STATISTICS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0'
            . ' ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        );
        $statement->execute([$table]);

        $keys = [];
        foreach ($statement->fetchAll() as $row) {
            $keys[(string) $row['Ключ']][] = (string) $row['Колонка'];
        }

        return $keys;
    }

    private static function uniqueKey(PDO $pdo, string $table, string $column): bool
    {
        return in_array([$column], self::uniqueKeys($pdo, $table), true);
    }

    /**
     * Стоит ли ещё в «Authentication» уникальный ключ «один вход на человека» (§9, блок 3).
     *
     * Ключ этот снимается: журнал должен копить строки. Пока он стоит, второй вход того же человека
     * обновит его единственную строку — и проверка второго входа честно пропускается.
     *
     * @return bool|null null — состав ключей не разобран
     */
    private static function oneEntryKey(PDO $pdo): ?bool
    {
        $keys = self::uniqueKeys($pdo, 'Authentication');

        if ($keys === []) {
            return null;
        }

        foreach ($keys as $columns) {
            // Первичный ключ журнала — по номеру сессии: он и держит «один вход — одна строка».
            if ($columns === ['Hash']) {
                continue;
            }

            if (in_array('Фамилия', $columns, true) || in_array('Музыкант', $columns, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Умеет ли таблица откат: переключатель техобслуживания правится только откатываемой сделкой.
     */
    private static function transactional(PDO $pdo, string $table): bool
    {
        $statement = $pdo->prepare(
            'SELECT ENGINE AS Движок FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $statement->execute([$table]);

        return strtoupper((string) $statement->fetchColumn()) === 'INNODB';
    }

    /**
     * Переключатель техобслуживания: строка одна, поэтому она обновляется, а не заводится (§9).
     */
    private static function write(PDO $pdo, int $value): void
    {
        $pdo->prepare('UPDATE Maintenance SET Maintenance = ?')->execute([$value]);
    }

    // ── Мелочи ───────────────────────────────────────────────────────────────────────────────

    /**
     * @param list<User> $found
     */
    private static function first(array $found): string
    {
        return $found === [] ? '' : $found[0]->name();
    }

    /**
     * Подменить значение $_SERVER на время и вернуть прежнее: адрес вошедшего берётся оттуда,
     * а проверка идёт на странице, у которой свой адрес.
     *
     * @return array{key: string, had: bool, value: mixed}
     */
    private static function swapServer(string $key, mixed $value): array
    {
        $had = array_key_exists($key, $_SERVER);
        $before = $_SERVER[$key] ?? null;

        $_SERVER[$key] = $value;

        return ['key' => $key, 'had' => $had, 'value' => $before];
    }

    /**
     * @param array{key: string, had: bool, value: mixed} $server
     */
    private static function restoreServer(array $server): void
    {
        if ($server['had']) {
            $_SERVER[$server['key']] = $server['value'];

            return;
        }

        unset($_SERVER[$server['key']]);
    }
}
