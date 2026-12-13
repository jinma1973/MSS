<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Http\Controller\HomeController;
use App\Http\Controller\SettingsGroupsController;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MusicianRepository;
use App\Infrastructure\Database\StatsRepository;
use App\Support\Date\DateText;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Случаи экрана «Группы» (`/settings/groups`) и главной.
 *
 * Экран этот — второй в «Настройках», и случай у него особый: он правит не строку данных, а имя,
 * которым связаны данные. Поэтому проверяется не только разметка и не только запись, а то, что
 * за переименованием уезжает всё, что за группой стоит, — музыканты, дни работы и прочие таблицы,
 * где имя группы записано без внешнего ключа (§9, §13 п. 33).
 *
 * Три стороны, и все настоящие:
 *
 *   - **разметка** собирается настоящим `View` из того же `screenData`, что и на сайте, — на
 *     выдуманных группах. Так видно то, чего в данных не видно: что у каждой строки своя форма
 *     и своё скрытое поле со старым именем, что кнопка «убрать» есть только у пустой группы,
 *     что норма показана числом, но поля для неё нет;
 *   - **адреса** проверяются правилами: ссылка на сумму разбирается обратно в имя группы, а ссылка
 *     на статистику — на имя, дату и уровень. Ссылка не сравнивается с заранее собранной строкой:
 *     это была бы вторая копия правила в самой проверке;
 *   - **чтение и запись** — на живой копии базы, под выдуманным именем, которое проверка заводит
 *     и убирает сама. Групп с таким именем в копии нет, а если появились — проверка ничего
 *     не делает и говорит об этом: чужие строки она не трогает (решение 71).
 *
 * Чего здесь нет и почему: чужой группы проверка не переименовывает и не убирает — отказ «имя
 * занято» проверяется на первой же настоящей группе списка, и после отказа сверяется, что та
 * группа осталась такой же, какой была.
 */
final class GroupAdminChecks
{
    /** Русское имя выдуманной группы — оно же её ключ. По нему проверка свои строки и находит. */
    private const GROUP = 'Автопроверка-группа';

    /** Латиница выдуманной группы — её адрес. */
    private const LATIN = 'avtoproverka-gruppa';

    /** «Ирм» выдуманной группы — подпись в заголовках. */
    private const IRM = 'автопроверок';

    /** Новые имена: переименование проверкой правит все три сразу. */
    private const RENAMED = 'Автопроверка-группа-2';
    private const RENAMED_LATIN = 'avtoproverka-gruppa-2';
    private const RENAMED_IRM = 'автопроверок-2';

    /**
     * Имя, которым проверяется занятая латиница: завестись оно не должно, но убрать его проверка
     * обязана уметь — иначе опечатка в слое оставила бы в копии мусор.
     */
    private const OTHER = 'Автопроверка-группа-латиница';

    /**
     * Все имена проверки — по ним идёт уборка. Имя, которого нет в этом списке, убрано не будет,
     * поэтому сюда попадает каждое, какое проверка может создать.
     */
    private const MINE = [self::GROUP, self::RENAMED, self::OTHER, self::RENAMED_LATIN, self::LATIN];

    /** Выдуманный человек в выдуманной группе: с базой копии он не связан. */
    private const SURNAME = 'Цехагруппов';
    private const NAME = 'Авксентий';

    /** Дата выдуманного дня работы: далёкое прошлое, как у дней в соседних проверках. */
    private const DAY = '1899-12-29';

    /**
     * Дата в адресе статистики. Она постоянная, а не «сегодня»: третий уровень дату в расчёт
     * не берёт, и ожидание проверки не должно меняться от дня прогона.
     */
    private const TODAY = '2026-12-03';

    /** Отметка формы: у выдуманной страницы своя, настоящая здесь не нужна. */
    private const CSRF = 'отметка-проверки';

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        // Разметка и адреса базы не требуют: их беды — это беды шаблона и правила адреса.
        self::attempt($runner, 'Разметка экрана «Группы»', static function () use ($runner): void {
            self::markup($runner);
        });
        self::attempt($runner, 'Адреса групп в списке', static function () use ($runner): void {
            self::addresses($runner);
        });
        self::attempt($runner, 'Адрес главной', static function () use ($runner): void {
            self::home($runner);
        });

        if ($pdo === null) {
            // Страница /_tests должна открываться и там, где копии нет: случаи на базе честно
            // помечаются пропущенными, а не делают вид, что прошли.
            $runner->group('Экран «Группы»: случаи на базе');

            foreach ([
                'Ссылки групп в списке',
                'Заведение группы',
                'Числа за группами',
                'Переименование группы',
                'Занятое имя',
                'Удаление группы',
                'Колонки переноса',
            ] as $case) {
                $runner->skip($case, 'нет соединения с базой: проверяется там, где доступна копия vh42745_1');
            }

            return;
        }

        try {
            // Ссылки — первыми: они ничего не заводят и не убирают, а смотрят на настоящие группы
            // копии. Идут до случаев заведения, чтобы список был тем самым, каким его видит человек.
            self::attempt($runner, 'Ссылки групп в списке', static function () use ($runner, $pdo): void {
                self::links($runner, $pdo);
            });
            self::base($runner, $pdo);
        } catch (Throwable $e) {
            $runner->group('Экран «Группы»: случаи на базе');
            $runner->fail('Случаи на базе', 'не проверено: ' . $e->getMessage());
        }
    }

    // ─── Разметка ───────────────────────────────────────────────────────────────

    /**
     * Что видит человек на экране: форма заведения, по форме на строку, поля трёх имён и кнопка
     * «убрать» только у пустой группы.
     */
    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Экран «Группы»: разметка');

        $address = url('/settings/groups');
        $html = self::html(
            self::invented(),
            self::counts(),
            'Группа «Скрипка» заведена. Нормы оплаты у неё пока нет.',
            ['Не добавлено: нужны все три имени группы.']
        );

        $runner->assertTrue(
            str_contains($html, '<span class="h">Группы</span>'),
            'Заголовок называет экран'
        );
        $runner->assertTrue(
            str_contains($html, '<form method="post" action="' . $address . '">'),
            'Форма заведения отправляется на этот же адрес'
        );
        $runner->assertTrue(
            str_contains($html, '<input name="_csrf" type="hidden" value="' . self::CSRF . '">'),
            'Форма приходит с отметкой страницы: без неё запрос не разбирается (§10)'
        );

        foreach (['add_russian', 'add_latin', 'add_irm'] as $field) {
            $runner->assertTrue(
                str_contains($html, 'name="' . $field . '"'),
                'В форме заведения есть поле «' . $field . '»: у новой группы три имени'
            );
        }

        $runner->assertTrue(str_contains($html, 'value="add"'), 'Кнопка заведения названа словом «add»');

        // Строк две — и форм у них две, каждая со своим старым именем: кнопки одной строки
        // не должны отправлять поля другой.
        $runner->assertSame(2, substr_count($html, 'value="save"'), 'Кнопка «Сохранить» — у каждой строки');
        $runner->assertTrue(
            str_contains($html, '<form id="g0" method="post" action="' . $address . '">'),
            'У первой строки своя форма'
        );
        $runner->assertTrue(
            str_contains($html, 'name="key_russian" type="hidden" value="Скрипка"'),
            'Старое имя группы уезжает скрытым полем: иначе правку нечем было бы найти'
        );

        foreach (['russian', 'latin', 'irm'] as $field) {
            $runner->assertTrue(
                str_contains($html, 'name="' . $field . '"'),
                'Поле строки «' . $field . '» на экране: правится каждое из трёх имён'
            );
        }

        // Пустая группа — та, за которой ничего нет. У неё кнопка «убрать» есть, у группы
        // с музыкантами и днями — нет: убирать заведённую по ошибке и терять дни работы —
        // разные вещи.
        $runner->assertSame(1, substr_count($html, 'value="remove"'), 'Кнопка «убрать» есть только у пустой группы');
        $runner->assertTrue(str_contains($html, 'Убрать группу'), 'Кнопка названа словами');
        $runner->assertTrue(!str_contains($html, 'value="remove" disabled'), 'Убранная кнопка не спрятана, а не напечатана вовсе');

        // Норма — для сведения: числом у группы с нормой и словами у группы без неё.
        $runner->assertTrue(str_contains($html, '450 ₽/час'), 'Норма оплаты группы показана числом и знаком рубля');
        $runner->assertTrue(str_contains($html, 'не задана'), 'А у группы без нормы так и сказано: «не задана»');
        $runner->assertTrue(!str_contains($html, 'name="norm"'), 'Поля для нормы на экране нет: её ставит администратор группы');

        // Права этим экраном не выдаются: группу и систему передают осознанно (§16).
        $runner->assertTrue(!str_contains($html, 'name="admin"'), 'Галочки «Администрирование» нет');
        $runner->assertTrue(!str_contains($html, 'name="service"'), 'И галочки «Техобслуживание» нет');

        // Ссылки на учёт группы — те же две, что были у временного списка на главной.
        $runner->assertTrue(str_contains($html, 'href="' . url('/sum/')), 'Из списка есть ссылка на сумму группы');
        $runner->assertTrue(str_contains($html, '?level=' . StatsRepository::LEVEL_YEARS), 'И ссылка на статистику — третьим уровнем');
        $runner->assertTrue(str_contains($html, 'музыкантов 2, дней 300'), 'Числа записей напечатаны словами, а не одними цифрами');

        $runner->assertTrue(str_contains($html, 'Группа «Скрипка» заведена.'), 'Слово о прошлом действии видно');
        $runner->assertTrue(str_contains($html, 'Не добавлено: нужны все три имени группы.'), 'И отказ виден');

        // Пустой список — это не пустая таблица, а слова о том, что групп нет: работать некому.
        $empty = self::html([], [], null, []);
        $runner->assertTrue(str_contains($empty, 'Групп нет вовсе'), 'Пустой список групп говорит словами, а не пустой таблицей');
        $runner->assertTrue(!str_contains($empty, 'value="save"'), 'И кнопок сохранения в нём нет вовсе');
    }

    // ─── Адреса ─────────────────────────────────────────────────────────────────

    /**
     * Что стоит в ссылках списка. Ссылка разбирается обратно, а не сравнивается со строкой,
     * собранной здесь же: сравнение повторяло бы правило проверки, а не правило экрана.
     */
    private static function addresses(CheckRunner $runner): void
    {
        $runner->group('Экран «Группы»: адреса групп в списке');

        $screen = SettingsGroupsController::screenData(self::invented(), self::counts(), self::TODAY, null, []);

        $runner->assertSame('Группы', $screen['title'], 'Заголовок страницы — «Группы»');
        $runner->assertSame(2, count($screen['rows']), 'Сколько групп — столько строк списка');

        $first = $screen['rows'][0];
        $runner->assertSame('Скрипка', $first['Инструмент'], 'Русское имя строки — из группы');
        $runner->assertSame('Скрипка', $first['Instrument'], 'Латиница строки — из группы');
        $runner->assertSame('скрипок', $first['Ирм'], '«Ирм» строки — из группы');
        $runner->assertSame(450.0, $first['НормаОплаты'], 'Норма — числом, а не строкой: 450');
        $runner->assertSame(2, $first['Музыкантов'], 'Музыкантов у группы — из чисел записей');
        $runner->assertSame(300, $first['Дней'], 'И дней — оттуда же');
        $runner->assertSame(false, $first['Пустая'], 'Группа с записями пустой не считается');

        // Сумма: латиница, ни одного параметра и ни одной сырой кириллицы. Отсутствующие даты
        // и означают весь учётный период группы — ссылка с периодом означала бы другое.
        $sum = self::tail($first['Сумма'], url('/sum/'));
        $runner->assertSame('', self::split($sum, '?')[1], 'В адресе суммы нет параметров: весь учётный период группы');
        $runner->assertSame('Скрипка', rawurldecode($sum), 'Адрес суммы ведёт на ту же группу');
        $runner->assertTrue(
            !str_contains($first['Сумма'], 'Скрипка'),
            'Кириллица в адресе закодирована: «' . $first['Сумма'] . '»'
        );

        // Статистика: латиница, дата и уровень — по частям адреса, а не строкой целиком.
        [$path, $query] = self::split(self::tail($first['Статистика'], url('/statistics/')), '?');
        [$latin, $date] = self::split($path, '/');

        $runner->assertSame('Скрипка', rawurldecode($latin), 'Адрес статистики ведёт на ту же группу');
        $runner->assertSame(self::TODAY, $date, 'В адресе статистики стоит переданная дата');
        $runner->assertSame(
            'level=' . StatsRepository::LEVEL_YEARS,
            $query,
            'Статистика открывается третьим уровнем — «весь учётный период»'
        );

        // Группа, которой нет в числах записей, — это не пропавшая строка: у неё нули.
        $second = $screen['rows'][1];
        $runner->assertSame(0, $second['Музыкантов'], 'Группе без музыкантов не выдумано число: ноль');
        $runner->assertSame(0, $second['Дней'], 'И дней у неё ноль');
        $runner->assertSame(true, $second['Пустая'], 'Пустая группа помечена: у неё будет кнопка «убрать»');
        $runner->assertSame(null, $second['НормаОплаты'], 'Норма «не задана» остаётся пустой, а не нулём: NULL и 0 — разные вещи (§9)');

        $runner->assertTrue(!str_contains($second['Сумма'], ' '), 'Пробел в имени группы закодирован: «' . $second['Сумма'] . '»');
        $runner->assertSame(
            'Духовые и ударные',
            rawurldecode(self::tail($second['Сумма'], url('/sum/'))),
            'Имя с пробелом читается из адреса обратно'
        );

        $runner->assertSame([], SettingsGroupsController::screenData([], [], self::TODAY, null, [])['rows'], 'Пустой список групп: пустая таблица');

        $withWords = SettingsGroupsController::screenData([], [], self::TODAY, 'слово', ['беда']);
        $runner->assertSame('слово', $withWords['flash'], 'Слово о прошлом действии уезжает на экран');
        $runner->assertSame(['беда'], $withWords['errors'], 'И отказы уезжают туда же');
    }

    /**
     * Адрес главной: он ведёт на сумму своей группы, а без группы — на форму входа. Своих
     * заголовков у главной нет: ответ — перенаправление, и проверяется само правило адреса.
     */
    private static function home(CheckRunner $runner): void
    {
        $runner->group('Главная: адрес учёта');

        $runner->assertSame('/login', HomeController::address(null), 'Без группы главная ведёт на форму входа');
        // Адрес — правило, а не строка: имя группы в нём закодировано (правило одно на всё
        // приложение — адрес дня, ссылки списка групп), поэтому имя читается из адреса обратно,
        // а не сравнивается со строкой, написанной здесь же.
        $sum = HomeController::address('Скрипка');

        $runner->assertSame(
            '/sum/',
            substr($sum, 0, strlen('/sum/')),
            'С группой главная ведёт на сумму группы, а не на форму входа'
        );
        $runner->assertSame(
            'Скрипка',
            rawurldecode(substr($sum, strlen('/sum/'))),
            'С группой — на сумму своей группы: имя читается из адреса обратно'
        );
        $runner->assertSame(
            '/sum/' . rawurlencode('Духовые и ударные'),
            HomeController::address('Духовые и ударные'),
            'Латиница с пробелом закодирована — адрес остаётся одним куском'
        );
        $runner->assertTrue(
            !str_contains(HomeController::address('Духовые и ударные'), ' '),
            'Пробелов в адресе главной нет'
        );
        $runner->assertSame(
            'Духовые и ударные',
            rawurldecode(substr(HomeController::address('Духовые и ударные'), strlen('/sum/'))),
            'Имя группы читается из адреса обратно'
        );
    }

    // ─── Помощники разметки ─────────────────────────────────────────────────────

    /**
     * Разметка экрана, собранная настоящим видом из тех же данных, что отдаёт контроллер.
     *
     * @param list<array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}> $groups
     * @param array<string, array{Музыканты: int, Дни: int}> $counts
     * @param list<string> $errors
     */
    private static function html(array $groups, array $counts, ?string $flash, array $errors): string
    {
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);

        return $view->renderPartial('settings/groups.php', SettingsGroupsController::screenData(
            $groups,
            $counts,
            self::TODAY,
            $flash,
            $errors,
        ) + ['csrf' => self::CSRF]);
    }

    /**
     * Выдуманные группы: у одной записи есть, у другой нет — так видны обе строки списка.
     *
     * Имена взяты такими, какими они бывают в базе: кириллица и пробел. С пробелом латиница
     * только у второй группы: именно её адрес и проверяется.
     *
     * @return list<array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}>
     */
    private static function invented(): array
    {
        return [
            ['Инструмент' => 'Скрипка', 'Instrument' => 'Скрипка', 'Ирм' => 'скрипок', 'НормаОплаты' => 450.0],
            [
                'Инструмент' => 'Духовые и ударные',
                'Instrument' => 'Духовые и ударные',
                'Ирм' => 'духовых и ударных',
                'НормаОплаты' => null,
            ],
        ];
    }

    /**
     * Числа записей для выдуманных групп: у первой музыканты и дни, у второй — ничего.
     * Второй группы здесь нет намеренно: экран обязан домыслить ей нули, а не потерять строку.
     *
     * @return array<string, array{Музыканты: int, Дни: int}>
     */
    private static function counts(): array
    {
        return ['Скрипка' => ['Музыканты' => 2, 'Дни' => 300]];
    }

    // ─── Случаи на базе ─────────────────────────────────────────────────────────

    /**
     * Записи за группой: заведение, числа, переименование, отказы и удаление — по порядку,
     * потому что каждый следующий случай стоит на предыдущем.
     *
     * Уборка — в `finally`: решение 70. Даже упав, проверка не оставляет за собой групп.
     */
    private static function base(CheckRunner $runner, PDO $pdo): void
    {
        $groups = new GroupRepository($pdo);
        $stranger = self::stranger($groups);

        if ($stranger !== null) {
            $runner->group('Экран «Группы»: записи за группой');
            $runner->skip(
                'Записи за группой',
                'под выдуманным именем уже стоит группа «' . $stranger . '»: это не наша строка,'
                . ' и трогать её проверка не станет (решение 71)'
            );

            return;
        }

        // Уборка перед началом: прерванный прогон мог оставить наши строки.
        self::clear($pdo);

        try {
            self::attempt($runner, 'Заведение группы', static function () use ($runner, $pdo): void {
                self::added($runner, $pdo);
            });
            self::attempt($runner, 'Числа за группами', static function () use ($runner, $pdo): void {
                self::counted($runner, $pdo);
            });
            self::attempt($runner, 'Переименование группы', static function () use ($runner, $pdo): void {
                self::renamed($runner, $pdo);
            });
            self::attempt($runner, 'Занятое имя', static function () use ($runner, $pdo): void {
                self::taken($runner, $pdo);
            });
            self::attempt($runner, 'Удаление группы', static function () use ($runner, $pdo): void {
                self::removed($runner, $pdo);
            });
            self::attempt($runner, 'Колонки переноса', static function () use ($runner, $pdo): void {
                self::columnsCase($runner, $pdo);
            });
        } finally {
            self::clear($pdo);
        }
    }

    /**
     * Ссылки списка на живых группах копии: каждая разбирается обратно и уходит в тот же слой,
     * которым её открывает страница.
     *
     * Случай переехал сюда с проверки главной: список групп стоял там временно, пока экрана
     * не было (§16), и правило адреса переехало вместе с ним — «адрес, напечатанный списком,
     * открывает ту же группу». Ссылка поэтому не сравнивается со строкой, собранной здесь же:
     * сравнение повторяло бы правило проверки, а не правило экрана.
     *
     * Чужие группы здесь только читаются: ни одна из них не правится и не убирается.
     */
    private static function links(CheckRunner $runner, PDO $pdo): void
    {
        $runner->group('Экран «Группы»: ссылки на живых группах');

        $groups = new GroupRepository($pdo);

        // Строки перекладываются поимённо: так проверка не зависит от того, в каком порядке
        // колонки отдаёт база, и от того, что в них ещё лежит.
        $all = [];
        foreach ($groups->all() as $row) {
            $all[] = [
                'Инструмент' => (string) $row['Инструмент'],
                'Instrument' => (string) $row['Instrument'],
                'Ирм' => (string) $row['Ирм'],
                'НормаОплаты' => $row['НормаОплаты'] === null ? null : (float) $row['НормаОплаты'],
            ];
        }

        if ($all === []) {
            $runner->skip('Ссылки на живых группах', 'в таблице Группы нет строк — сверять нечего');

            return;
        }

        $screen = SettingsGroupsController::screenData($all, $groups->counts(), self::TODAY, null, []);

        // Подписи и адреса строк собираются поимённо: строки списка — это то, что отдаёт шаблону
        // контроллер, и брать из них значения по имени надёжнее, чем полагаться на их порядок.
        $names = [];
        $sums = [];
        foreach ($screen['rows'] as $row) {
            $names[] = (string) $row['Ирм'];
            $sums[] = (string) $row['Сумма'];
        }

        $runner->assertSame(count($all), count($screen['rows']), 'В списке — все группы, ни одна не потеряна');
        $runner->assertSame(
            implode(' | ', array_column($all, 'Ирм')),
            implode(' | ', $names),
            'Порядок и подписи групп — те же, что отдаёт слой'
        );
        // Адреса не повторяются: две одинаковые ссылки означали бы, что вторая группа недостижима.
        $runner->assertSame(
            count($screen['rows']),
            count(array_unique($sums)),
            'Ссылки на сумму у групп не повторяются'
        );

        foreach ($screen['rows'] as $row) {
            $ru = (string) $row['Инструмент'];
            $sum = self::tail((string) $row['Сумма'], url('/sum/'));
            $byLatin = $groups->byLatin(rawurldecode(self::split($sum, '?')[0]));

            $runner->assertSame(
                $ru,
                $byLatin === null ? null : $byLatin['Инструмент'],
                'Ссылка на сумму открывает ту же группу: «' . $ru . '»'
            );
            $runner->assertSame(
                '',
                self::split($sum, '?')[1],
                'В адресе суммы нет параметров: весь учётный период группы «' . $ru . '»'
            );
            $runner->assertTrue(
                !str_contains((string) $row['Сумма'], ' '),
                'Адрес суммы без пробелов: «' . $ru . '»'
            );

            [$path, $query] = self::split(self::tail((string) $row['Статистика'], url('/statistics/')), '?');
            [$latin, $date] = self::split($path, '/');
            $statsGroup = $groups->byLatin(rawurldecode($latin));

            $runner->assertSame(
                $ru,
                $statsGroup === null ? null : $statsGroup['Инструмент'],
                'Ссылка на статистику открывает ту же группу: «' . $ru . '»'
            );
            $runner->assertTrue(
                DateText::isDate($date),
                'Дата в адресе статистики — дата: «' . $date . '» у группы «' . $ru . '»'
            );
            $runner->assertSame(
                'level=' . StatsRepository::LEVEL_YEARS,
                $query,
                'Статистика группы «' . $ru . '» — третьим уровнем, «весь учётный период»'
            );
        }
    }

    /**
     * Заведение группы: три имени записываются как есть, а повтор не проходит.
     */
    private static function added(CheckRunner $runner, PDO $pdo): void
    {
        $runner->group('Экран «Группы»: заведение группы');

        $groups = new GroupRepository($pdo);

        $runner->assertSame(true, $groups->add(self::GROUP, self::LATIN, self::IRM), 'Группа заводится: три имени у неё свои');
        $runner->assertSame(
            false,
            $groups->add(self::GROUP, 'avtoproverka-gruppa-inaya', self::IRM),
            'Второй раз то же русское имя не заводится: оно ключ группы'
        );
        $runner->assertSame(
            false,
            $groups->add(self::OTHER, self::LATIN, self::IRM),
            'И занятая латиница второй раз не заводится: адрес группы один'
        );

        $row = $groups->byRussian(self::GROUP);

        $runner->assertTrue($row !== null, 'Заведённая группа читается по русскому имени');

        if ($row === null) {
            return;
        }

        $runner->assertSame(self::LATIN, $row['Instrument'], 'Латиница сохранена как есть');
        $runner->assertSame(self::IRM, $row['Ирм'], '«Ирм» сохранён как есть');
        $runner->assertSame(null, $row['НормаОплаты'], 'Нормы оплаты у новой группы нет: её ставит администратор группы (§16)');
        $runner->assertSame(
            self::GROUP,
            $groups->byLatin(self::LATIN)['Инструмент'] ?? null,
            'И по латинице группа находится: адрес ведёт к ней'
        );
        $runner->assertSame(null, $groups->byRussian(self::OTHER), 'Отказавшая группа не завелась — и следа не осталось');
    }

    /**
     * Числа записей: они есть у каждой группы списка, и у группы без записей это нули, а не пропуск.
     */
    private static function counted(CheckRunner $runner, PDO $pdo): void
    {
        $runner->group('Экран «Группы»: числа за группами');

        $groups = new GroupRepository($pdo);
        $counts = $groups->counts();

        $runner->assertSame(
            ['Музыканты' => 0, 'Дни' => 0],
            $counts[self::GROUP] ?? null,
            'За новой группой нет ни музыкантов, ни дней'
        );

        $names = array_column($groups->all(), 'Инструмент');

        $runner->assertTrue($names !== [], 'Список групп не пуст: группа проверки в нём есть');
        $runner->assertSame(
            count($names),
            count(array_intersect($names, array_keys($counts))),
            'Числа есть у каждой группы списка, и ни одна не потеряна'
        );
        $runner->assertSame(count($names), count($counts), 'И лишних чисел нет: счёт идёт по группам, а не по записям');
    }

    /**
     * Переименование: за новым русским именем уезжает всё, что за группой стояло.
     *
     * Это главный случай захода. Имя группы — первичный ключ, и часть таблиц связана с ним
     * ключами (`Музыканты` — каскадом), а часть не связана вовсе (`Дни`). Проверяется поэтому
     * и то, и другое: музыканты переезжают сами, дни — работой слоя.
     */
    private static function renamed(CheckRunner $runner, PDO $pdo): void
    {
        $runner->group('Экран «Группы»: переименование группы');

        $groups = new GroupRepository($pdo);
        $musicians = new MusicianRepository($pdo);

        // За группой должны стоять записи: без них переименованию нечего переносить,
        // и проверка была бы зелёной при любом переносе.
        $runner->assertSame(
            true,
            $musicians->add(self::GROUP, self::SURNAME, self::NAME),
            'Человек заведён в выдуманную группу'
        );

        $day = self::day($pdo, self::GROUP);

        if ($day) {
            $runner->assertSame(1, self::count($pdo, 'Дни', self::GROUP), 'И день работы у группы есть');
        } else {
            $runner->skip(
                'Переименование: дни уезжают за группой',
                'в копии нет ни одного дня, с которого можно скопировать строку: переносить нечего'
            );
        }

        $runner->assertSame(true, $groups->save(self::GROUP, [
            'Инструмент' => self::RENAMED,
            'Instrument' => self::RENAMED_LATIN,
            'Ирм' => self::RENAMED_IRM,
        ]), 'Переименование записано: экран правит все три имени сразу (решение 76)');

        $row = $groups->byRussian(self::RENAMED);

        $runner->assertTrue($row !== null, 'Группа читается по новому русскому имени');

        if ($row !== null) {
            $runner->assertSame(self::RENAMED_LATIN, $row['Instrument'], 'Новая латиница записана');
            $runner->assertSame(self::RENAMED_IRM, $row['Ирм'], 'И новый «Ирм» записан');
            $runner->assertSame(null, $row['НормаОплаты'], 'Норма при переименовании не тронута');
        }

        $runner->assertSame(null, $groups->byRussian(self::GROUP), 'Под старым именем группы больше нет');
        $runner->assertSame(null, $groups->byLatin(self::LATIN), 'И старый адрес больше никуда не ведёт');

        $runner->assertSame(1, self::count($pdo, 'Музыканты', self::RENAMED), 'Музыканты уехали за группой каскадом ключа (§9)');
        $runner->assertSame(0, self::count($pdo, 'Музыканты', self::GROUP), 'И под старым именем не остались');

        if ($day) {
            $runner->assertSame(
                1,
                self::count($pdo, 'Дни', self::RENAMED),
                'Дни уехали за группой: перенос делает слой, а не база — внешнего ключа у «Дни» нет (§9)'
            );
            $runner->assertSame(0, self::count($pdo, 'Дни', self::GROUP), 'И под старым именем дней не осталось');
        }

        $runner->assertSame(
            1,
            $groups->counts()[self::RENAMED]['Музыканты'] ?? null,
            'Числа записей считаются по новой группе'
        );
    }

    /**
     * Занятое имя: переименование в чужое имя не проходит, и чужая группа остаётся как была.
     *
     * Чужая группа здесь только читается. Это и есть проверка обещания «отказ ничего не пишет»:
     * сверяется не ответ слоя, а строка в базе — до и после.
     */
    private static function taken(CheckRunner $runner, PDO $pdo): void
    {
        $runner->group('Экран «Группы»: занятое имя');

        $groups = new GroupRepository($pdo);
        $real = self::foreign($groups);

        if ($real === null) {
            $runner->skip('Занятое имя', 'в копии нет ни одной чужой группы: проверять не на чем');

            return;
        }

        $before = $groups->byRussian($real['Инструмент']);

        $runner->assertTrue($before !== null, 'Чужая группа прочитана до отказа');

        $runner->assertSame(false, $groups->save(self::RENAMED, [
            'Инструмент' => $real['Инструмент'],
            'Instrument' => self::RENAMED_LATIN,
            'Ирм' => self::RENAMED_IRM,
        ]), 'Русское имя занято: переименование не записано');

        $runner->assertSame(false, $groups->save(self::RENAMED, [
            'Инструмент' => self::RENAMED,
            'Instrument' => $real['Instrument'],
            'Ирм' => self::RENAMED_IRM,
        ]), 'Латиница занята: и это не записано');

        $runner->assertSame(false, $groups->save('Автопроверка-группы-нет', [
            'Инструмент' => 'Автопроверка-группы-нет',
            'Instrument' => 'avtoproverka-gruppy-net',
            'Ирм' => 'автопроверок-нет',
        ]), 'Несуществующую группу сохранить нечем: это «страница устарела», а не запись');

        $runner->assertSame($before, $groups->byRussian($real['Инструмент']), 'Чужая группа не тронута: отказ ничего не записал');
        $runner->assertSame(
            self::RENAMED,
            $groups->byRussian(self::RENAMED)['Инструмент'] ?? null,
            'И наша осталась под своим именем'
        );
        $runner->assertSame(
            self::RENAMED_LATIN,
            $groups->byLatin(self::RENAMED_LATIN)['Instrument'] ?? null,
            'И под своей латиницей'
        );
    }

    /**
     * Удаление: группу с записями не убирают, и отказов здесь два разных — база и слой.
     */
    private static function removed(CheckRunner $runner, PDO $pdo): void
    {
        $runner->group('Экран «Группы»: удаление группы');

        $groups = new GroupRepository($pdo);
        $musicians = new MusicianRepository($pdo);

        if (self::count($pdo, 'Дни', self::RENAMED) > 0) {
            // Дни держат группу без всякого ключа: у «Дни» внешнего ключа нет, и отказывает
            // здесь слой, а не база. От этого отказа отказ базы и проверяется отдельно.
            $runner->assertSame(
                false,
                $groups->remove(self::RENAMED),
                'Группу с днями работы не убирают: у «Дни» ключа нет, и слой отказывает сам (§9)'
            );

            self::clearDays($pdo, self::RENAMED);

            $runner->assertSame(0, self::count($pdo, 'Дни', self::RENAMED), 'День проверки убран');
        } else {
            $runner->skip('Удаление группы с днями', 'у группы проверки дней нет: отказ слоя проверять не на чем');
        }

        $runner->assertSame(
            false,
            $groups->remove(self::RENAMED),
            'Группу с музыкантами не даёт убрать база: у «Музыканты» ключ объявлен ON DELETE RESTRICT (§9)'
        );
        $runner->assertTrue($groups->byRussian(self::RENAMED) !== null, 'Отказ ничего не убрал: группа на месте');

        $runner->assertSame(
            true,
            $musicians->remove(self::RENAMED, self::SURNAME, self::NAME),
            'Человек убран из группы'
        );
        $runner->assertSame(0, self::count($pdo, 'Музыканты', self::RENAMED), 'Людей у группы не осталось');

        $runner->assertSame(true, $groups->remove(self::RENAMED), 'Пустая группа убирается');
        $runner->assertSame(null, $groups->byRussian(self::RENAMED), 'Убранной группы в списке нет');
        $runner->assertSame(null, $groups->byLatin(self::RENAMED_LATIN), 'И адрес её больше никуда не ведёт');
        $runner->assertSame(0, self::count($pdo, 'Группы', self::RENAMED), 'Строки в «Группах» не осталось');
    }

    /**
     * Колонки переноса: у каждой таблицы, которую переименование обходит вручную, есть колонка
     * «Инструмент».
     *
     * Проверяется не список, а база: список берётся у самого слоя (`GroupRepository::CARRIED`).
     * Если в него попадёт таблица без такой колонки, перенос упадёт на живой правке — а должен
     * падать здесь, где это видно до выкладки.
     */
    private static function columnsCase(CheckRunner $runner, PDO $pdo): void
    {
        $runner->group('Экран «Группы»: колонки переноса');

        foreach (GroupRepository::CARRIED as $table) {
            $columns = self::columns($pdo, $table);

            $runner->assertTrue($columns !== [], 'Таблица «' . $table . '» есть в базе: перенос имени не соврёт');
            $runner->assertTrue(
                in_array('Инструмент', $columns, true),
                'Таблица «' . $table . '» помнит имя группы колонкой «Инструмент»'
            );
        }

        // Каскад и ручной перенос пересекаться не должны: имя таблицы с ключом `ON UPDATE CASCADE`
        // уезжает за группой само, и переносить его ещё раз значило бы делать одно дело дважды.
        // Список каскадных таблиц берётся у базы: спрашивать про ключи надо у неё, а не у списка,
        // написанного здесь же (иначе проверка повторяла бы правило слоя, а не сверяла его).
        $runner->assertSame(
            [],
            array_intersect(self::cascaded($pdo), GroupRepository::CARRIED),
            'Таблицы с каскадным ключом в переносе не значатся: «Музыканты» уезжает за группой сама (§9)'
        );
    }

    /**
     * Таблицы, у которых ключ на «Группы» объявлен каскадом, — по объявлению самой базы.
     *
     * @return list<string>
     */
    private static function cascaded(PDO $pdo): array
    {
        $statement = $pdo->query(
            'SELECT TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS'
            . " WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'Группы'"
            . " AND UPDATE_RULE = 'CASCADE'"
        );

        if ($statement === false) {
            return [];
        }

        /** @var array<int, mixed> $values */
        $values = $statement->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn (mixed $value): string => (string) $value, $values);
    }

    // ─── Помощники случаев на базе ──────────────────────────────────────────────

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

    /**
     * День работы выдуманной группы — копией первой строки «Дни».
     *
     * Ничего своего здесь не выдумывается: у дня есть колонки, которых проверка знать не обязана
     * (нормы, часы, оплата), а строка копии — законный их образец. Нужен проверке ровно один факт:
     * за группой стоит день, и переименование обязано унести его с собой.
     *
     * @return bool false, если образца нет: тогда случай не проверяется, а пропускается с причиной
     */
    private static function day(PDO $pdo, string $group): bool
    {
        $statement = $pdo->query('SELECT * FROM Дни LIMIT 1');

        if ($statement === false) {
            return false;
        }

        /** @var array<string, mixed>|false $sample */
        $sample = $statement->fetch();

        if ($sample === false) {
            return false;
        }

        $sample['Дата'] = self::DAY;
        $sample['Инструмент'] = $group;

        $columns = array_keys($sample);
        $insert = $pdo->prepare(
            'INSERT INTO Дни (`' . implode('`, `', $columns) . '`) VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')'
        );

        return $insert->execute(array_values($sample));
    }

    /**
     * Убрать за собой всё, что проверка могла оставить: дни, людей и сами группы.
     *
     * Порядок обратный тому, каким они заводились: сначала то, что держит группу (дни и люди),
     * потом сама группа. Уборка — дело вспомогательное, поэтому беда на ней не роняет проверку:
     * если за нашей строкой встали чужие записи, убрать её нечем, и проверка скажет об этом
     * в следующий раз — она найдёт чужое имя и пропустится (решение 71).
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
     * Убрать дни выдуманной группы: без этого группу не отпустит слой.
     */
    private static function clearDays(PDO $pdo, string $group): void
    {
        $statement = $pdo->prepare('DELETE FROM Дни WHERE Инструмент = ?');
        $statement->execute([$group]);
    }

    /**
     * Сколько строк с этим именем группы в таблице: так проверяется то, что записано, а не то,
     * что прочитано.
     */
    private static function count(PDO $pdo, string $table, string $group): int
    {
        $statement = $pdo->prepare('SELECT COUNT(*) AS N FROM ' . $table . ' WHERE Инструмент = ?');
        $statement->execute([$group]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return is_array($row) ? (int) $row['N'] : 0;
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
     * Чужая группа под выдуманным именем: если такая в копии есть, проверка не делает ничего.
     *
     * Своя база проверке не принадлежит (решение 71): увидев под своим именем чужую строку,
     * она молчит, а не переименовывает её и не убирает.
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
     * Первая настоящая группа копии — не наша. На ней проверяется отказ «имя занято»: чужие
     * строки проверка только читает.
     *
     * @return array{Инструмент: string, Instrument: string}|null
     */
    private static function foreign(GroupRepository $groups): ?array
    {
        foreach ($groups->all() as $row) {
            if (!in_array($row['Инструмент'], self::MINE, true)) {
                return [
                    'Инструмент' => (string) $row['Инструмент'],
                    'Instrument' => (string) $row['Instrument'],
                ];
            }
        }

        return null;
    }

    /**
     * Хвост адреса после общего начала: так проверка видит, что стоит в ссылке после базы,
     * и не зависит от того, с какого места сайт выложен.
     */
    private static function tail(string $address, string $prefix): string
    {
        return str_starts_with($address, $prefix) ? substr($address, strlen($prefix)) : $address;
    }

    /**
     * Адрес по разделителю — на две части. Если разделителя нет, вторая часть пустая: «параметр
     * есть» и «параметра нет» — разные вещи, и пустая строка это и говорит.
     *
     * @return array{string, string}
     */
    private static function split(string $address, string $separator): array
    {
        $parts = explode($separator, $address, 2);

        return [$parts[0], $parts[1] ?? ''];
    }
}
