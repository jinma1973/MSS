<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Http\Controller\SettingsMaintenanceController;
use App\Infrastructure\Database\MetaRepository;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Экран «Техобслуживание» — закрыть и открыть базу (architecture.md §5 и §16, решение 95).
 *
 * Проверка сторожит две вещи, и обе — про то, что ошибку на этом экране видно позже всех:
 *
 *   - **разметка.** Собранная настоящим видом из тех же данных, что отдаёт контроллер: чем база
 *     является сейчас, какая кнопка стоит и что на ней написано. Здесь важнее обычного то, чего
 *     на экране **нет**: второй кнопки («переключить»), поля с группой и подтверждения. Кнопка
 *     называет то, что случится, и от состояния базы в базе она не зависит — в этом и смысл
 *     решения 95; состояние читается на странице, а не угадывается по кнопке;
 *   - **запись.** Переключатель — одна строка таблицы «Maintenance» (§9), и она обновляется,
 *     а не вставляется. Отсюда два случая, которых нет ни у одного другого экрана: запись того же
 *     значения не заводит вторую строку, а пропавшая строка не запирает сайт — без неё база
 *     открыта (`MetaRepository::maintenance`), и это уже проверено чтением.
 *
 * Строка переключателя — не своя: она одна на всю базу, и завести «свою» нечего. Поэтому проверка
 * запоминает состояние до правки и возвращает его в `finally` (решение 70), а если строки в копии
 * не было вовсе — убирает за собой ту, которую сама завела. Оставленная строка «0» ничего
 * в поведении не меняет: база открыта и без неё, — но в таблице, у которой строка одна на всю
 * систему, она осталась бы уже правкой проверки, а не данными копии.
 */
final class MaintenanceChecks
{
    /** Отметка формы: у выдуманной страницы своя, настоящая здесь не нужна. */
    private const CSRF = 'отметка-проверки';

    /** Случаи на базе — одним списком: он же уходит в пропуски там, где копии нет. */
    private const BASE_CASES = [
        'Переключатель записан',
        'Строка одна',
        'Строки нет — база открыта',
        'Состояние возвращено',
    ];

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        // Разметка базы не требует: её беды — это беды шаблона.
        self::attempt($runner, 'Разметка экрана «Техобслуживание»', static function () use ($runner): void {
            self::markup($runner);
        });

        if ($pdo === null) {
            // Страница /_tests должна открываться и там, где копии нет: случаи на базе честно
            // помечаются пропущенными, а не делают вид, что прошли.
            $runner->group('Экран «Техобслуживание»: переключатель');

            foreach (self::BASE_CASES as $case) {
                $runner->skip($case, 'нет соединения с базой: проверяется там, где доступна копия vh42745_1');
            }

            return;
        }

        try {
            self::base($runner, $pdo);
        } catch (Throwable $e) {
            $runner->group('Экран «Техобслуживание»: переключатель');
            $runner->fail('Случаи на базе', 'не проверено: ' . $e->getMessage());
        }
    }

    // ─── Разметка ───────────────────────────────────────────────────────────────

    /**
     * Разметка экрана в обоих состояниях базы: слово о состоянии, одна кнопка и её имя.
     *
     * Проверяются оба состояния, потому что экран их различает разметкой: если однажды кнопка
     * перестанет зависеть от состояния, здесь это будет видно сразу — обе разметки станут одинаковыми.
     */
    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Экран «Техобслуживание»: разметка');

        $open = self::html(false, null, []);
        $closed = self::html(true, null, []);

        foreach ([['Открытая база', $open], ['Закрытая база', $closed]] as [$name, $html]) {
            $runner->assertTrue(
                str_contains($html, '<form method="post" action="' . url('/settings/maintenance') . '">'),
                $name . ': форма отправляется на адрес экрана, а не на чужой'
            );
            $runner->assertTrue(
                str_contains($html, '<input name="_csrf" type="hidden" value="' . self::CSRF . '">'),
                $name . ': форма приходит с отметкой страницы — без неё запрос не разбирается (§10)'
            );
            $runner->assertTrue(
                substr_count($html, 'name="action"') === 1,
                $name . ': кнопка на экране одна — двух дорог к одному делу не заводится'
            );
            $runner->assertTrue(
                !str_contains($html, 'name="group"') && !str_contains($html, 'name="norm"'),
                $name . ': переключатель про всю базу, а не про группу: ни группы, ни нормы на экране нет'
            );
            $runner->assertTrue(
                !str_contains($html, 'value="toggle"'),
                $name . ': кнопки «переключить» нет — она делала бы не то, что на ней написано'
            );
            $runner->assertTrue(
                str_contains($html, 'Сейчас: <b>'),
                $name . ': состояние базы написано на экране, а не оставлено на память смотрящего'
            );
        }

        // Открытая база: кнопка закрывает, и она это и говорит.
        $runner->assertTrue(str_contains($open, 'Сейчас: <b>открыта</b>'), 'Открытая база так и называется');
        $runner->assertTrue(
            str_contains($open, 'value="close">Закрыть базу'),
            'И кнопка на ней — «Закрыть базу»: имя кнопки и есть то, что случится'
        );
        $runner->assertTrue(
            !str_contains($open, 'Открыть базу'),
            'А кнопки «Открыть базу» на открытой базе нет: она бы ничего не делала'
        );

        // Закрытая база: зеркально.
        $runner->assertTrue(
            str_contains($closed, 'Сейчас: <b>закрыта на техобслуживание</b>'),
            'Закрытая база названа закрытой на техобслуживание'
        );
        $runner->assertTrue(
            str_contains($closed, 'value="open">Открыть базу'),
            'И кнопка на ней — «Открыть базу»'
        );
        $runner->assertTrue(!str_contains($closed, 'Закрыть базу'), 'А закрывать на закрытой базе нечего');

        // Слова, без которых экран был бы опасен: кого закрытие не касается, что оно не делает
        // с данными и что бывает без строки переключателя.
        $runner->assertTrue(
            str_contains($open, 'держателей права «Техобслуживание»'),
            'Сказано, кого закрытая база не касается: держателей «Техобслуживания» (решение 68)'
        );
        $runner->assertTrue(
            str_contains($open, 'не меняет: ни дни, ни люди, ни нормы от него не трогаются'),
            'И что данных закрытие не меняет: ни дни, ни люди, ни нормы от него не трогаются'
        );
        $runner->assertTrue(
            str_contains($open, 'запирает вход, а не работу'),
            'И что запирается вход, а не работа: за этим и закрывают базу'
        );
        $runner->assertTrue(
            str_contains($open, 'база считается открытой'),
            'И что без строки переключателя база открыта, а строку заводит первое закрытие'
        );

        // Слово о прошлом действии и отказ — на экране, а не только в сессии.
        $withWords = self::html(false, 'База закрыта на техобслуживание.', ['беда']);

        $runner->assertTrue(
            str_contains($withWords, 'База закрыта на техобслуживание.'),
            'Слово о прошлом действии видно'
        );
        $runner->assertTrue(str_contains($withWords, 'беда'), 'И отказ виден');
    }

    // ─── Случаи на базе ─────────────────────────────────────────────────────────

    /**
     * Запись переключателя: закрыть, открыть, записать то же самое и — если строки в копии
     * не было — завести её и убедиться, что без неё база открыта.
     *
     * Состояние до правки запоминается здесь и возвращается в `finally`: строка переключателя одна
     * на всю систему, и второй «своей» проверке взять неоткуда (решение 70).
     */
    private static function base(CheckRunner $runner, PDO $pdo): void
    {
        $meta = new MetaRepository($pdo);
        $had = self::rows($pdo) > 0;
        $before = $meta->maintenance();

        try {
            self::attempt($runner, 'Переключатель записан', static function () use ($runner, $meta, $pdo): void {
                self::written($runner, $meta, $pdo);
            });
            self::attempt($runner, 'Строка одна', static function () use ($runner, $meta, $pdo): void {
                self::single($runner, $meta, $pdo);
            });

            if ($had) {
                // Строка есть — и это правильно: удалять единственную строку переключателя проверка
                // не станет, а случай «без строки» останется пропущенным. Он скажет своё там, где
                // строки нет, и промолчит здесь — это честнее выдуманной проверки.
                $runner->group('Экран «Техобслуживание»: переключатель');
                $runner->skip(
                    'Строки нет — база открыта',
                    'строка переключателя в копии есть: удалять её проверка не станет (§9)'
                );
            } else {
                self::attempt($runner, 'Строки нет — база открыта', static function () use ($runner, $meta, $pdo): void {
                    self::withoutRow($runner, $meta, $pdo);
                });
            }
        } finally {
            self::restore($pdo, $meta, $had, $before);
        }

        self::attempt($runner, 'Состояние возвращено', static function () use ($runner, $meta, $pdo, $had, $before): void {
            self::restored($runner, $meta, $pdo, $had, $before);
        });
    }

    /**
     * Закрытие и открытие записываются и читаются обратно, а в базе лежат числами.
     *
     * Числа проверяются затем же, зачем и слово: переключатель читают и v2-скрипты, и точка входа,
     * и в колонке всегда лежали `1` и `0`. Пустая строка вместо нуля читалась бы как «открыто» —
     * то есть сходилась бы по смыслу и расходилась бы с тем, что записано.
     */
    private static function written(CheckRunner $runner, MetaRepository $meta, PDO $pdo): void
    {
        $runner->group('Экран «Техобслуживание»: переключатель');

        $meta->setMaintenance(true);

        $runner->assertTrue($meta->maintenance(), 'Закрытие записано: слой читает закрытую базу');
        $runner->assertSame(1, self::inBase($pdo), 'И в базе лежит единица — так писал переключатель и в v2');

        $meta->setMaintenance(false);

        $runner->assertTrue(!$meta->maintenance(), 'Открытие записано: слой читает открытую базу');
        $runner->assertSame(0, self::inBase($pdo), 'И в базе лежит ноль: переключатель пишет число');
    }

    /**
     * Запись того же значения — самый частый случай на живом экране: человек нажал «Открыть базу»
     * на уже открытой. Строка от этого второй не становится, а значение остаётся тем же.
     *
     * Это и сторож §9: переключатель — одна строка, и вставка на обычном пути сделала бы её двумя.
     */
    private static function single(CheckRunner $runner, MetaRepository $meta, PDO $pdo): void
    {
        $runner->group('Экран «Техобслуживание»: переключатель');

        $meta->setMaintenance(false);
        $meta->setMaintenance(false);
        $meta->setMaintenance(true);
        $meta->setMaintenance(true);

        $runner->assertSame(1, self::rows($pdo), 'Строка у переключателя одна, и запись её не размножает (§9)');
        $runner->assertSame(1, self::inBase($pdo), 'А после всех записей база закрыта ровно так, как её закрыли');
    }

    /**
     * Строки нет — база открыта, и это не беда сайта; а закрыть её без строки всё равно можно:
     * запись заводит её сама (`MetaRepository::setMaintenance`).
     *
     * Случай идёт только там, где строки в копии не было: свою строку проверка завела сама, и её же
     * убирает — «пропавший переключатель» иначе не показать, не удалив чужую строку.
     */
    private static function withoutRow(CheckRunner $runner, MetaRepository $meta, PDO $pdo): void
    {
        $runner->group('Экран «Техобслуживание»: переключатель');

        $meta->setMaintenance(true);

        $runner->assertTrue($meta->maintenance(), 'Без строки базу всё равно можно закрыть: запись её заводит');
        $runner->assertSame(1, self::rows($pdo), 'И заводит ровно одну строку');

        $pdo->exec('DELETE FROM Maintenance');

        $runner->assertTrue(
            !$meta->maintenance(),
            'А без строки база открыта: пропажа переключателя сайт не запирает'
        );
    }

    /**
     * Уборка: переключатель возвращается таким, каким был. Строку, заведённую проверкой, она убирает
     * за собой — своей строки у проверки здесь быть не может, а чужая правка в таблице, у которой
     * строка одна на всю систему, осталась бы уже правкой проверки.
     */
    private static function restored(
        CheckRunner $runner,
        MetaRepository $meta,
        PDO $pdo,
        bool $had,
        bool $before,
    ): void {
        $runner->group('Экран «Техобслуживание»: переключатель');

        $runner->assertSame(
            $before,
            $meta->maintenance(),
            'Переключатель возвращён, каким был: ' . ($before ? 'база снова закрыта' : 'база снова открыта')
        );
        $runner->assertSame(
            $had,
            self::rows($pdo) > 0,
            'А строка переключателя — на месте: или её и не было, тогда проверка убрала свою'
        );
    }

    // ─── Помощники ──────────────────────────────────────────────────────────────

    /**
     * Разметка экрана, собранная настоящим видом из тех же данных, что отдаёт контроллер.
     *
     * @param list<string> $errors
     */
    private static function html(bool $closed, ?string $flash, array $errors): string
    {
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);

        return $view->renderPartial('settings/maintenance.php', SettingsMaintenanceController::screenData(
            $closed,
            $flash,
            $errors,
        ) + ['csrf' => self::CSRF]);
    }

    /**
     * Значение переключателя прямо из базы: так проверяется то, что записано, а не то, что прочитано
     * слоем. Пустая строка и `NULL` здесь различимы нарочно — переключатель пишет числа.
     */
    private static function inBase(PDO $pdo): ?int
    {
        $statement = $pdo->query('SELECT Maintenance FROM Maintenance LIMIT 1');

        if ($statement === false) {
            return null;
        }

        $value = $statement->fetchColumn();

        return $value === false || $value === null ? null : (int) $value;
    }

    /** Сколько строк у переключателя. Одна — по §9; больше одной — уже находка, и о ней скажут. */
    private static function rows(PDO $pdo): int
    {
        $statement = $pdo->query('SELECT COUNT(*) FROM Maintenance');

        return $statement === false ? 0 : (int) $statement->fetchColumn();
    }

    /**
     * Вернуть переключатель как было. Строку, которой до проверки не было, убираем: оставленная,
     * она ничего не меняет в поведении, но это была бы уже наша правка.
     */
    private static function restore(PDO $pdo, MetaRepository $meta, bool $had, bool $before): void
    {
        if ($had) {
            $meta->setMaintenance($before);

            return;
        }

        $pdo->exec('DELETE FROM Maintenance');
    }

    /**
     * Непредвиденная беда в случае — это непройденный случай, а не остановка всего прогона:
     * остальные случаи ещё могут сказать своё, а уборка всё равно выполнится.
     */
    private static function attempt(CheckRunner $runner, string $name, callable $body): void
    {
        try {
            $body();
        } catch (Throwable $e) {
            $runner->fail($name, 'случай не выполнен: ' . $e->getMessage());
        }
    }
}
