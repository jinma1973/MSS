<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Http\Controller\HealthController;
use App\Support\Config\Config;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Диагностика: /_health (architecture.md §16).
 *
 * Страница эта раньше стояла на главной и печатала заодно список групп со ссылками на сумму
 * и статистику — временную замену страницы групп v2. Список ушёл туда, где группы правят
 * (`/settings/groups`), а главная занялась своим делом — переходом на учёт своей группы. Здесь
 * проверяется то, что на этой странице осталось, и проверяется с двух сторон:
 *
 *   - **разметка** собирается настоящим `View` из того же шаблона, что и на сайте, — на выдуманных
 *     ответах базы. Так видно то, чего на живой базе не видно: как страница говорит об отказе
 *     соединения, что печатает про таблицы и что показывает про сессию;
 *   - **живая база** — тем же разбором, каким пользуется страница (`HealthController::inspect`).
 *     Разбор берётся у контроллера, а не переписывается здесь: две копии одного набора запросов
 *     разошлись бы, и обе остались бы правы по-своему.
 *
 * Отдельно проверяется то, чего на странице быть не должно: **реквизитов базы**. Страница
 * показывает устройство системы, и показывает его тому, у кого есть право «Техобслуживание»,
 * но пароль и имя пользователя базы не показываются никому (§10). Проверка берёт их из настоящих
 * настроек и ищет в собранной разметке: так это правило проверяется на том самом значении,
 * которое и надо было бы спрятать.
 *
 * Без базы случаи на соединении помечаются пропущенными: страница /_tests должна открываться
 * и там, где копии нет. Разметка при этом проверяется всё равно — она от базы не зависит.
 */
final class HealthChecks
{
    /** Выдуманный ответ базы: страница про него ничего не знает, а печатает его как есть. */
    private const VERSION = '10.5.27-MariaDB-проверка';
    private const SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';
    private const TABLES = 42;

    /**
     * Числа строк по таблицам — по списку самого контроллера, а не по своему.
     *
     * @return array<string, int>
     */
    private static function counts(): array
    {
        $counts = [];
        $number = 0;

        foreach (HealthController::COUNTED as $table) {
            $counts[$table] = $number;
            $number++;
        }

        return $counts;
    }

    public static function run(CheckRunner $runner, ?PDO $pdo, Config $config): void
    {
        // Разметка базы не требует: её беды — это беды шаблона.
        self::attempt($runner, 'Разметка диагностики', static function () use ($runner, $config): void {
            self::markup($runner, $config);
        });
        self::attempt($runner, 'Отказ соединения', static function () use ($runner, $config): void {
            self::trouble($runner, $config);
        });
        self::attempt($runner, 'Реквизиты базы', static function () use ($runner, $config): void {
            self::secrets($runner, $config);
        });
        self::attempt($runner, 'Что ушло со страницы', static function () use ($runner, $config): void {
            self::moved($runner, $config);
        });

        if ($pdo === null) {
            $runner->group('Диагностика: живая база');
            $runner->skip(
                'Разбор базы',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        self::attempt($runner, 'Разбор базы', static function () use ($runner, $pdo, $config): void {
            self::live($runner, $pdo, $config);
        });
    }

    /**
     * Что видит человек, когда база отвечает: устройство системы, версия сервера, режим сессии
     * и числа строк по таблицам.
     */
    private static function markup(CheckRunner $runner, Config $config): void
    {
        $runner->group('Диагностика: разметка');

        $db = [
            'ok' => true,
            'error' => '',
            'version' => self::VERSION,
            'tables' => self::TABLES,
            'sql_mode' => self::SQL_MODE,
            'counts' => self::counts(),
        ];
        $html = self::html($config, $db);

        $runner->assertTrue(str_contains($html, 'Каркас работает'), 'Страница называет себя');
        $runner->assertTrue(str_contains($html, '<td>PHP</td><td>' . PHP_VERSION . '</td>'), 'Версия PHP напечатана');
        $runner->assertTrue(
            str_contains($html, '<code>' . $config->directory() . '</code>'),
            'Каталог настроек напечатан: по нему видно, что реквизиты лежат вне веб-корня'
        );
        $runner->assertTrue(
            str_contains($html, 'бездействие до ' . self::idle($config) . ' с'),
            'Срок бездействия сессии — тот же, что у приложения'
        );
        // Слово о скором конце сессии — предупреждение, а не отказ (решение 130): оно стоит здесь
        // той же разметкой, что и на всякой странице (layout.php), и цвет у него общий со всеми
        // предупреждениями сайта. Сверить это надо именно здесь: страница диагностики — тот экран,
        // где видно, как выглядит слово до того, как сессия кончилась.
        $runner->assertTrue(
            str_contains($html, '<p id="session-warning" class="warning" hidden>'),
            'Слово о сессии — предупреждение: цвет у него общий, а не цвет отказа'
        );

        $runner->assertTrue(str_contains($html, 'Соединение установлено.'), 'Про соединение сказано словом, а не цветом');
        $runner->assertTrue(str_contains($html, '<td>Сервер</td><td>' . self::VERSION . '</td>'), 'Версия сервера — та, что ответила база');
        $runner->assertTrue(str_contains($html, '<code>' . self::SQL_MODE . '</code>'), 'Режим сессии напечатан целиком, а не сокращённо');
        $runner->assertTrue(
            str_contains($html, '<td>Таблиц в базе</td><td>' . self::TABLES . '</td>'),
            'Число таблиц напечатано числом'
        );

        foreach (self::counts() as $table => $count) {
            $runner->assertTrue(
                str_contains($html, '<td>' . $table . '</td><td>' . $count . '</td>'),
                'Строк в таблице «' . $table . '» — ' . $count
            );
        }

        $runner->assertTrue(
            !str_contains($html, 'Соединение не установлено'),
            'О беде не сказано там, где беды нет'
        );
    }

    /**
     * Что видит человек, когда база не отвечает: слово о беде, её причина и что с этим делать.
     *
     * Причина печатается как есть: она нужна тому, кто пришёл на эту страницу, — иному она
     * и не показана (право «Техобслуживание»).
     */
    private static function trouble(CheckRunner $runner, Config $config): void
    {
        $runner->group('Диагностика: отказ соединения');

        $html = self::html($config, [
            'ok' => false,
            'error' => 'SQLSTATE[HY000] [1045] Access denied for user',
            'version' => '',
            'tables' => 0,
            'sql_mode' => '',
            'counts' => [],
        ]);

        $runner->assertTrue(str_contains($html, 'Соединение не установлено.'), 'Про отказ сказано словами');
        $runner->assertTrue(
            str_contains($html, 'SQLSTATE[HY000] [1045] Access denied for user'),
            'Причина отказа напечатана: без неё страница бесполезна'
        );
        $runner->assertTrue(
            str_contains($html, 'config/local.php'),
            'И сказано, где искать реквизиты'
        );
        $runner->assertTrue(!str_contains($html, 'Соединение установлено'), 'Успеха при отказе не объявляют');
        $runner->assertTrue(!str_contains($html, '<td>Сервер</td>'), 'И чисел, которых не узнали, не печатают');
        $runner->assertTrue(!str_contains($html, '<td>Таблиц в базе</td>'), 'Ни одной строки о базе, которой нет');
    }

    /**
     * Реквизиты базы на странице не показываются: ни пароль, ни имя пользователя (§10).
     *
     * Проверяется на настоящих настройках — тех самых, которые и надо было бы спрятать. Пустое
     * значение не проверяется вовсе: искать в разметке пустую строку бессмысленно, и такая
     * проверка была бы зелёной всегда.
     */
    private static function secrets(CheckRunner $runner, Config $config): void
    {
        $runner->group('Диагностика: реквизиты базы');

        $html = self::html($config, [
            'ok' => true,
            'error' => '',
            'version' => self::VERSION,
            'tables' => self::TABLES,
            'sql_mode' => self::SQL_MODE,
            'counts' => self::counts(),
        ]);

        foreach (['db.password' => 'пароль базы', 'db.user' => 'имя пользователя базы'] as $key => $what) {
            $secret = (string) $config->get($key, '');

            if ($secret === '') {
                $runner->skip(
                    'Реквизит «' . $key . '»',
                    'в настройках он пуст: искать нечего'
                );

                continue;
            }

            $runner->assertTrue(
                !str_contains($html, $secret),
                'На странице нет ' . $what . ' — ни целиком, ни куском'
            );
        }

        // Имени базы на странице тоже нет: она показывает устройство системы, а не её реквизиты.
        $name = (string) $config->get('db.name', '');

        if ($name !== '') {
            $runner->assertTrue(!str_contains($html, $name), 'И имени базы на странице нет');
        }
    }

    /**
     * Чего на странице больше нет и что появилось вместо.
     *
     * Список групп ушёл на `/settings/groups`: он стоял здесь временно, пока экрана не было,
     * и вместе с ним ушли ссылки на сумму и статистику. Осталась заметка о главной — иначе
     * с этой страницы некуда было бы понять, куда делась прежняя главная.
     */
    private static function moved(CheckRunner $runner, Config $config): void
    {
        $runner->group('Диагностика: что ушло со страницы');

        $html = self::html($config, [
            'ok' => true,
            'error' => '',
            'version' => self::VERSION,
            'tables' => self::TABLES,
            'sql_mode' => self::SQL_MODE,
            'counts' => self::counts(),
        ]);

        $runner->assertTrue(
            !str_contains($html, url('/sum/')),
            'Ссылок на сумму групп на странице нет: список ушёл на /settings/groups'
        );
        $runner->assertTrue(
            !str_contains($html, url('/statistics/')),
            'И ссылок на статистику тоже'
        );
        $runner->assertTrue(
            str_contains($html, '<a href="' . url('/') . '">'),
            'Заметка о главной на месте: с этой страницы видно, куда она делась'
        );
        $runner->assertTrue(
            str_contains($html, '<a href="' . url('/_ping') . '">'),
            'И проверка маршрута на месте'
        );
        $runner->assertTrue(
            str_contains($html, '<a href="' . url('/_tests') . '">'),
            'Проверки со страницы открываются'
        );
    }

    /**
     * Живая база: разбор — тем же кодом, что у страницы, и напечатано то же, что разобрано.
     *
     * Здесь важен не только разбор, но и то, что страница печатает именно его: числа берутся
     * из ответа базы, а не из воздуха, и сверяются с разметкой, собранной из того же ответа.
     */
    private static function live(CheckRunner $runner, PDO $pdo, Config $config): void
    {
        $runner->group('Диагностика: живая база');

        $db = HealthController::inspect($pdo);

        $runner->assertTrue($db['ok'], 'База копии отвечает: ' . ($db['error'] === '' ? 'без бед' : $db['error']));
        $runner->assertTrue($db['version'] !== '', 'Версия сервера прочитана: «' . $db['version'] . '»');
        $runner->assertTrue($db['tables'] > 0, 'Таблицы в базе есть: ' . $db['tables']);
        $runner->assertSame(
            HealthController::COUNTED,
            array_keys($db['counts']),
            'Числа собраны по всем таблицам списка, и ни одной лишней'
        );

        foreach ($db['counts'] as $table => $count) {
            $runner->assertTrue($count >= 0, 'Строк в таблице «' . $table . '» — ' . $count);
        }

        $html = self::html($config, $db);

        $runner->assertTrue(
            str_contains($html, '<td>Сервер</td><td>' . $db['version'] . '</td>'),
            'Напечатана та же версия, что ответила база'
        );

        foreach ($db['counts'] as $table => $count) {
            $runner->assertTrue(
                str_contains($html, '<td>' . $table . '</td><td>' . $count . '</td>'),
                'И то же число строк в таблице «' . $table . '»'
            );
        }
    }

    // ─── Помощники ──────────────────────────────────────────────────────────────

    /**
     * Непредвиденная беда в случае — это непройденный случай, а не остановка всего прогона:
     * остальные случаи ещё могут сказать своё.
     */
    private static function attempt(CheckRunner $runner, string $name, callable $body): void
    {
        try {
            $body();
        } catch (Throwable $e) {
            $runner->fail($name, 'случай не выполнен: ' . $e->getMessage());
        }
    }

    /**
     * Разметка страницы, собранная настоящим видом.
     *
     * Общие значения — те же, что кладёт точка входа: срок бездействия сессии страница читает
     * как обычную переменную, и без него она напечатала бы ноль (tests/Checks/SqlLogChecks.php).
     *
     * @param array{ok: bool, error: string, version: string, tables: int, sql_mode: string,
     *              counts: array<string, int>} $db
     */
    private static function html(Config $config, array $db): string
    {
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', [
            'sessionIdle' => self::idle($config),
        ]);

        return $view->renderPartial('health.php', ['config' => $config, 'db' => $db]);
    }

    /**
     * Срок бездействия сессии — из тех же настроек, что читает точка входа (index.php).
     */
    private static function idle(Config $config): int
    {
        return (int) $config->get('app.session.idle', 1800);
    }
}
