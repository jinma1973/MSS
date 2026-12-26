<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Sum\PointsColor;
use App\Http\Controller\DayController;
use App\Infrastructure\Database\DayRepository;
use App\Infrastructure\Database\MetaRepository;
use App\Infrastructure\Database\SettingsRepository;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\Date\DateText;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Проверки экрана дня: шаг 4 плана (sql-layer/11), записка §4 и §5.
 *
 * Проверяется не запрос, а показ: каким клетка дня выходит на экран из тех же данных, что отдал
 * репозиторий. Это место, где ошибку видно заказчику, и где её не поймал бы ни один запрос —
 * «Баллы» в чужой колонке, время у человека со статусом не «ОК», столбец оплаты у дня без нормы,
 * выделение, потерявшее фон оплаченного дня. Поэтому случаи собраны по ветвям показа, а не по
 * таблицам.
 *
 * Правила показа записаны здесь ЗАНОВО — своим счётом и своими словами: сколько знаков у баллов,
 * где знак рубля, что печатается вместо времени у больного, с какого дня пустой день становится
 * выходным, какой класс получает клетка календаря. Проверка, которая зовёт Format и DayState,
 * повторила бы их ответ и осталась бы зелёной при любой ошибке в них; проверка, которая повторяет
 * правило, ломается вместе с ним. По той же причине состояния и классы клеток считаются здесь
 * через strtotime, а не через DayState::of.
 *
 * Часть случаев — на выдуманных строках: строки со статусом не «ОК» может не оказаться в копии,
 * а граница «пятый день назад» и вовсе не зависит от базы. Вторая часть — на настоящих днях копии,
 * выбранных по данным (решение 32): день с нормой оплаты, день без неё и пустой день того же
 * месяца. Там сверяется уже вся таблица целиком, клетка за клеткой.
 *
 * Разметка проверяется настоящим View: шаблоны рендерятся в строку и в ней ищутся клетки. Это
 * ловит то, чего не видно в данных, — потерянный столбец, невыключенное экранирование, ссылку
 * календаря с чужим классом.
 *
 * Без базы выдуманные случаи и разметка выполняются, а случаи на копии честно помечаются
 * пропущенными: страница /_tests должна открываться и там, где копии нет.
 */
final class DayScreenChecks
{
    /**
     * «Сегодня» для выдуманных случаев. Дата выбрана так, чтобы порог «нет данных» отделял
     * свежие дни от старых: при пороге 5 выходным становится 5 декабря и старше, «данных нет» —
     * 6 декабря и младше.
     */
    private const TODAY = '2026-12-10';

    /** Порог «нет данных» и первый день недели: значения по умолчанию (§16). */
    private const NO_DATA_DAYS = 5;
    private const WEEK_FIRST_DAY = 1;

    /**
     * Знаков после запятой у баллов — из настройки display.precision (§16), здесь задано числом:
     * проверка чистая, а ожидание — «три знака», как в v2.
     */
    private const PRECISION = 3;

    /** Место знака у нуля: неразрывный пробел (решение 103) — так печатал v2. */
    private const SIGN_PLACE = "\u{00A0}";

    /**
     * Промежуток между числом и словом времени — неразрывный (решение 111): так у значения
     * остаётся один переносимый промежуток, и стоит он между часами и минутами.
     */
    private const NUMBER_WORD = "\u{00A0}";

    /**
     * Предел цветовой шкалы таблицы дня — настройка statistics.color_limit_days (§16): в v2
     * таблица дня красилась шкалой 6 баллов, и здесь она задана числом, как и точность.
     */
    private const COLOR_LIMIT = 6.0;

    /** Сколько расхождений показывать в списочных случаях: остальное только портит отчёт. */
    private const SHOWN_PROBLEMS = 5;

    /** Слова состояний на экране дня — записаны здесь заново, а не взяты из DayState. */
    private const WORDS = [
        'day_off' => 'Выходной день',
        'no_data' => 'Нет данных',
        'out_of_range' => 'Нет данных',
    ];

    /** Классы слова о состоянии: у даты вне учёта он свой, и на абзаце это «данных нет». */
    private const WORD_CLASSES = [
        'day_off' => 'day_off',
        'no_data' => 'no_data',
        'out_of_range' => 'no_data',
    ];

    /** Классы клетки календаря — по состояниям (записка, §5). */
    private const CELL_CLASSES = [
        'paid' => 'day_paid',
        'working' => '',
        'day_off' => 'day_off',
        'no_data' => 'no_data',
        'out_of_range' => 'out_of_range_date',
    ];

    /** Подписи клетки: у даты вне учёта подписи нет. */
    private const LABELS = [
        'paid' => 'Рабочий день',
        'working' => 'Рабочий день',
        'day_off' => 'Выходной день',
        'no_data' => 'Нет данных',
        'out_of_range' => null,
    ];

    /**
     * Ожидание адреса строится от базового пути — так же, как его читает url() (записка, §1).
     *
     * Адрес страницы — это не свойство показа, а вход среды: развёртывание под шлюзом разработки
     * живёт в /develop/, и адреса там начинаются с /develop, а консольный прогон базового пути не
     * объявляет и видит те же ссылки без него. Проверка, вписанная без базового пути, краснеет
     * только на веб-прогоне — то есть на том развёртывании, которое открывает заказчик. Поэтому
     * путь в ожидании складывается с базовым путём здесь, а не подставляется готовым.
     */
    private static function address(string $path): string
    {
        $base = defined('APP_BASE') ? (string) APP_BASE : '';

        return $base . $path;
    }

    public static function run(CheckRunner $runner, ?PDO $pdo, Config $config): void
    {
        self::rowsOfDay($runner);
        self::editLink($runner);
        self::statisticsLink($runner);

        // Клетки ищутся по датам: если сетка месяца построена неверно, нужной клетки просто нет.
        // Это одна ошибка, а не обвал всего прогона, поэтому случай ловится и печатается.
        try {
            self::calendarScreen($runner);
        } catch (Throwable $e) {
            $runner->fail('Экран дня: календарь', 'клетки месяца не разобраны: ' . $e->getMessage());
        }

        self::markup($runner);
        self::style($runner);

        $runner->group('Экран дня в базе');

        if ($pdo === null) {
            $runner->skip(
                'Экран дня из базы',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        try {
            self::database($runner, $pdo, $config);
        } catch (Throwable $e) {
            $runner->fail('Экран дня из базы', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    // ─── Ссылка на правку ────────────────────────────────────────────────────────

    /**
     * Ссылка на правку — по праву «Изменение».
     *
     * Здесь проверяется показ, а не право: право спрашивается у базы на каждый запрос (решение 67)
     * и его держит шлюз (AuthGate), а экран дня отвечает только за то, что человек видит. В v2
     * ссылка стояла у того же права (sql-layer/12, вопрос 6).
     *
     * Без права ссылки нет вовсе — не пустая ссылка, а никакой: `href=""` браузер понял бы как ссылку
     * на ту же страницу, то есть как ссылку в никуда. Поэтому проверяются обе стороны: адрес в данных
     * и то, напечатана ли по нему ссылка.
     */
    private static function editLink(CheckRunner $runner): void
    {
        $runner->group('Экран дня: ссылка на правку');

        $address = self::address('/day/test_group/2026-12-08/edit');
        $view = self::view();

        $with = self::screen(self::sampleRows(), '2026-12-08', self::sampleDayRow(), canEdit: true);
        $runner->assertSame($address, $with['editUrl'], 'с правом «Изменение» — адрес формы правки');
        $runner->assertTrue(
            str_contains(
                self::flatten(self::render($view, $with)),
                '<a href="' . $address . '">редактировать</a>'
            ),
            'с правом «Изменение» ссылка напечатана'
        );

        $without = self::screen(self::sampleRows(), '2026-12-08', self::sampleDayRow());
        $runner->assertSame('', $without['editUrl'], 'без права «Изменение» — ссылки нет');
        $runner->assertTrue(
            !str_contains(self::flatten(self::render($view, $without)), 'редактировать'),
            'без права «Изменение» ссылки на экране нет вовсе'
        );
    }

    // ─── Ссылка на статистику ────────────────────────────────────────────────────

    /**
     * Ссылка на статистику месяца — в самом низу экрана дня (решение 125).
     *
     * Проверка повторяет правило своими словами — «Показать статистику за декабрь 2026 г.»
     * и адрес `/statistics/{группа}/{день}?level=1`, — а не пересказывает то, что вернул контроллер.
     * Другой месяц и год в случаях стоят затем, чтобы вписанное «декабрь 2026» не прошло за правило,
     * а пустой день и день за границей учёта — затем, что месяц открывается и без данных: пустая
     * таблица честнее пропавшей ссылки. Самый низ страницы проверяется концом разметки, а не
     * поиском ссылки в ней: ссылку, унесённую наверх, поиск бы не заметил.
     */
    private static function statisticsLink(CheckRunner $runner): void
    {
        $runner->group('Экран дня: ссылка на статистику');

        $view = self::view();
        $address = self::address('/statistics/test_group/2026-12-08?level=1');
        $text = 'Показать статистику за декабрь 2026 г.';
        $data = self::screen(self::sampleRows(), '2026-12-08', self::sampleDayRow());

        $runner->assertSame(
            $address,
            $data['statsLink']['href'],
            'адрес — статистика месяца этого дня, уровень показа — дни (1)'
        );
        $runner->assertSame($text, $data['statsLink']['text'], 'слова ссылки — «Показать статистику за декабрь 2026 г.»');
        $runner->assertTrue(
            str_ends_with(
                self::flatten(self::render($view, $data)),
                '<p><a href="' . $address . '">' . $text . '</a></p>'
            ),
            'ссылка стоит в самом низу экрана дня: ниже неё на экране ничего нет'
        );

        // Другой месяц и год: месяц и год берутся у дня, а не вписаны в слова и не взяты у календаря
        // (календарь можно открыть на другом месяце — подсказкой в адресе, — и ссылка за ним не идёт).
        $other = self::screen(self::sampleRows(), '2027-01-15', self::sampleDayRow());
        $runner->assertSame(
            self::address('/statistics/test_group/2027-01-15?level=1'),
            $other['statsLink']['href'],
            'другой день — свой месяц и год в адресе'
        );
        $runner->assertSame(
            'Показать статистику за январь 2027 г.',
            $other['statsLink']['text'],
            'другой день — свои слова: «за январь 2027 г.»'
        );
        $runner->assertSame(
            $address,
            self::screen(self::sampleRows(), '2026-12-08', self::sampleDayRow(), month: '2027-01')['statsLink']['href'],
            'календарь на чужом месяце — ссылка всё равно про месяц дня'
        );

        // Права «Изменение» ссылка не спрашивает: на статистику дня хватает права «Просмотр»,
        // а оно есть у каждого, кому виден сам экран дня.
        $runner->assertSame(
            $data['statsLink'],
            self::screen(self::sampleRows(), '2026-12-08', self::sampleDayRow(), canEdit: true)['statsLink'],
            'права «Изменение» ссылка не спрашивает — она есть и там, где правки не предлагают'
        );

        // Пустой день и день за границей учёта: статистика за такой месяц открывается пустой
        // таблицей (§7), поэтому ссылка на экране остаётся.
        $emptyHtml = self::flatten(self::render(
            $view,
            self::screen([], '2026-12-05', null, self::sampleFacts(), null, '2026-12-01')
        ));
        $runner->assertTrue(
            str_ends_with(
                $emptyHtml,
                '<p><a href="' . self::address('/statistics/test_group/2026-12-05?level=1') . '">'
                . $text . '</a></p>'
            ),
            'пустой день: ссылка на месте — пустой месяц открывается пустой таблицей'
        );

        $beforeFirstHtml = self::flatten(self::render(
            $view,
            self::screen([], '2026-11-20', null, self::sampleFacts(), null, '2026-12-01')
        ));
        $runner->assertTrue(
            str_contains($beforeFirstHtml, self::address('/statistics/test_group/2026-11-20?level=1')),
            'день за границей учёта: ссылка тоже есть'
        );
    }

    // ─── Таблица дня на выдуманных строках ───────────────────────────────────────

    /**
     * Ветви показа строки: считанная строка, строка вне учёта, статус не «ОК» и строка, у которой
     * оба признака сразу.
     */
    private static function rowsOfDay(CheckRunner $runner): void
    {
        $runner->group('Экран дня: строки таблицы');

        $data = self::screen(self::sampleRows(), '2026-12-08', self::sampleDayRow());
        $table = self::table($data);

        $runner->assertSame(
            'Работа группы Икс во вторник, 8 декабря 2026 г.',
            $data['title'],
            'заголовок дня: группа, день недели и дата'
        );

        $runner->assertSame('1', $table[0]['Номер'], 'номер строки — у считанной строки');
        $runner->assertSame(
            ['1', '', '', ''],
            array_column($table, 'Номер'),
            'номера строк: счётчик только по строкам, участвующим в среднем'
        );

        $runner->assertSame(self::words(5, 'часов'), $table[0]['Время'], 'время строки — часами и минутами');
        $runner->assertSame(self::words(1, 'час'), $table[1]['Время'], 'час в единственном числе — «1 час»');
        $runner->assertSame(
            self::words(2, 'часа') . ' ' . self::words(7, 'минут'),
            $table[0]['Неоплаченное'],
            'неоплаченное время строки — часами и минутами'
        );
        $runner->assertSame(
            self::words(0, 'часов'),
            $table[1]['Неоплаченное'],
            'нулевое время печатается, а не пропускается: «0 часов»'
        );

                // Переносы внутри значения (решение 111): промежуток между числом и словом неразрывный,
        // а между часами и минутами — обычный. Значит, у значения с минутами переносимый
        // промежуток ровно один и стоит он посередине, а целые часы не переносятся вовсе.
        $runner->assertSame(
            2,
            substr_count($table[0]['Неоплаченное'], self::NUMBER_WORD),
            'у «2 часа 7 минут» оба промежутка между числом и словом неразрывные'
        );
        $runner->assertSame(
            1,
            substr_count($table[0]['Неоплаченное'], ' '),
            'у «2 часа 7 минут» переносимый промежуток один — между часами и минутами'
        );
        $runner->assertSame(
            0,
            substr_count($table[0]['Время'], ' ') + substr_count($table[1]['Время'], ' ') + substr_count($table[1]['Неоплаченное'], ' '),
            'у целых часов переносимых промежутков нет: «5 часов», «1 час» и «0 часов» стоят одной строкой'
        );
        $runner->assertSame('5000₽', $table[0]['Оплата'], 'оплата строки — целые рубли со знаком');
        $runner->assertSame('+1,063', $table[0]['Баллы'], 'баллы строки — с запятой и тремя знаками');
        $runner->assertSame(
            'НЕ УЧИТЫВАЕТСЯ',
            $table[1]['Баллы'],
            'строка вне учёта: баллы не считаются, и это написано словами'
        );
        $runner->assertSame(
            self::words(1, 'час'),
            $table[1]['Время'],
            'строка вне учёта время показывает: «не учитывается в среднем» — не «не работал»'
        );

        $runner->assertSame('', $table[2]['Время'], 'статус не «ОК»: времени нет');
        $runner->assertSame('0₽', $table[2]['Оплата'], 'статус не «ОК»: оплата нулём, как в v2 — 0₽');
        $runner->assertSame(
            "\u{00A0}0,000",
            $table[2]['Баллы'],
            'статус не «ОК»: баллы нулём, а на месте знака — неразрывный пробел, как в v2'
            . ' (решения 101 и 103)'
        );

        $runner->assertSame(
            ['', 'ignore', 'ill', 'ignore'],
            array_column($table, 'Класс'),
            'классы строк: вне учёта, статус не «ОК», а строка с двумя признаками — «вне учёта»'
            . ' одной ветвью, как в v2 (решение 106)'
        );

        $runner->assertSame(
            'Данные о количестве работы в этот день в базу данных внёс пользователь Олег Правкин 2026-12-08 21:15:00',
            $data['editor'],
            'строка о том, кто вносил данные, — словами v2'
        );
        $runner->assertSame('платили всем', $data['comment'], 'комментарий дня берётся из строки дня');

        // День без нормы: столбцов оплаты нет вовсе, и это видно по признаку, а не по разметке.
        $withoutNorm = self::screen(self::sampleRows(), '2026-12-08');
        $runner->assertSame(false, $withoutNorm['paid'], 'нормы нет — день не оплачен');
        $runner->assertSame(null, $withoutNorm['norm'], 'нормы нет — норма NULL');
        $runner->assertSame(
            '',
            self::table($withoutNorm)[0]['Оплата'],
            'у неоплаченного дня оплата строки пуста'
        );

        $zeroNorm = self::screen(
            self::sampleRows(),
            '2026-12-08',
            ['НормаОплаты' => 0, 'Комментарий' => '', 'ФамилияРедактора' => '', 'ИмяРедактора' => '', 'МоментИзменения' => '']
        );
        $runner->assertSame(false, $zeroNorm['paid'], 'нулевая норма — тоже «день не оплачен»');
        // Ноль в колонке нормы читается как «нормы нет» везде (решение 121), а не только на календаре:
        // экран дня видит тот же NULL, что и строка дня после чтения.
        $runner->assertSame(null, $zeroNorm['norm'], 'ноль в базе — норма NULL, а не ноль');

        // Пустой день: слова о состоянии и их классы.
        $fresh = self::screen([], '2026-12-06');
        $runner->assertSame('Нет данных', $fresh['stateWord'], 'пустой свежий день: «Нет данных»');
        $runner->assertSame('no_data', $fresh['wordClass'], 'пустой свежий день: слово классом no_data');
        $runner->assertSame(false, $fresh['paid'], 'пустой день: нормы нет, день не оплачен');

        $boundary = self::screen([], '2026-12-05');
        $runner->assertSame(
            'Выходной день',
            $boundary['stateWord'],
            'пустой день ровно на границе порога — уже выходной'
        );
        $runner->assertSame('day_off', $boundary['wordClass'], 'выходной день: слово классом day_off');

        $beforeFirst = self::screen([], '2026-11-30', null, [], null, '2026-12-01');
        $runner->assertSame(
            'Нет данных',
            $beforeFirst['stateWord'],
            'дата раньше первой даты группы: на экране дня — «Нет данных»'
        );
        $runner->assertSame('no_data', $beforeFirst['wordClass'], 'дата вне учёта: слово классом no_data');

        $working = self::screen(self::sampleRows(), '2026-12-08');
        $runner->assertSame(null, $working['stateWord'], 'рабочий день слова о состоянии не получает');
        $runner->assertSame(null, $working['wordClass'], 'рабочий день класса слова не получает');

        $paid = self::screen(self::sampleRows(), '2026-12-08', self::sampleDayRow());
        $runner->assertSame('paid', $paid['state'], 'день с работой и нормой — оплаченный рабочий день');
        $runner->assertSame(1000.0, $paid['norm'], 'норма дня берётся из строки дня');
    }

    // ─── Календарь на выдуманных фактах ──────────────────────────────────────────

    /**
     * Клетки календаря: классы, подписи, выделение, ссылки и навигация.
     *
     * Факты месяца задаются здесь вручную, чтобы в одном месяце сошлись все состояния сразу:
     * оплаченный день, рабочий день без нормы, день с нормой, но без работы, выходной и «данных
     * нет». Последний — отдельная тонкость: норма без работы оплаченным днём не делает, и это
     * правило одно на клетку и на экран дня.
     */
    private static function calendarScreen(CheckRunner $runner): void
    {
        $runner->group('Экран дня: календарь');

        $facts = self::sampleFacts();
        $range = null;
        $data = self::screen(
            self::sampleRows(),
            '2026-12-08',
            self::sampleDayRow(),
            $facts,
            null,
            '2026-12-01',
            self::TODAY,
            self::WEEK_FIRST_DAY,
            // Диапазон передаётся по имени: перед ним у экрана стоит ещё право на правку, и
            // позиционный довод уехал бы в него (проверка 07.12.2026 — так и случилось: случай
            // календаря покраснел на типе довода, а не на клетках).
            range: $range
        );

        $runner->assertSame(
            ['2026-11-30', '2027-01-03'],
            $range,
            'календарь читается одним диапазоном — от первой клетки сетки до последней'
        );
        $runner->assertSame('2026-12', $data['shownMonth'], 'без подсказки в адресе календарь открыт на месяце дня');

        $paidCell = self::cell($data, '2026-12-07');
        $runner->assertSame('day_paid', $paidCell['Класс'], 'оплаченный день: клетка красится фоном оплаты');
        $runner->assertSame('', $paidCell['КлассСсылки'], 'оплаченный день: класс состояния на ссылку не идёт');
        $runner->assertSame('Рабочий день', $paidCell['Подпись'], 'оплаченный день: подпись «Рабочий день»');

        $workingCell = self::cell($data, '2026-12-09');
        $runner->assertSame('', $workingCell['Класс'], 'рабочий день без нормы клетка ничем не выделяет');
        $runner->assertSame('Рабочий день', $workingCell['Подпись'], 'рабочий день без нормы: подпись та же');

        $runner->assertSame(
            'day_off',
            self::cell($data, '2026-12-05')['Класс'],
            'пустой день ровно на границе порога — уже выходной'
        );
        $runner->assertSame(
            'Выходной день',
            self::cell($data, '2026-12-02')['Подпись'],
            'пустой день старше порога — выходной, и это видно по подписи клетки'
        );
        $runner->assertSame(
            'day_off',
            self::cell($data, '2026-12-03')['Класс'],
            'норма без работы оплаченным днём не делает: клетка — выходной'
        );
        $runner->assertSame(
            'no_data',
            self::cell($data, '2026-12-06')['Класс'],
            '«данных нет» — свой класс клетки'
        );

        $outside = self::cell($data, '2026-11-30');
        $runner->assertSame('out_of_range_date', $outside['Класс'], 'дата вне учёта: клетка приглушена');
        $runner->assertSame('out_of_range_date', $outside['КлассСсылки'], 'дата вне учёта: класс стоит на ссылке');
        $runner->assertSame('another_month', $outside['КлассКлетки'], 'клетка хвоста соседнего месяца — «another_month»');
        $runner->assertSame(null, $outside['Подпись'], 'дата вне учёта подписи не получает');

        // Будущая дата — та же приглушённая клетка, что и дата до начала учёта (решение 113),
        // а у даты соседнего месяца она светлее: класс один, различает их оформление.
        $future = self::cell($data, '2026-12-11');
        $runner->assertSame('out_of_range_date', $future['Класс'], 'будущая дата: клетка приглушена');
        $runner->assertSame('out_of_range_date', $future['КлассСсылки'], 'будущая дата: класс стоит и на ссылке');
        $runner->assertSame('', $future['КлассКлетки'], 'будущая дата своего месяца — без класса соседнего месяца');
        $runner->assertSame(null, $future['Подпись'], 'будущая дата подписи не получает');

        $tail = self::cell($data, '2027-01-03');
        $runner->assertSame(
            'another_month',
            $tail['КлассКлетки'],
            'будущая дата соседнего месяца — клетка «another_month»'
        );
        $runner->assertSame(
            'out_of_range_date',
            $tail['КлассСсылки'],
            'и класс у неё тот же приглушённый: светлее её делает оформление'
        );
        $runner->assertSame(
            'out_of_range_date',
            $tail['Класс'],
            'и клетка приглушена тем же классом — светлее её делает оформление соседнего месяца'
        );
        $runner->assertSame(null, $tail['Подпись'], 'будущая дата соседнего месяца подписи тоже не получает');

        $runner->assertSame(
            'selected day_paid',
            self::cell($data, '2026-12-08')['КлассКлетки'],
            'у показанного оплаченного дня на клетке оба класса: выделение и оплата'
        );
        $runner->assertSame(
            'selected',
            self::cell(
                self::screen(self::sampleRows(), '2026-12-09', null, $facts, null, '2026-12-01'),
                '2026-12-09'
            )['КлассКлетки'],
            'показанный неоплаченный день выделен и больше ничем не помечен'
        );
        $runner->assertSame(
            'selected_another_month',
            self::cell(
                self::screen([], '2026-11-30', null, $facts, '2026-12', '2026-12-01'),
                '2026-11-30'
            )['КлассКлетки'],
            'выбранный день хвоста соседнего месяца выделен своим классом'
        );

        $runner->assertSame(
            self::address('/day/test_group/2026-12-09'),
            self::cell($data, '2026-12-09')['Ссылка'],
            'ссылка клетки месяца дня — без подсказки о месяце'
        );
        $runner->assertSame(
            self::address('/day/test_group/2026-11-30'),
            $outside['Ссылка'],
            'ссылка клетки ведёт на сам день: месяц показа берётся из дня, как в v2'
        );
        $runner->assertSame(
            self::address('/day/test_group/2026-12-08?month=2026-11'),
            $data['nav']['ПредМесяц'],
            'навигация: предыдущий месяц'
        );
        $runner->assertSame(
            self::address('/day/test_group/2026-12-08?month=2027-12'),
            $data['nav']['СледГод'],
            'навигация: следующий год'
        );
        $runner->assertSame('декабрь', $data['nav']['Месяц'], 'навигация: месяц назван именительным падежом');
        $runner->assertSame('2026', $data['nav']['Год'], 'навигация: год показанного месяца');

        $dayNav = $data['nav']['День'];
        $runner->assertSame(
            [
                'Число' => '08',
                'Пред' => self::address('/day/test_group/2026-12-07'),
                'След' => self::address('/day/test_group/2026-12-09'),
            ],
            $dayNav,
            'строка дней ведёт на соседние дни, когда день попал в сетку'
        );
        $runner->assertSame(
            null,
            self::screen(self::sampleRows(), '2026-12-08', self::sampleDayRow(), $facts, '2027-01')['nav']['День'],
            'календарь на другом месяце: ходить по дням некуда, строки нет'
        );

        $runner->assertSame(
            ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'],
            $data['nav']['ДниНедели'],
            'дни недели начинаются с первого дня недели из настроек'
        );
        $runner->assertSame(
            ['Вс', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб'],
            self::screen(
                self::sampleRows(),
                '2026-12-08',
                self::sampleDayRow(),
                $facts,
                null,
                '2026-12-01',
                self::TODAY,
                7
            )['nav']['ДниНедели'],
            'первый день недели — настройка, а не зашитое «Пн»'
        );

        $runner->assertSame(
            [],
            self::cellProblems($data, $facts, self::TODAY, self::NO_DATA_DAYS, '2026-12-01'),
            'клетки месяца: класс, подпись, выделение и ссылка — по фактам дня'
        );
    }

    // ─── Разметка ────────────────────────────────────────────────────────────────

    /**
     * Разметка проверяется настоящим View: шаблоны рендерятся в строку, а в строке ищутся клетки.
     * Пустое место в разметке — такая же ошибка, как неверное число, и увидеть её можно только так.
     */
    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Экран дня: разметка');

        $view = self::view();

        $paid = self::screen(self::sampleRows(), '2026-12-08', self::sampleDayRow(), self::sampleFacts(), null, '2026-12-01');
        $paidHtml = self::flatten(self::render($view, $paid));

        $runner->assertTrue(
            str_contains($paidHtml, '<td>Оплата</td>'),
            'оплаченный день: в разметке есть столбец «Оплата»'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<td>Неоплаченное время</td>'),
            'оплаченный день: в разметке есть столбец «Неоплаченное время»'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<p>Норма оплаты: 1000 ₽/час</p>'),
            'оплаченный день: строка нормы оплаты — словами v2'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<p class="editorinfo">Данные о количестве работы в этот день'),
            'разметка: строка о том, кто вносил данные'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<td class="points">+1,063</td>'),
            'разметка: баллы выровнены вправо моноширинным шрифтом'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<td><i>i</i></td>'),
            'разметка: первая клетка шапки — курсивное «i», как в v2'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<td>Баллы за&nbsp;день</td>')
                && !str_contains($paidHtml, '<td>Баллы за день</td>'),
            'разметка: «Баллы за день» — с неразрывным промежутком внутри: перенос только сразу после «Баллы» (решение 111)'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<div class="table_scroll">')
                && str_contains($paidHtml, '<table class="musicians">'),
            'разметка: таблица дня стоит в своей рамке прокрутки (решение 111)'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<span class="h">Работа группы Икс во вторник'),
            'разметка: заголовок дня — абзац с классом «h», как в v2'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<tr class="ignore">')
                && str_contains($paidHtml, '<td></td> <td>Петров</td>'),
            'разметка: строка вне учёта помечена классом ignore и inline-стиля не несёт'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<tr class="ill">')
                && str_contains($paidHtml, '<td></td> <td>Сидоров</td> <td>Анна</td> <td>Б</td> <td></td>'),
            'разметка: у строки со статусом не «ОК» времени нет, а фон даёт класс, а не inline-стиль'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<tr class="ignore"> <td></td> <td>Кузнецов</td>')
                && !str_contains($paidHtml, 'ignore ill'),
            'разметка: строка с двумя признаками — «вне учёта» одной ветвью, как в v2'
        );
        $runner->assertTrue(
            str_contains($paidHtml, '<tr style="background-color: #')
                && str_contains($paidHtml, '<td>1</td> <td>Иванов</td>'),
            'разметка: фон по баллам стоит inline-стилем на считанной строке, как в v2'
        );

        $free = self::flatten(self::render($view, self::screen(self::sampleRows(), '2026-12-08')));
        $runner->assertTrue(
            !str_contains($free, '<td>Оплата</td>'),
            'неоплаченный день: столбца «Оплата» в разметке нет'
        );
        $runner->assertTrue(
            !str_contains($free, 'Норма оплаты'),
            'неоплаченный день: строки о норме оплаты нет'
        );

        $empty = self::flatten(self::render($view, self::screen([], '2026-12-05', null, self::sampleFacts(), null, '2026-12-01')));
        $runner->assertTrue(
            str_contains($empty, '<p class="day_off">Выходной день</p>'),
            'пустой день: вместо таблицы — слово о состоянии'
        );
        $runner->assertTrue(
            !str_contains($empty, '<table class="musicians">'),
            'пустой день: таблицы музыкантов нет вовсе'
        );
        $runner->assertTrue(
            !str_contains($empty, 'table_scroll'),
            'пустой день: рамки прокрутки нет — таблицы нет вовсе'
        );

        $escaped = self::screen(
            [array_merge(self::sampleRows()[0], ['Фамилия' => 'Иванов<b>', 'Имя' => '<Пётр>'])],
            '2026-12-08',
            ['НормаОплаты' => null, 'Комментарий' => 'комментарий <script>', 'ФамилияРедактора' => 'Правкин', 'ИмяРедактора' => 'Олег', 'МоментИзменения' => '2026-12-08 21:15:00']
        );
        $escapedHtml = self::flatten(self::render($view, $escaped));
        $runner->assertTrue(
            str_contains($escapedHtml, '&lt;b&gt;') && !str_contains($escapedHtml, '<b>'),
            'разметка: фамилия с угловыми скобками экранирована'
        );
        $runner->assertTrue(
            str_contains($escapedHtml, '&lt;script&gt;'),
            'разметка: комментарий экранирован'
        );

        $calendarHtml = $view->renderPartial('day/calendar.php', $paid);
        $runner->assertTrue(
            str_contains(self::flatten($calendarHtml), 'декабрь')
                && str_contains(self::flatten($calendarHtml), '2026'),
            'календарь: в шапке месяц и год — двумя строками, как в v2'
        );
        $runner->assertTrue(
            str_contains(
                self::flatten($calendarHtml),
                '<td><a class="day_off" title="Выходной день" href="'
                . self::address('/day/test_group/2026-12-02') . '">02</a></td>'
            ),
            'календарь: клетка выходного — ссылка с классом и подписью'
        );
        $runner->assertTrue(
            str_contains(self::flatten($calendarHtml), '>08</span></td>'),
            'календарь: число выбранного дня — текстом, без ссылки на ту же страницу (решение 102)'
        );
        $runner->assertTrue(
            str_contains(self::flatten($calendarHtml), '<tr class="navigation">')
                && str_contains(self::flatten($calendarHtml), self::address('/day/test_group/2026-12-07'))
                && str_contains(self::flatten($calendarHtml), self::address('/day/test_group/2026-12-09')),
            'календарь: третья строка — переход по дням, и только когда день попал в сетку'
        );
        $runner->assertSame(
            9,
            substr_count($calendarHtml, '<tr'),
            'календарь: две строки навигации (годы и месяцы), дни недели, пять недель и переход по дням'
        );
    }

    /**
     * Оформление узкого экрана — вторая половина решения 111. Одно правило живёт в двух файлах:
     * разметка даёт таблице рамку прокрутки (div.table_scroll), оформление — ей прокрутку вбок
     * и узкие отступы страницы. Такое расхождение молчаливо: разметка и оформление сверяются
     * порознь и расходятся незаметно (урок решения 109). Поэтому вторая половина читается здесь
     * текстом оформления, а разметку проверяет markup() тем же прогоном.
     *
     * Объявления рамки берутся из её собственного правила, а не из всего файла: порядок слов
     * в правиле и соседи по файлу проверке безразличны. Прокрутка и отступы обязаны лежать
     * внутри @media — на широком экране таблица дня стоит как в v2, и это тоже проверяется.
     */
    private static function style(CheckRunner $runner): void
    {
        $runner->group('Экран дня: оформление узкого экрана');

        $path = dirname(__DIR__, 2) . '/assets/main.css';
        $css = is_file($path) ? (string) file_get_contents($path) : '';

        // Пробелы вокруг знаков и скобок уходят, а между словами остаются одним пробелом:
        // правило читается здесь почти так же, как записано в файле. Вырезать все пробелы
        // нельзя — потомок склеился бы с родителем (`.another_month a.out_of_range_date`
        // стало бы `.another_montha.out_of_range_date`), и проверка искала бы в оформлении
        // то, чего там не бывает: на этом первая редакция случая с краской и покраснела.
        $rules = (string) preg_replace('/\s*([{};:,()])\s*/', '$1', (string) preg_replace('/\s+/', ' ', $css));

        $found = [];
        $frame = '';

        if (preg_match('/\.table_scroll\{([^}]*)\}/', $rules, $found) === 1) {
            $frame = $found[1];
        }

        $runner->assertTrue(
            str_contains($frame, 'clear:both') && str_contains($frame, 'overflow-x:auto'),
            'оформление: рамка таблицы дня встаёт под календарём и прокручивается вбок'
        );

        // Место правила важнее его слов: объявленное вне @media, оно переделало бы и широкий
        // экран. Здесь же проверяется, что на узком экране убраны оба выравнивания вправо —
        // счётчик сессии и календарь (решение 112): выровненному вправо на телефоне места нет.
        $narrowAt = strpos($rules, '@media(max-width:40em){');
        $inside = [
            '.wrap{padding:0.4cm 5px}',
            '.calendar{float:none}',
            '.user .session{float:none;display:block}',
            '.sql_log{margin:0.4cm 5px}',
        ];

        foreach ($inside as $rule) {
            $at = strpos($rules, $rule);

            $runner->assertTrue(
                $narrowAt !== false && $at !== false && $at > $narrowAt,
                'оформление: ' . $rule . ' — только узкий экран, широкая страница остаётся как в v2'
            );
        }

        // Краски приглушённой даты (решение 113): приглушение — это класс, а цвет классу даёт
        // оформление. Обе краски взяты у v2, и обе стоят на месте — иначе приглушённая клетка
        // вышла бы чёрной, а заметить это было бы нечем: разметка класс печатает верный.
        // Вторая запись — потомок, и она держится на пробеле между родителем и потомком:
        // отсюда и правило чтения оформления выше.
        foreach (
            [
                'a.out_of_range_date{color:#A0A000}',
                '.another_month a.out_of_range_date{color:#E0E000}',
            ] as $color
        ) {
            $runner->assertTrue(
                str_contains($rules, $color),
                'оформление: краска приглушённой даты на месте — ' . $color
            );
        }
    }

    // ─── Экран дня в базе ────────────────────────────────────────────────────────

    private static function database(CheckRunner $runner, PDO $pdo, Config $config): void
    {
        $settings = new Settings($config, new SettingsRepository($pdo));
        $noDataDays = $settings->int('calendar.no_data_days');
        $weekFirstDay = $settings->int('calendar.week_first_day');
        // «Сегодня» — по часам сервера, как и на экране дня: экран показывает день из адреса,
        // а «сегодня» считает по часам. Со сдвигом дня (настройка calendar.day_offset, §16)
        // считается только день пункта меню «Календарь работы» (решение 97), и в этот случай
        // он не заходит.
        $today = DateText::today();
        $days = new DayRepository($pdo);

        $paid = self::pickDay($pdo, 'd.НормаОплаты > 0');

        if ($paid === null) {
            $runner->skip('день с нормой оплаты', 'в копии нет дня с нормой оплаты — случай не проверен');
        } else {
            self::checkDay($runner, $pdo, $days, 'день с нормой оплаты', $paid, $today, $noDataDays, $weekFirstDay);
        }

        $plain = self::pickDay($pdo, 'd.НормаОплаты IS NULL OR d.НормаОплаты <= 0');

        if ($plain === null) {
            $runner->skip('день без нормы оплаты', 'в копии нет дня без нормы оплаты — случай не проверен');
        } else {
            self::checkDay($runner, $pdo, $days, 'день без нормы оплаты', $plain, $today, $noDataDays, $weekFirstDay);
        }
    }

    /**
     * Один настоящий день копии, сверенный целиком: таблица, состояние, клетки календаря
     * и разметка. Все ожидания считаются здесь по сырым данным — тем, что отдал репозиторий,
     * и тем, что вернул собственный запрос проверки.
     *
     * @param array{Дата: string, Инструмент: string} $day
     */
    private static function checkDay(
        CheckRunner $runner,
        PDO $pdo,
        DayRepository $days,
        string $label,
        array $day,
        string $today,
        int $noDataDays,
        int $weekFirstDay
    ): void {
        $instrument = $day['Инструмент'];
        $date = $day['Дата'];
        $group = self::groupRow($pdo, $instrument);

        if ($group === null) {
            $runner->fail($label, 'группа не найдена: ' . $instrument);

            return;
        }

        $rows = $days->dayForView($instrument, $date);
        $dayRow = $days->dayRow($instrument, $date);
        $bounds = (new MetaRepository($pdo))->dates($instrument);
        $normValue = $dayRow === null ? null : ($dayRow['НормаОплаты'] ?? null);
        $norm = $normValue === null || (string) $normValue === '' ? null : (float) $normValue;
        $paid = $norm !== null && $norm > 0.0;

        $data = DayController::screenData(
            $group,
            $date,
            $today,
            null,
            $dayRow,
            $rows,
            $bounds,
            self::repositoryFacts($days, $instrument),
            $noDataDays,
            $weekFirstDay,
            self::PRECISION,
            self::COLOR_LIMIT
        );

        $table = self::table($data);

        $runner->assertSame(
            count($rows),
            count($table),
            $label . ' (' . $date . '): число строк таблицы — по занятости'
        );

        $expected = self::expectedRows($rows, $paid);
        $problems = [];

        foreach ($expected as $index => $row) {
            foreach ($row as $key => $value) {
                $actual = $table[$index][$key] ?? null;

                if ($actual !== $value) {
                    $problems[] = ($index + 1) . '. ' . $key . ': ожидалось «' . $value . '», получено «' . (string) $actual . '»';
                }
            }
        }

        $runner->assertSame(
            '',
            implode('; ', array_slice($problems, 0, self::SHOWN_PROBLEMS)),
            $label . ' (' . $date . '): все клетки строк — по сырым данным'
        );

        $state = self::state($rows !== [], $norm, $date, $today, $noDataDays, $bounds['ПерваяДата']);
        $runner->assertSame($state, $data['state'], $label . ' (' . $date . '): состояние дня — по сырым данным');
        $runner->assertSame(
            self::WORDS[$state] ?? null,
            $data['stateWord'],
            $label . ' (' . $date . '): слово о состоянии'
        );
        $runner->assertSame(
            self::WORD_CLASSES[$state] ?? null,
            $data['wordClass'],
            $label . ' (' . $date . '): класс слова о состоянии'
        );
        $runner->assertSame($paid, $data['paid'], $label . ' (' . $date . '): признак «день оплачен» — по норме');

        self::checkDetails($runner, $label, $date, $rows, $table, $paid);

        if (self::cells($data) === []) {
            $runner->fail($label . ' (' . $date . ')', 'календарь дня пуст: ни одной клетки');

            return;
        }

        // Клетки календаря сверяются со своим запросом, а не с DayRepository::calendar: он отдаёт
        // экрану факты, и расхождение между двумя чтениями должно быть видно.
        [$from, $to] = self::rangeOf(self::cells($data));
        $monthFacts = self::monthFacts($pdo, $instrument, $from, $to);
        $runner->assertSame(
            [],
            self::cellProblems($data, $monthFacts, $today, $noDataDays, $bounds['ПерваяДата']),
            $label . ' (' . $date . '): клетки календаря месяца — по сырым данным'
        );

        $html = self::flatten(self::render(self::view(), $data));
        $runner->assertSame(
            $paid,
            str_contains($html, '<td>Оплата</td>'),
            $label . ' (' . $date . '): столбец оплаты — по норме дня'
        );
        // «День оплачен» и «норма показана» — одно и то же условие: норма печатается тогда,
        // когда она есть и больше нуля, то есть ровно при $paid. Отдельная проверка на null
        // здесь ничего не добавляла.
        $runner->assertSame(
            $paid,
            str_contains($html, 'Норма оплаты: ' . self::rate($normValue) . ' ₽/час'),
            $label . ' (' . $date . '): строка нормы оплаты — по норме дня'
        );
    }

    /**
     * Строки, ради которых день и выбирался: вне учёта и со статусом не «ОК». Если таких строк
     * в дне нет, случай помечается пропущенным, а не считается пройденным.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, string>> $table
     */
    private static function checkDetails(
        CheckRunner $runner,
        string $label,
        string $date,
        array $rows,
        array $table,
        bool $paid
    ): void
    {
        $ignored = null;
        $other = null;
        $both = null;

        foreach ($rows as $index => $row) {
            if ($ignored === null && (int) $row['Учёт'] === 0) {
                $ignored = $table[$index];
            }
            // Строка «статус не ОК» — только та, что стоит в учёте: у строки с нулевым учётом
            // класс даёт первая ветвь v2, и класса ill у неё нет вовсе (решение 106).
            if ($other === null && (int) $row['Учёт'] !== 0 && (string) $row['Статус'] !== 'ОК') {
                $other = $table[$index];
            }
            if ($both === null && (int) $row['Учёт'] === 0 && (string) $row['Статус'] !== 'ОК') {
                $both = $table[$index];
            }
        }

        if ($ignored === null) {
            $runner->skip($label . ' (' . $date . '): строка вне учёта', 'в этом дне строк с нулевым учётом нет');
        } else {
            $runner->assertSame(
                'НЕ УЧИТЫВАЕТСЯ',
                $ignored['Баллы'],
                $label . ' (' . $date . '): строка вне учёта — «НЕ УЧИТЫВАЕТСЯ»'
            );
            $runner->assertSame(
                'ignore',
                $ignored['Класс'],
                $label . ' (' . $date . '): строка вне учёта помечена одним классом ignore'
            );
            $runner->assertSame(
                '',
                $ignored['Фон'],
                $label . ' (' . $date . '): у строки вне учёта inline-стиля нет — фон даёт класс'
            );
        }

        if ($other === null) {
            $runner->skip(
                $label . ' (' . $date . '): строка в учёте со статусом не «ОК»',
                'в этом дне строк в учёте со статусом не «ОК» нет'
            );
        } else {
            $runner->assertSame(
                '',
                $other['Время'],
                $label . ' (' . $date . '): у строки со статусом не «ОК» времени нет'
            );
            // На оплаченном дне столбец «Оплата» заполнен у каждой строки: у нерабочей там нуль
            // (так печатал v2, пара show_day_1), а на неоплаченном дня столбца в разметке нет вовсе.
            $runner->assertSame(
                $paid ? '0₽' : '',
                $other['Оплата'],
                $label . ' (' . $date . '): оплата у строки не «ОК» — нуль или пусто по норме дня'
            );
            $runner->assertSame(
                'ill',
                $other['Класс'],
                $label . ' (' . $date . '): строка в учёте со статусом не «ОК» — класс ill'
            );
            $runner->assertSame(
                '',
                $other['Фон'],
                $label . ' (' . $date . '): у строки не «ОК» inline-стиля нет — фон даёт класс'
            );
        }

        // Строка с двумя признаками сразу — отдельный случай: в v2 её забирала первая ветвь,
        // и inline-стиля у неё тоже нет (решение 106).
        if ($both === null) {
            $runner->skip(
                $label . ' (' . $date . '): строка вне учёта со статусом не «ОК»',
                'в этом дне такой строки нет'
            );
        } else {
            $runner->assertSame(
                'ignore',
                $both['Класс'],
                $label . ' (' . $date . '): строка с двумя признаками — «вне учёта» одной ветвью'
            );
            $runner->assertSame(
                '',
                $both['Фон'],
                $label . ' (' . $date . '): у строки с двумя признаками inline-стиля нет'
            );
        }
    }

    // ─── Данные проверки ─────────────────────────────────────────────────────────

    /**
     * День выбирается по данным, а не по названию группы (решение 32): сперва тот, где заполнены
     * все три ветви пометки строки — «вне учёта», «статус не ОК» и обе сразу (решение 106), —
     * потом тот, где больше всего строк «интересных» (вне учёта или не «ОК»), а среди равных
     * самый полный. Так в проверку попадают ветви, ради которых она и написана: без первого
     * условия день с нерабочей строкой в учёте проигрывал бы дню, где такие строки все вне учёта.
     */
    /**
     * @return array{Дата: string, Инструмент: string}|null
     */
    private static function pickDay(PDO $pdo, string $condition): ?array
    {
        $statement = $pdo->prepare(
            'SELECT z.Дата AS Дата, z.Инструмент AS Инструмент,'
            . ' (SUM(m.Учёт = 0 AND z.Статус = ?) > 0)'
            . ' + (SUM(m.Учёт <> 0 AND z.Статус <> ?) > 0)'
            . ' + (SUM(m.Учёт = 0 AND z.Статус <> ?) > 0) AS Ветвей,'
            . ' SUM(m.Учёт = 0) + SUM(z.Статус <> ?) AS Интересных, COUNT(*) AS Строк'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE ' . $condition
            . ' GROUP BY z.Дата, z.Инструмент'
            . ' ORDER BY Ветвей DESC, Интересных DESC, Строк DESC, z.Дата DESC LIMIT 1'
        );
        $statement->execute(['ОК', 'ОК', 'ОК', 'ОК']);

        /** @var array{Дата: string, Инструмент: string}|false $row */
        $row = $statement->fetch();

        return $row === false ? null : ['Дата' => (string) $row['Дата'], 'Инструмент' => (string) $row['Инструмент']];
    }

    /**
     * Факты месяца для проверки — своим запросом, а не тем, которым их читает DayRepository.
     * Смысл тот же, запись другая: строка дня даёт норму, занятость даёт число строк; занятость
     * без строки дня не считается (её и экран не покажет), строка дня без занятости считается
     * нулём — и это как раз то, что делает день выходным при живой норме.
     *
     * @return array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}>
     */
    private static function monthFacts(PDO $pdo, string $instrument, string $from, string $to): array
    {
        $statement = $pdo->prepare(
            'SELECT d.Дата AS Дата, d.НормаОплаты AS НормаОплаты,'
            . ' (SELECT COUNT(*) FROM Занятость z'
            . ' JOIN Музыканты m ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' WHERE z.Дата = d.Дата AND z.Инструмент = d.Инструмент) AS Строк'
            . ' FROM Дни d WHERE d.Инструмент = ? AND d.Дата BETWEEN ? AND ?'
        );
        $statement->execute([$instrument, $from, $to]);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $statement->fetchAll();
        $facts = [];

        foreach ($rows as $row) {
            $date = (string) $row['Дата'];
            $facts[$date] = [
                'Дата' => $date,
                'НормаОплаты' => $row['НормаОплаты'] === null || $row['НормаОплаты'] === ''
                    ? null
                    : (float) $row['НормаОплаты'],
                'Строк' => (int) $row['Строк'],
            ];
        }

        return $facts;
    }

    /**
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    private static function groupRow(PDO $pdo, string $instrument): ?array
    {
        $statement = $pdo->prepare('SELECT Инструмент, Instrument, Ирм, НормаОплаты FROM Группы WHERE Инструмент = ? LIMIT 1');
        $statement->execute([$instrument]);

        /** @var array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|false $row */
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    // ─── Ожидания ────────────────────────────────────────────────────────────────

    /**
     * Ожидаемые клетки строки дня — своим счётом.
     *
     * Повторяются здесь правила печати: сколько знаков у баллов, где знак рубля, что печатается
     * вместо времени у человека со статусом не «ОК» и что вместо баллов у строки вне учёта.
     * Формулу проверка не пересчитывает: баллы, оплату и неоплаченное время считает база, и за них
     * отвечает DayChecks — здесь важен только показ.
     *
     * @param list<array<string, mixed>> $rows строки, как их отдал DayRepository
     *
     * @return list<array<string, string>>
     */
    private static function expectedRows(array $rows, bool $paid): array
    {
        $table = [];
        $number = 0;

        foreach ($rows as $row) {
            $accounting = (int) $row['Учёт'];
            $status = (string) $row['Статус'];
            $worked = $status === 'ОК';
            $counted = $accounting !== 0 && $worked;

            if ($counted) {
                $number++;
            }

            $table[] = [
                'Номер' => $counted ? (string) $number : '',
                'Фамилия' => (string) $row['Фамилия'],
                'Имя' => (string) $row['Имя'],
                'Статус' => $status,
                'Время' => $worked ? self::minutes((int) $row['Время']) : '',
                // На оплаченном дне «Оплата» заполнена у каждой строки: у нерабочего дня
                // там нуль, а не пустое место (как в v2, пара show_day_1).
                'Оплата' => $paid ? self::payment($worked ? ($row['Оплата'] ?? 0.0) : 0.0) : '',
                'Неоплаченное' => $paid && $worked ? self::minutes((int) $row['НеоплаченноеВремя']) : '',
                // Баллы: знак перед ненулевым числом (решение 101), а строка не «ОК» печатает
                // нуль, а не пустое место.
                'Баллы' => $accounting === 0
                    ? 'НЕ УЧИТЫВАЕТСЯ'
                    : self::points($worked ? (float) ($row['Баллы'] ?? 0.0) : 0.0),
                'Класс' => $accounting === 0 ? 'ignore' : ($worked ? '' : 'ill'),
                // Фон строки — по числу баллов, шкалой дня, и только у строки, участвующей в среднем
                // (решение 106). Формулу цвета проверяют SumScreenChecks и PointsChecks, здесь важно,
                // что столбец доходит до разметки и что предел — 6.
                'Фон' => $counted ? PointsColor::of((float) ($row['Баллы'] ?? 0.0), self::COLOR_LIMIT) : '',
            ];
        }

        return $table;
    }

    /**
     * Состояние дня — своё правило, через strtotime, а не через DayState::of: проверка, зовущая
     * DayState, повторит его ответ и на ошибке в нём останется зелёной.
     */
    private static function state(
        bool $worked,
        ?float $norm,
        string $date,
        string $today,
        int $noDataDays,
        ?string $firstDate
    ): string {
        if ($worked) {
            return $norm !== null && $norm > 0.0 ? 'paid' : 'working';
        }

        if ($firstDate !== null && $date < $firstDate) {
            return 'out_of_range';
        }

        // Будущая дата — та же приглушённая клетка, что и дата до начала учёта (решение 113).
        if ($date > $today) {
            return 'out_of_range';
        }

        $boundary = date('Y-m-d', (int) strtotime($today . ' -' . $noDataDays . ' days'));

        return $date <= $boundary ? 'day_off' : 'no_data';
    }

    /**
     * Расхождения по клеткам календаря: класс, подпись и выделение. Пусто — всё сошлось.
     * Ссылка сверяется отдельно: она не следует из состояния дня, а собирается из имени группы.
     *
     * @param array<string, mixed>                                                 $data
     * @param array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}> $facts
     *
     * @return list<string>
     */
    private static function cellProblems(array $data, array $facts, string $today, int $noDataDays, ?string $firstDate): array
    {
        $problems = [];

        foreach (self::cells($data) as $cell) {
            $date = (string) $cell['Дата'];
            $fact = $facts[$date] ?? null;
            $state = self::state(
                $fact !== null && $fact['Строк'] > 0,
                $fact === null ? null : $fact['НормаОплаты'],
                $date,
                $today,
                $noDataDays,
                $firstDate
            );

            $selected = $date === (string) $data['date'];
            $inMonth = (bool) $cell['ВМесяце'];
            $selection = $selected
                ? ($inMonth ? 'selected' : 'selected_another_month')
                : ($inMonth ? '' : 'another_month');

            $expected = [
                'Число' => substr($date, 8, 2),
                'Класс' => self::CELL_CLASSES[$state],
                'КлассКлетки' => trim($selection . ' ' . ($state === 'paid' ? 'day_paid' : '')),
                'КлассСсылки' => $state === 'paid' ? '' : self::CELL_CLASSES[$state],
                'Подпись' => self::LABELS[$state],
                'Выбран' => $selected,
            ];

            foreach ($expected as $key => $value) {
                $actual = $cell[$key] ?? null;

                if ($actual !== $value) {
                    $problems[] = $date . ' ' . $key . ': ожидалось «' . (string) $value . '», получено «' . (string) $actual . '»';
                }
            }
        }

        return array_slice($problems, 0, self::SHOWN_PROBLEMS);
    }

    // ─── Числа и время: второй записью того же правила ───────────────────────────

    private static function minutes(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        $text = self::numeral($hours, 'час', 'часа', 'часов');

        if ($rest > 0) {
            $text .= ' ' . self::numeral($rest, 'минута', 'минуты', 'минут');
        }

        return $text;
    }

    private static function numeral(int $count, string $one, string $few, string $many): string
    {
        $rest = $count % 100;

        if ($rest >= 10 && $rest < 20) {
            return self::words($count, $many);
        }

        return match ($rest % 10) {
            1 => self::words($count, $one),
            2, 3, 4 => self::words($count, $few),
            default => self::words($count, $many),
        };
    }

    /**
     * Число со словом: «5 часов». Промежуток между ними неразрывный (решение 111), а между
     * часами и минутами — обычный, поэтому переносимый промежуток у значения один, и стоит он
     * посередине. Правило записано здесь заново, а не взято из Format::minutes: проверка,
     * зовущая Format, повторила бы его ответ и осталась бы зелёной при ошибке в нём.
     */
    private static function words(int $count, string $word): string
    {
        return $count . self::NUMBER_WORD . $word;
    }

    private static function points(float $value): string
    {
        $rounded = round($value, self::PRECISION);
        $text = number_format($rounded, self::PRECISION, ',', '');

        // Ненулевой балл печатается со знаком, а у нуля на месте знака — неразрывный пробел
        // (решения 101 и 103): так писал v2 и так просил заказчик.
        if ($rounded === 0.0) {
            return self::SIGN_PLACE . $text;
        }

        // Минус приписывать нечего: он уже в самой записи number_format, и второй дал бы
        // «--3,250» — тот же урок, что и в Format::points (§12).
        return $rounded > 0.0 ? '+' . $text : $text;
    }

    private static function payment(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return (int) $value . '₽';
    }

    private static function rate(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $number = (float) $value;

        return $number === floor($number)
            ? (string) (int) $number
            : rtrim(rtrim(number_format($number, 2, ',', ''), '0'), ',');
    }

    // ─── Служебное ───────────────────────────────────────────────────────────────

    /**
     * Данные экрана дня на выдуманных строках. Диапазон, который экран запросил у календаря,
     * запоминается в $range: иначе потерянные клетки соседних месяцев прошли бы незамеченными.
     *
     * @param list<array<string, mixed>>                                              $rows
     * @param array<string, mixed>|null                                               $dayRow
     * @param array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}> $facts
     * @param bool                                                                    $canEdit показывается ли ссылка на правку (право «Изменение»)
     * @param array{0: string, 1: string}|null                                        $range
     *
     * @return array<string, mixed>
     */
    private static function screen(
        array $rows,
        string $date,
        ?array $dayRow = null,
        array $facts = [],
        ?string $month = null,
        ?string $firstDate = null,
        string $today = self::TODAY,
        int $weekFirstDay = self::WEEK_FIRST_DAY,
        bool $canEdit = false,
        ?array &$range = null
    ): array {
        return DayController::screenData(
            self::group(),
            $date,
            $today,
            $month,
            $dayRow,
            $rows,
            ['ПерваяДата' => $firstDate, 'ПоследняяДата' => null],
            self::factsCallback($facts, $range),
            self::NO_DATA_DAYS,
            $weekFirstDay,
            self::PRECISION,
            self::COLOR_LIMIT,
            $canEdit
        );
    }

    /**
     * Факты календаря как функция: экран запрашивает диапазон, проверка отдаёт заготовленное
     * и запоминает, что именно у неё спросили.
     *
     * @param array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}> $facts
     * @param array{0: string, 1: string}|null                                        $range
     *
     * @return callable(string, string): array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}>
     */
    private static function factsCallback(array $facts, ?array &$range): callable
    {
        return static function (string $from, string $to) use ($facts, &$range) {
            $range = [$from, $to];

            return $facts;
        };
    }

    /**
     * Факты календаря в бою читает DayRepository: экран получает их тем же путём, что и на сайте.
     *
     * @return callable(string, string): array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}>
     */
    private static function repositoryFacts(DayRepository $days, string $instrument): callable
    {
        return static fn (string $from, string $to) => $days->calendar($instrument, $from, $to);
    }

    /**
     * Диапазон показанной сетки — по самим клеткам: проверка не должна доверять MonthGrid,
     * который эту сетку построил.
     *
     * @param list<array<string, mixed>> $cells
     *
     * @return array{0: string, 1: string}
     */
    private static function rangeOf(array $cells): array
    {
        $from = '';
        $to = '';

        foreach ($cells as $cell) {
            $date = (string) $cell['Дата'];

            if ($from === '' || $date < $from) {
                $from = $date;
            }
            if ($to === '' || $date > $to) {
                $to = $date;
            }
        }

        return [$from, $to];
    }

    /**
     * Шаблоны зовут e(), url() и asset(): их подключает точка входа, а прогон проверок в неё
     * не заходит — поэтому помощники подключаются здесь.
     */
    private static function view(): View
    {
        require_once dirname(__DIR__, 2) . '/src/Support/View/helpers.php';

        return new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);
    }

    /**
     * Разметка дня: календарь собирается отдельным шаблоном — как в контроллере.
     *
     * @param array<string, mixed> $data
     */
    private static function render(View $view, array $data): string
    {
        $data['calendarHtml'] = $view->renderPartial('day/calendar.php', $data);

        return $view->renderPartial('day/show.php', $data);
    }

    /** Пробелы вокруг клеток в разметке не значат ничего: перед сверкой они сводятся к одному. */
    private static function flatten(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $html));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, string>>
     */
    private static function table(array $data): array
    {
        /** @var list<array<string, string>> $rows */
        $rows = $data['rows'];

        return $rows;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function cells(array $data): array
    {
        /** @var list<array<string, mixed>> $cells */
        $cells = $data['calendar'];

        return $cells;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function cell(array $data, string $date): array
    {
        foreach (self::cells($data) as $cell) {
            if ((string) $cell['Дата'] === $date) {
                return $cell;
            }
        }

        throw new \RuntimeException('В календаре нет клетки: ' . $date);
    }

    /**
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}
     */
    private static function group(): array
    {
        return [
            'Инструмент' => 'test_group',
            'Instrument' => 'test_group',
            'Ирм' => 'Икс',
            'НормаОплаты' => null,
        ];
    }

    /**
     * Четыре строки — четыре ветви показа: считанная, вне учёта, статус не «ОК» и оба признака
     * сразу.
     *
     * @return list<array<string, mixed>>
     */
    private static function sampleRows(): array
    {
        return [
            ['Фамилия' => 'Иванов', 'Имя' => 'Пётр', 'Учёт' => 1, 'Статус' => 'ОК', 'Время' => 300, 'Оплата' => 5000, 'НеоплаченноеВремя' => 127, 'Баллы' => 1.0625],
            ['Фамилия' => 'Петров', 'Имя' => 'Илья', 'Учёт' => 0, 'Статус' => 'ОК', 'Время' => 60, 'Оплата' => 1000, 'НеоплаченноеВремя' => 0, 'Баллы' => 0.5],
            ['Фамилия' => 'Сидоров', 'Имя' => 'Анна', 'Учёт' => 1, 'Статус' => 'Б', 'Время' => 0, 'Оплата' => 0, 'НеоплаченноеВремя' => 0, 'Баллы' => 0.0],
            ['Фамилия' => 'Кузнецов', 'Имя' => 'Лев', 'Учёт' => 0, 'Статус' => 'О', 'Время' => 30, 'Оплата' => 0, 'НеоплаченноеВремя' => 0, 'Баллы' => 0.0],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function sampleDayRow(): array
    {
        return [
            'НормаОплаты' => 1000,
            'Комментарий' => 'платили всем',
            'ФамилияРедактора' => 'Правкин',
            'ИмяРедактора' => 'Олег',
            'МоментИзменения' => '2026-12-08 21:15:00',
        ];
    }

    /**
     * Факты декабря 2026: день показанной даты, оплаченный день без работы, рабочий без нормы
     * и «данных нет».
     *
     * День показанной даты согласован со строкой дня (sampleDayRow): в базе норма оплаты клетки
     * и норма строки дня — одна и та же запись, и календарь с экраном дня расходятся только
     * в выдуманных данных. Проверка в базе это как раз и сверяет (checkDay).
     *
     * @return array<string, array{Дата: string, НормаОплаты: float|null, Строк: int}>
     */
    private static function sampleFacts(): array
    {
        return [
            '2026-12-03' => ['Дата' => '2026-12-03', 'НормаОплаты' => 1000.0, 'Строк' => 0],
            '2026-12-06' => ['Дата' => '2026-12-06', 'НормаОплаты' => null, 'Строк' => 0],
            '2026-12-07' => ['Дата' => '2026-12-07', 'НормаОплаты' => 1000.0, 'Строк' => 3],
            '2026-12-08' => ['Дата' => '2026-12-08', 'НормаОплаты' => 1000.0, 'Строк' => 4],
            '2026-12-09' => ['Дата' => '2026-12-09', 'НормаОплаты' => null, 'Строк' => 2],
        ];
    }
}
