<?php
declare(strict_types=1);

/**
 * Единственная точка входа.
 *
 * Порядок важен: ошибки → настройки → сессия → отметка форм → шлюз → маршрутизация → право
 * маршрута → ответ.
 * Настройки читаются до всего остального: без конфига нет ни БД, ни шлюза.
 */

use App\Domain\Auth\Rights;
use App\Http\Controller\DayController;
use App\Http\Controller\HealthController;
use App\Http\Controller\HomeController;
use App\Http\Controller\LoginController;
use App\Http\Controller\SettingsGroupsController;
use App\Http\Controller\SettingsMaintenanceController;
use App\Http\Controller\SettingsParamsController;
use App\Http\Controller\SettingsUsersController;
use App\Http\Controller\StatsController;
use App\Http\Controller\SumController;
use App\Http\Controller\TestsController;
use App\Http\Middleware\AuthGate;
use App\Http\Middleware\DevGateway;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MetaRepository;
use App\Infrastructure\Database\SettingsRepository;
use App\Infrastructure\Database\SqlLog;
use App\Infrastructure\Database\StatsRepository;
use App\Infrastructure\Database\UserRepository;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\Date\DateText;
use App\Support\Router\Router;
use App\Support\Security\Csrf;
use App\Support\Session\Session;
use App\Support\View\Menu;
use App\Support\View\View;

define('APP_ROOT', __DIR__);
define('APP_BASE', rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/'));

require APP_ROOT . '/autoload.php';
require APP_ROOT . '/src/Support/View/helpers.php';

// 1. Ошибки. Включаем до чтения настроек: предупреждения внутри Config::load тоже
//    должны попасть в журнал, а не в браузер.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// 2. Настройки. Каталог config лежит вне веб-корня: из /develop/ он на два уровня выше,
//    после переезда — на один. Ищем оба варианта, берём первый найденный.
$configCandidates = [
    dirname(__DIR__, 2) . '/config',
    dirname(__DIR__) . '/config',
];

try {
    $config = Config::load($configCandidates);
} catch (Throwable $e) {
    // Причина — в журнал, наружу только факт: пути сервера не показываем.
    error_log('[suzm] ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Приложение не настроено.\n\n";
    echo "Не найден каталог config с файлами config.php и local.php за пределами веб-корня.\n";
    echo "Подробности записаны в журнал сервера.\n";
    exit;
}

define('APP_CONFIG_DIR', $config->directory());

// 3. Часовой пояс — из настроек, а не из php.ini.
date_default_timezone_set((string) $config->get('app.timezone', 'Europe/Moscow'));

// Диагностический подвал (§16). Счётчик заводится до вида и до соединений: его получают
// и каркас — чтобы было что показать, — и контроллеры — чтобы было куда записывать.
// Оба ключа выключены по умолчанию, и тогда счётчика в приложении нет вовсе: контроллеры
// открывают обычное PDO.
$sqlLog = new SqlLog(
    (bool) $config->get('diagnostics.sql_time', false),
    (bool) $config->get('diagnostics.sql_queries', false),
);

$view = new View(APP_ROOT . '/views', 'layout.php', [
    'appName' => (string) $config->get('app.name', 'Система учёта'),
    'sessionIdle' => (int) $config->get('app.session.idle', 1800),
    'sqlLog' => $sqlLog,
]);

set_exception_handler(static function (Throwable $e) use ($view, $config): void {
    error_log(sprintf(
        '[suzm] %s: %s in %s:%d',
        $e::class,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));

    if (headers_sent()) {
        return;
    }

    http_response_code(500);
    $view->render('errors/500.php', [
        'title' => 'Ошибка',
        'message' => $config->isDebug() ? $e->getMessage() : '',
    ], 500);
});

// 4. Сессия. Параметры cookie задаются в коде: настройки хостинга слабые.
$secure = $config->get('app.session.secure');
if ($secure === null) {
    // Сайт стоит за nginx, признак https может прийти любым из заголовков прокси.
    $secure = (($_SERVER['HTTPS'] ?? '') === 'on')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '') === 'on')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);
}

Session::start([
    'name' => (string) $config->get('app.session.name', 'suzm_v3'),
    'idle' => (int) $config->get('app.session.idle', 1800),
    'path' => APP_BASE === '' ? '/' : APP_BASE . '/',
    'secure' => (bool) $secure,
]);

// 4а. Отметка форм — в общих значениях вида, и кладёт её точка входа (решение 82). Экранов
//     с формой пять плюс шлюз, и всем им нужна одна и та же отметка: её создаёт `Csrf`, а шаблон
//     её только печатает. Здесь она потому, что забытая строка в одном контроллере стоила целого
//     экрана — «форма устарела» на всякое нажатие (заход «Группы», 13.12.2026). Лежит она до шлюза
//     нарочно: у шлюза своя форма, и она берёт отметку оттуда же.
$view->share('csrf', Csrf::token());

// 5. Шлюз разработки. Стоит до маршрутизации: закрытый раздел не должен
//    даже сообщать, какие маршруты существуют.
$gateway = new DevGateway($config, $view);
if (!$gateway->handle()) {
    return;
}

// 6. Маршрутизация.
//
// У маршрута, кроме права, есть имя его пункта меню (§16) — четвёртый довод (решение 108). Пункт
// отвечает экрану, а не адресу: у экрана дня адресов два (сам день с любой датой и форма правки),
// у «Управления группой» — три, у «Статистики» — по одному на каждый уровень показа. Имя у всех
// адресов экрана одно, и по нему каркас отмечает пункт. Называет имя сам маршрут, рядом с правом:
// так же, как право, оно едет до каркаса и ничего по дороге не решает — роутер его только носит.
// У маршрутов без экрана (вход, выход, ответ «приложение живо») имени нет: там и меню нет.
$router = new Router(APP_BASE);

// Главная — переход на учёт своей группы (§5): / и /sum/{группа} — один экран за разными дверями,
// поэтому ответ — перенаправление, и в адресной строке остаётся настоящий адрес учёта.
//
// Право у главной — «Просмотр», то же, что у суммы, куда она ведёт, и это не формальность: без
// права точка входа не спрашивает, кто вошёл, и главной нечего было бы показать — она бы всех
// отправляла на форму входа, в том числе вошедших. Не вошедшего на форму входа отправляет шлюз,
// и обещанное «/sum/{своя группа} или /login» получается на этом праве, без второго шлюза.
$home = new HomeController($config, $view, $sqlLog);
$router->get('/', [$home, 'index'], Rights::VIEW, Menu::SUM);

// Диагностика каркаса (§16) — отдельным адресом и под правом «Техобслуживание».
// Раньше она стояла на главной; оттуда она ушла, потому что у главной теперь своё дело, а у этой
// страницы своё: она показывает устройство системы — версию PHP, путь к настройкам, sql_mode
// сессии и число строк в таблицах. Это дело того, кто отвечает за всю систему, а не каждой группы,
// поэтому право здесь «Техобслуживание», а не «Просмотр» (решение 74, §13, п. 30).
$health = new HealthController($config, $view, $sqlLog);
$router->get('/_health', [$health, 'index'], Rights::SERVICE, Menu::HEALTH);

// Проверки вместо PHPUnit: Composer на хосте недоступен, vendor/ выгрузить нечем
// (architecture.md §1).
// Право «Техобслуживание» (§5): проверки ходят по всей базе и показывают её содержимое, поэтому
// открыты только тому, кто отвечает за всю систему. Набор случаев здесь тот же, что в консольном
// прогоне (tests/run.php): страница и консоль вызывают одни и те же файлы, а не два похожих списка.
$tests = new TestsController($config, $view, $sqlLog);
$router->get('/_tests', [$tests, 'index'], Rights::SERVICE, Menu::TESTS);

// Экран дня (architecture.md §5 и §7). Шаблон маршрута нарочно без проверок вида
// {date:[0-9]{4}-[0-9]{2}-[0-9]{2}}: адрес разбирает DayController, чтобы опечатка в дате
// давала 404 со списком групп, а не ответ маршрутизатора без него.
$day = new DayController($config, $view, $sqlLog);
$router->get('/day/{group}/{date}', [$day, 'show'], Rights::VIEW, Menu::DAY);

// Страница правки дня (architecture.md §5 и §7). Адрес — тот же экран дня плюс /edit: разбор
// адреса и 404 со списком групп здесь те же, что у просмотра, поэтому и контроллер тот же.
$router->get('/day/{group}/{date}/edit', [$day, 'edit'], Rights::EDIT, Menu::DAY);

// Сохранение дня (architecture.md §5 и §7, sql-layer/10). Адрес записи — адрес дня, а не страницы
// правки: правка — это чтение, а запись — отдельное действие над днём. Ответ — перенаправление
// на экран дня, чтобы обновление страницы не сохраняло день второй раз.
$router->post('/day/{group}/{date}', [$day, 'save'], Rights::EDIT, Menu::DAY);

// Экран суммы за период (architecture.md §6). Шаблон маршрута тоже без проверок: период
// разбирает SumController — тогда непонятая дата даёт слова на экране, а не ответ без экрана.
$sum = new SumController($config, $view, $sqlLog);
$router->get('/sum/{group}', [$sum, 'show'], Rights::VIEW, Menu::SUM);

// Экран статистики (architecture.md §7). Дата в адресе обязательна: статистика показывает
// период, в который попадает эта дата, а месяц и год по ней считает StatsController. Уровень
// показа идёт значением адреса (?level=1|2|3) и по умолчанию первый, как в v2.
$stats = new StatsController($config, $view, $sqlLog);
$router->get('/statistics/{group}/{date}', [$stats, 'show'], Rights::VIEW, Menu::STATS);

// Музыканты группы (§5 и §16). Группа — в адресе, а не только у вошедшего (решение 83): без неё
// берётся своя, поэтому старые ссылки и закладки работают как работали, а с нею открывается чужая —
// тому, у кого есть «АдминистрированиеЧужой» (решение 84). Право у обоих адресов одно и то же —
// «Администрирование»: какую группу оно означает, решает адрес, и решает это шлюз, а не контроллер.
//
// Адресов четыре, и они разные по смыслу: список своей группы, список названной группы, карточка
// человека в своей группе — `/settings/users/{фамилия}/{имя}` — и она же в названной —
// `/settings/users/{группа}/{фамилия}/{имя}`. Фамилия и имя в адресе закодированы (`rawurlencode`,
// §13): это ключ карточки, и второго способа её назвать не заводится. Карточка зовётся так же,
// как список: без группы значит «своя» (решение 83). Шаблон списка складывает её из адреса
// страницы и ключа человека, поэтому у списка без группы и карточка без группы; а маршрут знал
// только карточку с группой, и «Изменить» в своём списке вёл в 404 (решение 109). Список
// правит состав и пароль — добавить, убрать, выдать пароль, — а внизу его страницы ещё и норму
// оплаты группы, переехавшую сюда с экрана «Моя группа» (решение 110); всё остальное правится
// на карточке — сохранить и сохранить права (решения 86 и 88). И там, и здесь действия различаются
// именем нажатой кнопки, и отдельного адреса на каждую кнопку нет. Ответ на действие —
// перенаправление сюда же (303), поэтому кнопка "обновить" не повторяет запись.
$users = new SettingsUsersController($config, $view, $sqlLog);
$router->get('/settings/users', [$users, 'index'], Rights::ADMIN, Menu::USERS);
$router->post('/settings/users', [$users, 'action'], Rights::ADMIN, Menu::USERS);
$router->get('/settings/users/{group}', [$users, 'index'], Rights::ADMIN, Menu::USERS);
$router->post('/settings/users/{group}', [$users, 'action'], Rights::ADMIN, Menu::USERS);
$router->get('/settings/users/{surname}/{name}', [$users, 'card'], Rights::ADMIN, Menu::USERS);
$router->post('/settings/users/{surname}/{name}', [$users, 'cardAction'], Rights::ADMIN, Menu::USERS);
$router->get('/settings/users/{group}/{surname}/{name}', [$users, 'card'], Rights::ADMIN, Menu::USERS);
$router->post('/settings/users/{group}/{surname}/{name}', [$users, 'cardAction'], Rights::ADMIN, Menu::USERS);

// Группы: список, заведение, переименование и удаление (§5 и §16). Право — «Техобслуживание»:
// список групп и их имена общие для всей системы, а не для одной группы, поэтому группы в адресе
// нет — есть она сама, списком. Действий три, адрес один: они различаются именем нажатой кнопки.
// Ответ — перенаправление сюда же (303), поэтому обновление страницы не повторяет запись.
$groups = new SettingsGroupsController($config, $view, $sqlLog);
$router->get('/settings/groups', [$groups, 'index'], Rights::SERVICE, Menu::GROUPS);
$router->post('/settings/groups', [$groups, 'action'], Rights::SERVICE, Menu::GROUPS);

// Отдельного экрана «Моя группа» больше нет (решение 110): норма оплаты группы переехала вниз
// страницы «Управление группой» — она про ту же группу, о которой та страница, а два экрана
// об одной группе различались одним полем. Поэтому адресов `/settings/group` и
// `/settings/group/{группа}` здесь и нет: страницы у них нет, и отвечает на них 404, как
// на всякий незнакомый адрес (§5, ответ заказчика 18.12.2026). Право «Администрирование»
// никуда не делось — им по-прежнему закрыты `/settings/users`, только теперь это одно право
// на одну страницу, а не на две.

// Техобслуживание: закрыть и открыть базу (§5 и §16). Экран системный, а не групповой:
// переключатель один на всю базу, поэтому группы в адресе у него нет и быть не может, а право —
// старшее («Техобслуживание», решение 85). Им же открываются список групп и проверки (решение 74).
// Действий два, адрес один: они различаются именем нажатой кнопки («close» и «open»), и имя это
// называет то, что случится. Ответ — перенаправление сюда же (303): обновление страницы
// не повторяет запись. В v2 переключатель был ссылкой в служебной мелочи, и состояния
// на ней видно не было.
$maintenance = new SettingsMaintenanceController($config, $view, $sqlLog);
$router->get('/settings/maintenance', [$maintenance, 'index'], Rights::SERVICE, Menu::MAINTENANCE);
$router->post('/settings/maintenance', [$maintenance, 'action'], Rights::SERVICE, Menu::MAINTENANCE);

// Параметры: правила-числа, общие для всех групп (§5 и §16). Экран тоже системный: настройки
// у всех групп одни и те же, поэтому группы в адресе у него нет, а право — «Техобслуживание».
// Действие одно — сохранить: полей десяток, а кнопка одна, и запись идёт одной сделкой. Ответ —
// перенаправление сюда же (303), чтобы обновление страницы не сохраняло значения второй раз.
// Группа «Сессия и служебное» на экран не попала: эти настройки нужны раньше, чем приложение
// узнаёт, где база (решение 96), и остались в config.php.
$params = new SettingsParamsController($config, $view, $sqlLog);
$router->get('/settings/params', [$params, 'index'], Rights::SERVICE, Menu::PARAMS);
$router->post('/settings/params', [$params, 'action'], Rights::SERVICE, Menu::PARAMS);

// Вход и выход (§5, решения 68–69). Права у них нет: с правом на вход не вошёл бы никто.
// Выход — отдельный адрес, и он принимает и GET, и POST: «выход» в раскладке — ссылка, а форма
// на будущее. Открытая форма входа вошедшего не выкидывает.
$login = new LoginController($config, $view, $sqlLog);
$router->get('/login', [$login, 'form']);
$router->post('/login', [$login, 'login']);
$router->get('/logout', [$login, 'logout']);
$router->post('/logout', [$login, 'logout']);

// Ответ «приложение живо»: без прав и без базы — этим адресом проверяют, что сайт отвечает,
// в том числе когда база лежит.
$router->get('/_ping', static function (): string {
    header('Content-Type: text/plain; charset=utf-8');

    return 'ok';
});

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

// Запасной вариант, если перезапись когда-нибудь отключат: /index.php?r=путь
if (in_array($path, [APP_BASE . '/index.php', APP_BASE . '/', APP_BASE], true)
    && isset($_GET['r'])) {
    $path = APP_BASE . '/' . ltrim((string) $_GET['r'], '/');
}

$match = $router->match($method, $path);

if ($match === null) {
    $view->render('errors/404.php', [
        'title' => 'Страница не найдена',
        'path' => $path,
    ], 404);

    return;
}

// 7. Право маршрута (§5, решение 67). Проверка идёт за роутингом: право известно только что
//    разобранному маршруту, а группа — из параметров пути. Соединение открывается здесь, а не
//    раньше, потому что база нужна не всем: у входа и у ответа «приложение живо» права
//    нет, и страница входа обязана работать тогда, когда базы нет вовсе, — иначе она не смогла бы
//    сказать «ошибка при подключении к базе данных». Своё соединение контроллер открывает сам:
//    на страницу их выходит два, и это цена того, что часть страниц обходится без базы.
$user = null;
$pageGroup = '';
$pageLatin = '';
$calendarUrl = '';
$statsUrl = '';

// Адрес пункта меню «Суммарные баллы» — сумма группы страницы (решение 87). Собирается он ниже,
// вместе с прочими адресами меню: до шлюза группа страницы неизвестна.
$sumUrl = '';

// Группа значением адреса (`?group=…`) — примета общих экранов (решение 87): группы в пути у них
// нет, а меню на них должно остаться в той же группе. Читается адрес здесь, в единственной точке
// входа, а шлюз получает примету готовым доводом — как и признак закрытой базы: `$_GET` он
// не читает. Что с приметой делать, решает шлюз (`AuthGate::takesHint`), здесь только чтение.
$groupHint = isset($_GET['group']) && is_string($_GET['group']) ? $_GET['group'] : '';

if ($match->right !== null) {
    $pdo = Connection::create((array) $config->get('db', []), $sqlLog);
    $groupRepo = new GroupRepository($pdo);
    $gate = new AuthGate(
        new UserRepository(
            $pdo,
            (string) $config->get('auth.lookup_secret', ''),
            (int) $config->get('auth.password_cost', 10),
        ),
        $groupRepo,
        $view,
        url('/login'),
    );

    // Закрыта ли база на техобслуживание — точка входа спрашивает здесь: соединение уже открыто,
    // а шлюз по своему устройству соединения не заводит, он работает с готовыми репозиториями.
    // Признак уходит доводом, а правило остаётся в шлюзе (решение 68): закрытая база закрыта всем,
    // кроме держателя «Техобслуживания».
    $closed = (new MetaRepository($pdo))->maintenance();

    if (!$gate->handle($match->right, $match->params, $closed, $groupHint)) {
        return;
    }

    $user = $gate->user();
    $pageGroup = $gate->group();
    $pageLatin = $gate->latin();

    // Адрес дня для пункта меню «Календарь работы» (решение 97). День — текущий момент минус
    // «сдвиг дня» (настройка calendar.day_offset, §16): сутки считаются начавшимися раньше
    // полуночи. Настройку читает ровно это место, и читается она для меню: экраны дня, суммы
    // и статистики берут день из адреса, а «сегодня» считают по часам сервера.
    $settings = new Settings($config, new SettingsRepository($pdo));
    $today = DateText::today($settings->int('calendar.day_offset'));

    // Группа у пункта — та же, о которой страница (решение 87): сначала из адреса, а если адрес
    // группы не называл — своя. Берётся она латиницей: адрес с русским именем группы маршрут
    // не примет (решение 83). Своя группа спрашивается у базы один раз и только тогда, когда
    // её в адресе нет.
    $menuLatin = $pageLatin;

    if ($menuLatin === '' && $user !== null) {
        $own = $groupRepo->byRussian($user->group());
        $menuLatin = $own === null ? '' : (string) $own['Instrument'];
    }

    // Пусто там, где группа не нашлась: пункт меню тогда печатается словами, без ссылки (§5).
    // Показывает его разметка и только тому, у кого есть право «Просмотр» на группу страницы, —
    // то же право, каким открывается сам экран дня.
    $calendarUrl = $menuLatin === '' ? '' : '/day/' . rawurlencode($menuLatin) . '/' . $today;

    // Адрес пункта меню «Статистика» (решение 107) — статистика за весь учётный период. Собран он
    // здесь же и из того же, что адрес дня: группа страницы и день. День в нём, правда, ничего
    // не выбирает — «весь период» это третий уровень показа, а его ни месяц, ни год не читают
    // (`StatsRepository`). Взят он затем, чтобы адрес остался таким же, как у столбцов статистики
    // и у списка групп: уровня без даты у этого экрана нет. Уровень показа идёт значением адреса
    // (`?level=3`) — тем же, каким его открывает список групп, и тем же, что стоит в шапке
    // самого экрана статистики.
    $statsUrl = $menuLatin === ''
        ? ''
        : '/statistics/' . rawurlencode($menuLatin) . '/' . $today
            . '?level=' . StatsRepository::LEVEL_YEARS;

    // Адрес пункта меню «Суммарные баллы» (решение 87, уточняет прежнюю запись «не липнет он один»):
    // это сумма группы страницы, а не главная. Экранов у суммы два — главная и `/sum/{группа}` —
    // и главная перенаправляет на сумму **своей** группы (§5): человек, стоящий в чужой группе,
    // попал бы по ссылке на неё в свою. Группа берётся та же, что у остальных пунктов меню,
    // и латиницей: адреса с русским именем группы маршрут не примет (решение 83). Группы не нашлось —
    // адреса нет, и пункт печатается словами, как «Календарь работы»; главная от этого не пропадает:
    // её открывает сам адрес `/`, и это по-прежнему дверь к сумме своей группы.
    $sumUrl = $menuLatin === '' ? '' : '/sum/' . rawurlencode($menuLatin);
}

// Кто вошёл — в общие значения вида: раскладка печатает его имя, а контроллер дня по нему решает,
// показывать ли ссылку правки. На страницах без права вошедшего никто не спрашивал, и там значение
// пустое: это форма входа и ответ «приложение живо» — они базы не касаются вовсе.
$view->share('user', $user);

// Группа страницы — туда же: раскладка берёт её для липкого меню (решение 87), а контроллеры
// «своих» экранов — вместо `User::group()`, когда группа названа в адресе (решение 83). Оба
// значения — от шлюза, и он один знает и латиницу из адреса, и русское имя группы из базы.
$view->share('pageGroup', $pageGroup);
$view->share('pageLatin', $pageLatin);

// Имя экрана — туда же: по нему каркас отмечает пункт меню, под которым стоит страница, и печатает
// его словами, без ссылки (решения 102 и 108). Имя даёт маршрут, а не путь запроса: у экрана бывает
// несколько адресов, и сверка путей отмечала пункт только на одном из них — на дне с другой датой,
// на правке дня и на карточке человека не подсвечивался никто. Пусто у страниц без экрана (вход,
// ответ «приложение живо»), и меню там тоже нет.
$view->share('currentMenu', (string) ($match->menu ?? ''));

// Адреса пунктов меню — «Суммарные баллы», «Календарь работы» и «Статистика» — туда же: все три
// собраны из группы страницы, а группа известна шлюзу. Пусто у страниц без права: там меню и нет.
$view->share('calendarUrl', $calendarUrl);
$view->share('statsUrl', $statsUrl);
$view->share('sumUrl', $sumUrl);

// Хвост группы у общих экранов (`?group=…`) — туда же и по той же причине (решение 87): собран он
// из группы страницы. Считается он здесь, а не в каркасе, потому что берут его трое: каркас —
// для ссылок меню, шаблоны общих экранов — для адреса формы, и контроллеры тех же экранов — для
// ответа на действие. Считанный в каркасе, он был бы не виден ни форме, ни контроллеру, и человек
// после сохранения «Параметров» попадал бы в свою группу. Правило — одно на всех (`Menu::tail`).
$view->share('groupTail', $user === null ? '' : Menu::tail($pageLatin, $pageGroup, $user->group()));

$result = ($match->handler)($match->params);

if (is_string($result)) {
    echo $result;
}
