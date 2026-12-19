<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Auth\Rights;
use App\Domain\Auth\User;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use RuntimeException;

/**
 * Проверки каркаса: меню (§16 и решения 87, 97, 102 и 107), заголовок окна и черта под строкой
 * о вошедшем (решение 101).
 *
 * Меню — единственная часть разметки, которую видит каждая страница, и правка в нём видна сразу
 * всем экранам. Проверяются поэтому не данные, а показ: состав и порядок пунктов, адрес, куда
 * ведёт новый пункт, и то, что пункт на своей же странице печатается словами, а не ссылкой
 * (решение 102). Ни базы, ни настроек случаям не нужно: каркас рисуется настоящим `View`
 * с теми значениями, которые кладёт ему точка входа, и всё, что проверка видит, — эта разметка.
 *
 * Перечень пунктов и уровень показа записаны здесь ЗАНОВО, а не взяты из каркаса и не прочитаны
 * из `StatsRepository`: проверка, которая зовёт тот же код, повторила бы его ответ и осталась бы
 * зелёной при любой ошибке в нём. Уровень «весь учётный период» — третий (§7), и связь «третий
 * уровень — весь период» держит `StatisticsChecks` (`StatsController::level`), а здесь держится
 * то, что адрес пункта несёт именно его: вдвоём эти случаи и закрывают правило.
 *
 * Заголовок окна и черта под строкой о вошедшем стоят здесь потому, что до 18.12.2026 держались
 * только глазами (§12): «заводить их стоит вместе со следующим заходом в каркас, а не задним
 * числом — случай, написанный под уже выложенную правку, её не проверяет». Заход в каркас — этот,
 * и случай у каркаса появился в нём: каркас собирается с вошедшим, и в собранной странице видно
 * всё, что печатает каркас из-за вошедшего.
 */
final class MenuChecks
{
    /** Латиница группы страницы: из неё собираются адреса пунктов (решение 87). */
    private const LATIN = 'viola';

    /** Русское имя той же группы: по нему каркас решает, «Моя группа» это или чужая. */
    private const GROUP = 'альты';

    /**
     * День, каким его посчитала бы точка входа (решение 97). В адресе статистики он ничего
     * не выбирает: «весь период» — третий уровень показа, а его месяц и год не читают.
     */
    private const DAY = '2026-12-18';

    /** Третий уровень показа — «весь учётный период» (§7, `StatsRepository::LEVEL_YEARS`). */
    private const LEVEL_YEARS = 3;

    /** Разделитель пунктов меню — как в v2 (`class='menu'`). */
    private const SEPARATOR = ' | ';

    public static function run(CheckRunner $runner): void
    {
        $runner->group('Каркас: меню, заголовок окна, черта');

        $full = self::user();
        $items = self::items(self::render($full, self::screen()));

        $runner->assertSame(self::labels(), self::labelsOf($items), 'состав и порядок пунктов меню');
        $runner->assertSame('Календарь работы', self::label($items[1]), 'перед «Статистикой» — «Календарь работы»');
        $runner->assertSame('Статистика', self::label($items[2]), '«Статистика» стоит сразу за «Календарём работы»');
        $runner->assertSame('Управление группой', self::label($items[3]), 'за «Статистикой» — «Управление группой»');
        $runner->assertSame(
            '<a href="' . self::statsAddress() . '">Статистика</a>',
            $items[2],
            'адрес пункта — статистика за весь учётный период'
        );

        // Своя же страница — не ссылка, а слова (решение 102). Путь страницы строки запроса
        // не несёт, а у пункта она есть (?level=3): без её среза у обоих адресов пункт на экране
        // статистики вёл бы на неё же.
        $here = self::items(self::render($full, self::screen([
            'currentPath' => '/statistics/' . self::LATIN . '/' . self::DAY,
        ])));
        $runner->assertSame(
            '<span class="menu_active">Статистика</span>',
            $here[2],
            'на экране статистики пункт печатается словами'
        );

        $other = self::items(self::render($full, self::screen([
            'currentPath' => '/statistics/cello/' . self::DAY,
        ])));
        $runner->assertSame(
            '<a href="' . self::statsAddress() . '">Статистика</a>',
            $other[2],
            'на статистике чужой группы пункт остаётся ссылкой'
        );

        // Заодно — прежнее правило: у «Суммарных баллов» своих адресов два (главная и сумма),
        // и текущим пункт бывает по любому из них.
        $sum = self::items(self::render($full, self::screen([
            'currentPath' => '/sum/' . self::LATIN,
        ])));
        $runner->assertSame(
            '<span class="menu_active">Суммарные баллы</span>',
            $sum[0],
            'на экране суммы текущий пункт — «Суммарные баллы»'
        );

        // Право у пункта то же, что у самого экрана статистики, — «Просмотр» на группу страницы:
        // список, где половина ссылок ведёт к отказу, — не меню, а проверка прав на человеке.
        // Администратор своей группы без «Просмотра» — самый чистый такой случай: экраны его
        // собственного права ему видны, а «Календаря работы» и «Статистики» в меню нет вовсе.
        // «Техобслуживание» здесь не выдаётся нарочно: старшее право открывает сразу всё
        // (решение 85), и случая на нём не построить.
        $without = self::labelsOf(self::items(self::render(
            new User('Жемчужин', 'Пётр', self::GROUP, new Rights(admin: true)),
            self::screen()
        )));
        $runner->assertTrue(
            !in_array('Статистика', $without, true),
            'без права «Просмотр» пункта нет вовсе'
        );
        $runner->assertTrue(
            in_array('Управление группой', $without, true),
            'при этом пункты его собственного права на месте'
        );

        // Группа не нашлась — адреса у пункта нет, и он печатается словами, без ссылки: так же,
        // как «Календарь работы» (решение 97). Пустой ссылки (`href=""`) не бывает: она вела бы
        // на ту же страницу.
        $nowhere = self::items(self::render($full, self::screen([
            'calendarUrl' => '',
            'statsUrl' => '',
        ])));
        $runner->assertSame('Календарь работы', $nowhere[1], 'без группы «Календарь работы» — словами');
        $runner->assertSame('Статистика', $nowhere[2], 'без группы «Статистика» — словами, без ссылки');

        // Заголовок окна (решение 101, ответ 9): имя системы, дефис, название экрана — так
        // называла себя страница в v2. Экран называет себя сам ($docTitle), а без названия в окне
        // остаётся одно имя системы: экрану, которому называть себя нечем, придумывать название
        // незачем. Дня недели в заголовке нет — он остался в шапке страницы.
        $titled = self::render($full, self::screen(['docTitle' => 'Работа группы альтов']));
        $runner->assertTrue(
            strpos($titled, '<title>Система учёта - Работа группы альтов</title>') !== false,
            'в заголовке окна — имя системы и название экрана'
        );
        $runner->assertTrue(
            strpos(self::render($full, self::screen()), '<title>Система учёта</title>') !== false,
            'без названия экрана в окне остаётся имя системы'
        );

        // Черта под строкой о вошедшем — из v2 (решение 101, ответ 7): там строка заканчивалась
        // <hr>. Ищется она вместе с концом строки о вошедшем, а не сама по себе: черта стоит ещё
        // и под меню, и по одной черте правило не проверить.
        $runner->assertTrue(
            strpos(self::render($full, self::screen()), '</span></div>' . "\n" . '<hr>') !== false,
            'под строкой о вошедшем стоит черта'
        );
    }

    // ─── Разметка каркаса ────────────────────────────────────────────────────────────────────

    /**
     * Значения, какими их кладёт каркасу точка входа (`index.php`): группа страницы из адреса,
     * адрес дня, адрес статистики и путь самой страницы. Путь — без строки запроса: так его
     * и читает точка входа.
     *
     * @param array<string, mixed> $over значения, которые случай меняет
     *
     * @return array<string, mixed>
     */
    private static function screen(array $over = []): array
    {
        return array_merge([
            'appName' => 'Система учёта',
            'sessionIdle' => 1800,
            'content' => '<p>Экран</p>',
            'pageGroup' => self::GROUP,
            'pageLatin' => self::LATIN,
            'calendarUrl' => '/day/' . self::LATIN . '/' . self::DAY,
            'statsUrl' => self::statsPath(),
            'currentPath' => '/day/' . self::LATIN . '/' . self::DAY,
            'sqlLog' => null,
        ], $over);
    }

    /**
     * Разметка каркаса — настоящим `View`, как её собирает страница: шаблон рендерится в строку,
     * и в ней ищется меню.
     *
     * @param array<string, mixed> $screen
     */
    private static function render(User $user, array $screen): string
    {
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);

        return $view->renderPartial('layout.php', array_merge($screen, ['user' => $user]));
    }

    /**
     * Пункты меню, как они напечатаны: строка меню разрезается по тому самому разделителю,
     * каким её собирает каркас. Так проверка видит и ссылку, и слова текущего пункта, и порядок
     * между ними — по одному куску на пункт.
     *
     * @return list<string>
     */
    private static function items(string $html): array
    {
        $start = strpos($html, '<div class="menu">');

        if ($start === false) {
            throw new RuntimeException('в разметке нет меню');
        }

        $from = $start + strlen('<div class="menu">');
        $to = strpos($html, '</div>', $from);

        if ($to === false) {
            throw new RuntimeException('меню не закрыто');
        }

        return explode(self::SEPARATOR, substr($html, $from, $to - $from));
    }

    /**
     * @param list<string> $items
     *
     * @return list<string>
     */
    private static function labelsOf(array $items): array
    {
        $labels = [];

        foreach ($items as $item) {
            $labels[] = self::label($item);
        }

        return $labels;
    }

    /** Подпись пункта: у ссылки — её слова, у текущего пункта — те же слова в <span>. */
    private static function label(string $item): string
    {
        return trim(strip_tags($item));
    }

    /**
     * Пункты меню того, у кого есть все права на группу страницы и старшее право системы:
     * так выглядит меню держателя «Техобслуживания» (§16).
     *
     * @return list<string>
     */
    private static function labels(): array
    {
        return [
            'Суммарные баллы',
            'Календарь работы',
            'Статистика',
            'Управление группой',
            'Моя группа',
            'Группы',
            'Техобслуживание',
            'Параметры',
            'Проверки',
            'Диагностика',
        ];
    }

    /**
     * Вошедший со всеми правами: меню нужно целиком, а не его половина.
     */
    private static function user(): User
    {
        return new User('Жемчужин', 'Пётр', self::GROUP, new Rights(
            view: true,
            edit: true,
            admin: true,
            service: true,
            viewOther: true,
            editOther: true,
            adminOther: true,
        ));
    }

    /** Путь статистики за весь учётный период — как его собирает точка входа (решение 107). */
    private static function statsPath(): string
    {
        return '/statistics/' . self::LATIN . '/' . self::DAY . '?level=' . self::LEVEL_YEARS;
    }

    /**
     * Ожидание адреса строится от базового пути — так же, как его читает `url()` (§1).
     *
     * Развёртывание под шлюзом разработки живёт в `/develop/`, и адреса там начинаются
     * с `/develop`, а консольный прогон базового пути не объявляет и видит те же ссылки без него.
     * Проверка, вписанная без базового пути, краснела бы только на веб-прогоне — то есть
     * на том развёртывании, которое открывает заказчик.
     */
    private static function address(string $path): string
    {
        $base = defined('APP_BASE') ? (string) APP_BASE : '';

        return $base . $path;
    }

    /** Адрес пункта «Статистика» в том виде, в каком его печатает каркас. */
    private static function statsAddress(): string
    {
        return self::address(self::statsPath());
    }
}
