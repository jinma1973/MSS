<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Group\GroupNorm;
use App\Http\Controller\SettingsGroupController;
use App\Infrastructure\Database\GroupRepository;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Экран «Группа» — норма оплаты своей группы (architecture.md §5 и §16).
 *
 * Проверка сторожит три вещи, и ни одна из них не про вёрстку ради вёрстки:
 *
 *   - **правило нормы.** Разбор поля, предел и запрет нуля живут в `GroupNorm`, и проверяются они
 *     без базы: правило — это не данные, а решение, и оно должно быть верным и там, где копии нет.
 *     Отдельно проверяется то, ради чего правило и писано: пустое поле — это «нормы нет» (`NULL`),
 *     а ноль нормой не принимается вовсе, потому что «не платят» и «нормы нет» — одно состояние
 *     (§9, решение 81);
 *   - **разметка.** Собранная настоящим видом из тех же данных, что отдаёт контроллер: заголовок,
 *     поле нормы, кнопка, и — не менее важно — то, чего на экране **нет**: полей для трёх имён
 *     группы, кнопки «снять норму» (норму снимают пустым полем), полей музыкантов. Плюс слова,
 *     которые человек обязан увидеть: что нормой считаются только дни без своей нормы и что смена
 *     нормы уже записанные дни не пересчитывает;
 *   - **запись.** Норма пишется отдельным действием (`GroupRepository::saveNorm`) и не трогает
 *     ни имён группы, ни норм других групп: чужие строки копии проверка только читает
 *     (решение 71).
 *
 * Своя группа у проверки одна и выдуманная: под её именем в копии ничего нет, а если вдруг есть —
 * проверка молчит, а не переименовывает чужое (то же решение 71). Уборка — в `finally`:
 * решение 70. Нормы четырёх настоящих групп копии не трогаются ни при каком исходе.
 */
final class GroupNormChecks
{
    /** Русское имя выдуманной группы — оно же её ключ. По нему проверка свои строки и находит. */
    private const GROUP = 'Автопроверка-нормы';

    /** Латиница выдуманной группы — её адрес. */
    private const LATIN = 'avtoproverka-normy';

    /** «Ирм» выдуманной группы — подпись в заголовках. */
    private const IRM = 'автопроверок-норм';

    /**
     * Все имена проверки — по ним идёт и поиск чужого, и уборка.
     */
    private const MINE = [self::GROUP, self::LATIN, self::IRM];

    /** Отметка формы: у выдуманной страницы своя, настоящая здесь не нужна. */
    private const CSRF = 'отметка-проверки';

    /** Норма, которой проверяется запись: дробная — в базе колонка FLOAT, и 450,50 — такая же норма, как 450. */
    private const NORM = 450.5;

    /** Норма для случая «такой группы нет»: заведомо не наша. */
    private const ORPHAN_NORM = 620.0;

    /**
     * Имя группы для выдуманной разметки: с базой оно не связано.
     */
    private const SHOWN = 'Скрипка';

    /** Случаи на базе — одним списком: он же уходит в пропуски там, где копии нет. */
    private const BASE_CASES = [
        'Норма новой группы',
        'Норма записана',
        'Имена и чужие нормы не тронуты',
        'Норма снята',
        'Группы нет',
    ];

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        // Правило и разметка базы не требуют: их беды — это беды правила и шаблона.
        self::attempt($runner, 'Правило нормы оплаты', static function () use ($runner): void {
            self::rule($runner);
        });
        self::attempt($runner, 'Разметка экрана «Группа»', static function () use ($runner): void {
            self::markup($runner);
        });

        if ($pdo === null) {
            // Страница /_tests должна открываться и там, где копии нет: случаи на базе честно
            // помечаются пропущенными, а не делают вид, что прошли.
            $runner->group('Экран «Группа»: случаи на базе');

            foreach (self::BASE_CASES as $case) {
                $runner->skip($case, 'нет соединения с базой: проверяется там, где доступна копия vh42745_1');
            }

            return;
        }

        try {
            self::base($runner, $pdo);
        } catch (Throwable $e) {
            $runner->group('Экран «Группа»: случаи на базе');
            $runner->fail('Случаи на базе', 'не проверено: ' . $e->getMessage());
        }
    }

    // ─── Правило ────────────────────────────────────────────────────────────────

    /**
     * Правило нормы: что считается пустым полем, что числом, что годится в норму и что печатается
     * обратно в поле.
     *
     * Проверяется без базы и без вида: это решение, а не данные. Числа берутся такие, какие бывают
     * в жизни (450, 450,50), и такие, какие бывают по описке («450 руб», «1 000», «12,345»).
     */
    private static function rule(CheckRunner $runner): void
    {
        $runner->group('Экран «Группа»: правило нормы');

        $runner->assertTrue(GroupNorm::isEmpty(''), 'Пустое поле — это «нормы нет», а не ошибка');
        $runner->assertTrue(GroupNorm::isEmpty('   '), 'И одни пробелы — тоже пустое поле');
        $runner->assertTrue(!GroupNorm::isEmpty('450'), 'А число пустым полем не считается');

        $runner->assertSame(450.0, GroupNorm::number('450'), 'Целое число читается числом');
        $runner->assertSame(450.5, GroupNorm::number('450,50'), 'Запятая — десятичный разделитель, как и в поле дня');
        $runner->assertSame(450.5, GroupNorm::number('450.5'), 'И точка тоже: в поле печатают и так, и так');
        $runner->assertSame(450.5, GroupNorm::number(' 450,50 '), 'Пробелы по краям не мешают');
        $runner->assertNull(GroupNorm::number(''), 'Пустое поле числом не считается');
        $runner->assertNull(GroupNorm::number('-450'), 'Отрицательной ставки за час не бывает');
        $runner->assertNull(GroupNorm::number('450 руб'), '«450 руб» — не число: знак рубля стоит рядом с полем');
        $runner->assertNull(GroupNorm::number('1 000'), 'И «1 000» с пробелом внутри — не число');
        $runner->assertNull(
            GroupNorm::number('12,345'),
            'Трёх знаков после запятой не бывает: копейки в ставке есть, десятых копейки — нет'
        );

        $runner->assertTrue(GroupNorm::allowed(450.0), 'Обычная норма годится');
        $runner->assertTrue(GroupNorm::allowed((float) GroupNorm::MAX), 'И предел годится: он предел, а не запрет');
        $runner->assertTrue(
            !GroupNorm::allowed(0.0),
            'Ноль нормой не принимается: «не платят» и «нормы нет» — одно состояние группы'
        );
        $runner->assertTrue(!GroupNorm::allowed(null), 'Пустое значение нормой тоже не является: это «нормы нет»');
        $runner->assertTrue(!GroupNorm::allowed((float) GroupNorm::MAX + 1.0), 'Больше предела — описка, а не норма');
        $runner->assertTrue(!GroupNorm::allowed(-450.0), 'Отрицательная норма не годится');

        $runner->assertSame('', GroupNorm::machine(null), 'Нормы нет — поле пустое');
        $runner->assertSame('450', GroupNorm::machine(450.0), 'Целая норма печатается без дробной части');
        $runner->assertSame('450.5', GroupNorm::machine(450.5), 'Дробная — точкой: так её принимает поле ввода');
    }

    // ─── Разметка ───────────────────────────────────────────────────────────────

    /**
     * Разметка экрана: поле нормы, слово о ней и то, чего на экране быть не должно.
     */
    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Экран «Группа»: разметка');

        // Адрес в данных — путь без базового пути: базовый путь приписывает шаблон (`url($address)`),
        // а ожидание складывается из него же. Иначе под шлюзом разработки путь удваивается.
        $address = '/settings/group';
        $html = self::html(
            self::invented(self::NORM),
            $address,
            'Норма оплаты группы «' . self::SHOWN . '» — 450,5 ₽/час.',
            [],
            true
        );

        $runner->assertTrue(
            str_contains($html, '<span class="h">Группа «' . self::SHOWN . '»</span>'),
            'Заголовок называет группу'
        );
        $runner->assertTrue(
            str_contains($html, '<form method="post" action="' . url($address) . '">'),
            'Форма отправляется на этот же адрес'
        );
        $runner->assertTrue(
            str_contains($html, '<input name="_csrf" type="hidden" value="' . self::CSRF . '">'),
            'Форма приходит с отметкой страницы: без неё запрос не разбирается (§10)'
        );
        $runner->assertTrue(str_contains($html, 'name="norm"'), 'В форме есть поле нормы');
        $runner->assertTrue(
            str_contains($html, 'value="450.5"'),
            'Норма печатается в поле точкой: это машинная запись поля ввода'
        );
        $runner->assertTrue(
            str_contains($html, '450,5 ₽/час'),
            'А рядом — словами, запятой и со знаком рубля: это запись для чтения'
        );
        $runner->assertTrue(str_contains($html, 'value="save"'), 'Кнопка сохранения названа словом «save»');

        // Чего на экране нет и почему: имена группы — дело «Техобслуживания» (решение 76),
        // норму снимают пустым полем, музыканты живут на своём экране.
        $runner->assertTrue(!str_contains($html, 'name="russian"'), 'Имён группы экран не правит');
        $runner->assertTrue(!str_contains($html, 'name="latin"'), 'И латиницы тоже');
        $runner->assertTrue(!str_contains($html, 'name="irm"'), 'И «Ирм» тоже: это дело экрана «Группы»');
        $runner->assertTrue(
            !str_contains($html, 'value="remove"'),
            'Кнопки «снять норму» нет: норму снимают пустым полем — двух дорог к одному действию не заводится'
        );
        $runner->assertTrue(!str_contains($html, 'name="surname"'), 'Музыкантов экран не трогает');
        $runner->assertTrue(!str_contains($html, 'name="admin"'), 'И прав не выдаёт');

        // Слова, без которых экран был бы загадкой: какие дни считает норма и что она не делает.
        $runner->assertTrue(
            str_contains($html, 'нет своей'),
            'Сказано, что нормой считаются только дни без своей нормы'
        );
        $runner->assertTrue(
            str_contains($html, 'не пересчитывает'),
            'И что уже записанные дни смена нормы не пересчитывает'
        );
        $runner->assertTrue(
            str_contains($html, 'Пустое поле значит'),
            'Пустое поле объяснено словами, а не оставлено на догадку'
        );
        $runner->assertTrue(
            str_contains($html, 'Ноль не принимается'),
            'И про ноль сказано: чтобы у группы не было нормы, поле оставляют пустым'
        );
        $runner->assertTrue(
            str_contains($html, (string) GroupNorm::MAX),
            'Предел нормы назван числом, а не словом «много»'
        );

        // Три имени — для сведения: без них человек не увидит, о какой группе читает.
        foreach ([self::SHOWN, 'скрипок'] as $name) {
            $runner->assertTrue(str_contains($html, $name), 'Имя группы «' . $name . '» показано для сведения');
        }

        // Группа без нормы: «нормы нет» словами и пустое поле.
        $without = self::html(self::invented(null), $address, null, [], false);

        $runner->assertTrue(str_contains($without, 'нормы нет'), 'Группа без нормы говорит «нормы нет»');
        $runner->assertTrue(
            str_contains($without, 'name="norm" type="text" size="10" value=""'),
            'И поле её пустое: так норму и снимают'
        );
        $runner->assertTrue(
            !str_contains($without, 'href="' . url('/settings/groups') . '"'),
            'Без «Техобслуживания» ссылки на список групп нет: половина ссылок в никуда — не меню'
        );
        $runner->assertTrue(
            str_contains($without, 'Техобслуживание'),
            'Но сказано, чьё это дело и где имена правятся'
        );
        $runner->assertTrue(
            str_contains(
                self::html(self::invented(null), $address, null, [], true),
                'href="' . url('/settings/groups') . '"'
            ),
            'А с «Техобслуживанием» ссылка на экран групп есть'
        );

        // Слово о прошлом действии и отказ — на экране, а не только в сессии.
        $withWords = self::html(
            self::invented(null),
            $address,
            'Норма оплаты группы «' . self::SHOWN . '» снята.',
            ['беда'],
            true
        );

        $runner->assertTrue(str_contains($withWords, 'снята.'), 'Слово о прошлом действии видно');
        $runner->assertTrue(str_contains($withWords, 'беда'), 'И отказ виден');
    }

    // ─── Случаи на базе ─────────────────────────────────────────────────────────

    /**
     * Запись нормы на выдуманной группе: заведение, запись, проверка чужих строк, снятие и отказ
     * на несуществующей группе.
     *
     * Порядок именно такой: каждый следующий случай стоит на предыдущем, а чужие нормы снимаются
     * слепком **до** первой записи и сверяются **после** последней — так проверка видит не «мы
     * ничего не делали», а «в базе ничего не изменилось» (решение 71: своя база проверке
     * не принадлежит, и нормы четырёх настоящих групп трогать нельзя).
     */
    private static function base(CheckRunner $runner, PDO $pdo): void
    {
        $groups = new GroupRepository($pdo);
        $stranger = self::stranger($groups);

        if ($stranger !== null) {
            $runner->group('Экран «Группа»: случаи на базе');
            $runner->skip(
                'Норма группы',
                'под выдуманным именем уже стоит группа «' . $stranger . '»: это не наша строка,'
                . ' и трогать её проверка не станет (решение 71)'
            );

            return;
        }

        // Уборка перед началом: прерванный прогон мог оставить наши строки.
        self::clear($pdo);

        if (!$groups->add(self::GROUP, self::LATIN, self::IRM)) {
            $runner->group('Экран «Группа»: случаи на базе');
            $runner->skip('Норма группы', 'выдуманная группа не завелась: имя занято');

            return;
        }

        $foreign = self::norms($groups);

        try {
            self::attempt($runner, 'Норма новой группы', static function () use ($runner, $groups): void {
                self::fresh($runner, $groups);
            });
            self::attempt($runner, 'Норма записана', static function () use ($runner, $groups, $pdo): void {
                self::written($runner, $groups, $pdo);
            });
            self::attempt($runner, 'Имена и чужие нормы не тронуты', static function () use ($runner, $groups, $foreign): void {
                self::untouched($runner, $groups, $foreign);
            });
            self::attempt($runner, 'Норма снята', static function () use ($runner, $groups, $pdo): void {
                self::cleared($runner, $groups, $pdo);
            });
            self::attempt($runner, 'Группы нет', static function () use ($runner, $groups): void {
                self::orphan($runner, $groups);
            });
        } finally {
            // Уборка — в finally: решение 70. Даже упав, проверка не оставляет за собой групп.
            self::clear($pdo);
        }
    }

    /**
     * Новая группа заводится без нормы: `NULL`, а не ноль.
     */
    private static function fresh(CheckRunner $runner, GroupRepository $groups): void
    {
        $runner->group('Экран «Группа»: норма и запись');

        $row = $groups->byRussian(self::GROUP);

        $runner->assertTrue($row !== null, 'Выдуманная группа заведена');
        $runner->assertNull(
            $row['НормаОплаты'] ?? null,
            'Новая группа заводится без нормы: NULL, а не ноль (§9, решение 81)'
        );
        $runner->assertSame(
            '',
            GroupNorm::machine($row['НормаОплаты'] ?? null),
            'И в поле такая норма печатается пустой строкой'
        );
    }

    /**
     * Норма записывается и читается обратно тем же числом — и в базе она лежит числом.
     */
    private static function written(CheckRunner $runner, GroupRepository $groups, PDO $pdo): void
    {
        $runner->group('Экран «Группа»: норма и запись');

        $runner->assertTrue($groups->saveNorm(self::GROUP, self::NORM), 'Норма записывается');

        $row = $groups->byRussian(self::GROUP);

        $runner->assertSame(self::NORM, $row['НормаОплаты'] ?? null, 'Норма читается обратно тем же числом: 450,50');
        $runner->assertSame(self::NORM, self::inBase($pdo), 'И в базе она лежит числом, а не строкой');
        $runner->assertSame(
            '450.5',
            GroupNorm::machine($row['НормаОплаты'] ?? null),
            'В поле норма печатается точкой: так её принимает браузер'
        );
    }

    /**
     * Запись нормы не тронула ничего, кроме нормы: ни имён выдуманной группы, ни норм чужих.
     */
    private static function untouched(CheckRunner $runner, GroupRepository $groups, string $foreign): void
    {
        $runner->group('Экран «Группа»: норма и запись');

        $row = $groups->byRussian(self::GROUP);

        $runner->assertSame(self::GROUP, $row['Инструмент'] ?? null, 'Русское имя группы не тронуто');
        $runner->assertSame(self::LATIN, $row['Instrument'] ?? null, 'Латиница не тронута: норму пишут отдельным действием');
        $runner->assertSame(self::IRM, $row['Ирм'] ?? null, 'И «Ирм» не тронут');
        $runner->assertSame(
            $foreign,
            self::norms($groups),
            'Нормы остальных групп копии — те же, что были до записи: чужие строки проверка только читает'
        );
    }

    /**
     * Норму можно снять — и снятая норма это `NULL`, а не ноль.
     */
    private static function cleared(CheckRunner $runner, GroupRepository $groups, PDO $pdo): void
    {
        $runner->group('Экран «Группа»: норма и запись');

        $runner->assertTrue($groups->saveNorm(self::GROUP, null), 'Норму можно снять: пустое поле — это «нормы нет»');
        $runner->assertNull(
            self::inBase($pdo),
            'Снятая норма — NULL, а не ноль: «нормы нет» и «за работу не платят» — разные вещи'
        );
        $runner->assertNull(
            $groups->byRussian(self::GROUP)['НормаОплаты'] ?? null,
            'И слой читает её так же: пусто'
        );
    }

    /**
     * Норму группы, которой нет, записать нечем: ответ — «группы нет», а не молчаливая удача.
     */
    private static function orphan(CheckRunner $runner, GroupRepository $groups): void
    {
        $runner->group('Экран «Группа»: норма и запись');

        $runner->assertSame(
            false,
            $groups->saveNorm(self::GROUP . '-нет', self::ORPHAN_NORM),
            'Норму несуществующей группы записать нечем: это «страница устарела», а не «сохранено»'
        );
        $runner->assertSame(
            false,
            $groups->saveNorm('', self::ORPHAN_NORM),
            'И пустое имя группы нормы не получает: группы без имени не бывает'
        );
    }

    // ─── Помощники ──────────────────────────────────────────────────────────────

    /**
     * Разметка экрана, собранная настоящим видом из тех же данных, что отдаёт контроллер.
     *
     * Адрес подаётся снаружи, а не собирается видом: он приходит из адреса страницы вместе
     * с группой (решение 83), путём без базового пути, — тот же, какой отдал бы контроллер.
     * Базовый путь приписывает шаблон, и в ожидании он тоже один (решение 46).
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param list<string> $errors
     */
    private static function html(
        array $group,
        string $address,
        ?string $flash,
        array $errors,
        bool $canRename,
    ): string {
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);

        return $view->renderPartial('settings/group.php', SettingsGroupController::screenData(
            $group,
            $address,
            $flash,
            $errors,
            $canRename,
        ) + ['csrf' => self::CSRF]);
    }

    /**
     * Выдуманная группа: три имени как в базе и норма, какая нужна случаю.
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}
     */
    private static function invented(?float $norm): array
    {
        return [
            'Инструмент' => self::SHOWN,
            'Instrument' => self::SHOWN,
            'Ирм' => 'скрипок',
            'НормаОплаты' => $norm,
        ];
    }

    /**
     * Норма выдуманной группы прямо из базы: так проверяется то, что записано, а не то, что
     * прочитано слоем.
     */
    private static function inBase(PDO $pdo): ?float
    {
        $statement = $pdo->prepare('SELECT НормаОплаты FROM Группы WHERE Инструмент = ?');
        $statement->execute([self::GROUP]);

        $value = $statement->fetchColumn();

        return $value === null || $value === false ? null : (float) $value;
    }

    /**
     * Нормы всех групп, кроме выдуманных проверкой, — одной строкой.
     *
     * Слепок снимается до правки и сверяется после: проверка сравнивает не «мы ничего не делали»,
     * а «в базе ничего не изменилось». Настоящие группы копии она не трогает вовсе (решение 71).
     */
    private static function norms(GroupRepository $groups): string
    {
        $lines = [];

        foreach ($groups->all() as $row) {
            if (in_array($row['Инструмент'], self::MINE, true)) {
                continue;
            }

            $lines[] = $row['Инструмент'] . '=' . ($row['НормаОплаты'] === null ? 'нет' : (string) $row['НормаОплаты']);
        }

        return implode(' | ', $lines);
    }

    /**
     * Чужая группа под выдуманным именем: если такая в копии есть, проверка не делает ничего.
     *
     * @return string|null русское имя чужой группы
     */
    private static function stranger(GroupRepository $groups): ?string
    {
        foreach (self::MINE as $name) {
            foreach ([$groups->byRussian($name), $groups->byLatin($name)] as $row) {
                if ($row !== null) {
                    return (string) $row['Инструмент'];
                }
            }
        }

        return null;
    }

    /**
     * Убрать за собой всё, что проверка могла оставить: сначала то, что держит группу (музыканты
     * и дни), потом сама группа.
     *
     * Беда на уборке не роняет проверку: если за нашей строкой встали чужие записи, убрать её
     * нечем, и проверка скажет об этом в следующий раз — она найдёт чужое имя и пропустится.
     */
    private static function clear(PDO $pdo): void
    {
        foreach (self::MINE as $name) {
            foreach (['Музыканты', 'Дни', 'Группы'] as $table) {
                try {
                    $statement = $pdo->prepare('DELETE FROM ' . $table . ' WHERE Инструмент = ?');
                    $statement->execute([$name]);
                } catch (Throwable $e) {
                    continue;
                }
            }
        }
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
