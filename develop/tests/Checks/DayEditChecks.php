<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Day\DayInput;
use App\Domain\Day\EditWindow;
use App\Http\Controller\DayController;
use App\Infrastructure\Database\DayRepository;
use App\Infrastructure\Database\MusicianRepository;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use InvalidArgumentException;
use Pdo;
use Throwable;

/**
 * Проверки формы правки дня: шаг 6 плана (sql-layer/11), записка §4 и §7.
 *
 * Проверяется не запрос, а показ: каким форма выходит из тех же данных, что отдал репозиторий.
 * Это место, где ошибку видно заказчику: часы и минуты, разложенные не так; оплата, пересчитанная
 * с нормы вместо сырой; пропавший музыкант в пустом дне; слово о дне вне окна, не напечатанное.
 *
 * Правила показа записаны здесь ЗАНОВО — своим счётом и своими словами: сколько дней в окне
 * правки, с какого дня слово, какими часами и минутами вводится время, что при 24 часах минут
 * быть не может. Проверка, которая зовёт EditWindow и DayInput, повторила бы их ответ и осталась
 * бы зелёной при любой ошибке в них; проверка, которая повторяет правило, ломается вместе с ним.
 *
 * Часть случаев — на выдуманных строках: некруглые минуты (22:23) в копии могут и не встретиться,
 * а окно правки и вовсе не зависит от базы. Вторая часть — на настоящем дне копии, выбранном
 * по данным (решение 32): день с нормой оплаты и со строками занятости.
 *
 * Разметка проверяется настоящим View: шаблоны рендерятся в строку, и в ней ищутся поля. Это
 * ловит то, чего не видно в данных, — потерянный столбец, невыключенное экранирование, ссылку
 * на правку, которой нет на экране дня.
 *
 * Без базы выдуманные случаи и разметка выполняются, а случай на копии честно помечается
 * пропущенным: страница /_tests должна открываться и там, где копии нет.
 */
final class DayEditChecks
{
    /** «Сегодня» для выдуманных случаев: окно правки — сегодня и четыре предыдущих. */
    private const TODAY = '2026-12-10';

    /** Слово о дне вне окна — записано здесь заново, а не взято из EditWindow. */
    private const EXPIRED_WORDS = 'Этот день давно прошёл!';

    /** Минуты, которые форма предлагает по шагу 5. */
    private const MINUTES = [0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55];

    /**
     * Шаг минут — из настройки input.minute_step (§16), здесь он задан числом: проверка чистая.
     */
    private const MINUTE_STEP = 5;

    /**
     * Длина окна правки — из настройки input.edit_window_days (§16): сегодня и четыре предыдущих.
     */
    private const EDIT_WINDOW_DAYS = 5;

    /** Защитная отметка формы — в проверках она подставлена, а не взята из сессии. */
    private const CSRF = 'отметка-из-сессии';

    public static function run(CheckRunner $runner, ?Pdo $pdo): void
    {
        self::window($runner);
        self::input($runner);

        // Форма и разметка ищутся по данным: если данные собраны неверно, нужного поля просто нет.
        // Это одна ошибка, а не обвал всего прогона, поэтому случай ловится и печатается.
        try {
            self::form($runner);
            self::markup($runner);
            self::dayLink($runner);
        } catch (Throwable $e) {
            $runner->fail('Форма правки: разметка', 'форма не собрана: ' . $e->getMessage());
        }

        if ($pdo === null) {
            $runner->skip('Форма правки: день из базы', 'нет соединения с базой');

            return;
        }

        try {
            self::dayFromBase($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Форма правки: день из базы', 'день из базы не прочитан: ' . $e->getMessage());
        }
    }

    private static function window(CheckRunner $runner): void
    {
        $runner->group('Форма правки: окно правки');

        $runner->assertSame(
            false,
            EditWindow::expired('2026-12-10', self::TODAY, self::EDIT_WINDOW_DAYS),
            'сегодня — в окне'
        );
        $runner->assertSame(
            false,
            EditWindow::expired('2026-12-06', self::TODAY, self::EDIT_WINDOW_DAYS),
            'четыре дня назад — в окне'
        );
        $runner->assertSame(
            true,
            EditWindow::expired('2026-12-05', self::TODAY, self::EDIT_WINDOW_DAYS),
            'пять дней назад — прошёл'
        );
        $runner->assertSame(
            '2026-12-06',
            EditWindow::firstEditable(self::TODAY, self::EDIT_WINDOW_DAYS),
            'первый день окна'
        );
        $runner->assertSame(
            self::EXPIRED_WORDS,
            EditWindow::warning('2026-12-05', self::TODAY, self::EDIT_WINDOW_DAYS),
            'слово о дне вне окна'
        );
        $runner->assertSame(
            null,
            EditWindow::warning('2026-12-10', self::TODAY, self::EDIT_WINDOW_DAYS),
            'день в окне — слова нет'
        );
    }

    private static function input(CheckRunner $runner): void
    {
        $runner->group('Форма правки: ввод времени');

        $runner->assertSame(range(0, 24), DayInput::hours(), 'часы 0..24');
        $runner->assertSame(
            self::MINUTES,
            DayInput::minutes(self::MINUTE_STEP),
            'минуты шагом 5'
        );
        $runner->assertSame(
            [0],
            DayInput::minutesFor(24, self::MINUTE_STEP),
            'при 24 часах — только ноль'
        );
        $runner->assertSame(
            self::MINUTES,
            DayInput::minutesFor(0, self::MINUTE_STEP),
            'при 0 часов — все минуты'
        );
        $runner->assertSame(
            1345,
            DayInput::time(22, 25, self::MINUTE_STEP),
            '22 ч 25 мин — 1345 минут'
        );
        $runner->assertSame(
            1440,
            DayInput::time(24, 0, self::MINUTE_STEP),
            '24 ч — 1440 минут'
        );
        $runner->assertSame(22, DayInput::hoursOf(1345), 'часы из минут');
        $runner->assertSame(25, DayInput::minutesOf(1345), 'минуты из минут');
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn () => DayInput::time(24, 30, self::MINUTE_STEP),
            '24 ч 30 мин — ошибка'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn () => DayInput::time(0, 7, self::MINUTE_STEP),
            'минуты не шагом 5 — ошибка'
        );

        // Проверка «принимается или нет» — то, чем читается присланное из формы: она отвечает
        // словом «да» или «нет» и ничего не бросает, в отличие от перевода времени в минуты.
        $runner->assertTrue(
            DayInput::isValidMinutes(35, 7, self::MINUTE_STEP),
            '7 ч 35 мин принимается'
        );
        $runner->assertTrue(
            !DayInput::isValidMinutes(5, 24, self::MINUTE_STEP),
            '24 ч 5 мин не принимается'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn () => DayInput::time(-1, 0, self::MINUTE_STEP),
            'отрицательные часы — ошибка'
        );
    }

    private static function form(CheckRunner $runner): void
    {
        $runner->group('Форма правки: данные формы');

        $group = ['Инструмент' => 'скрипки', 'Instrument' => 'skripki', 'Ирм' => 'скрипок', 'НормаОплаты' => 1000.0];

        // Строки дня на правку — те же, что отдаёт DayRepository::dayForEdit: оплата сырая.
        $rows = [
            ['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Учёт' => 1, 'Статус' => 'ОК', 'Время' => 1345, 'Оплата' => '5000'],
            ['Фамилия' => 'Петров', 'Имя' => 'Пётр', 'Учёт' => 0, 'Статус' => 'ОК', 'Время' => 0, 'Оплата' => null],
            ['Фамилия' => 'Сидоров', 'Имя' => 'Сидор', 'Учёт' => 1, 'Статус' => 'ОК', 'Время' => 1343, 'Оплата' => '4000'],
        ];

        $statuses = ['ОК', 'На больничном', 'В отпуске'];
        $data = DayController::editData(
            $group,
            '2026-12-08',
            self::TODAY,
            ['НормаОплаты' => 1000.0, 'Комментарий' => 'тест'],
            $rows,
            [],
            $statuses,
            self::MINUTE_STEP,
            self::EDIT_WINDOW_DAYS
        );
        $form = self::rows($data);

        $runner->assertSame(3, count($form), 'строки дня — как в базе');
        $runner->assertSame(22, $form[0]['Часы'], 'часы из времени строки');
        $runner->assertSame(25, $form[0]['Минуты'], 'минуты из времени строки');
        $runner->assertSame('5000', $form[0]['Оплата'], 'оплата — сырая, без пересчёта с нормы');
        $runner->assertSame('', $form[1]['Оплата'], 'оплаты нет — поле пустое');
        $runner->assertTrue(
            in_array(23, self::list($form[2]['МинутыВарианты']), true),
            'некруглые минуты из базы — в списке, а не округлены молча'
        );
        $runner->assertSame('ignore', $form[1]['Класс'], 'строка без учёта помечена, как в v2');
        $runner->assertSame('1000', $data['norm'], 'норма дня — числом поля');
        $runner->assertSame('тест', $data['comment'], 'комментарий дня');
        $runner->assertSame($statuses, $data['statuses'], 'статусы — из таблицы «Статусы»');
        $runner->assertSame(null, $data['warning'], 'день в окне — слова нет');

        // Пустой день: форма берёт всех музыкантов группы, которые считаются в среднем.
        $musicians = [
            ['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Статус' => 'ОК', 'Учёт' => 1],
            ['Фамилия' => 'Петров', 'Имя' => 'Пётр', 'Статус' => 'В отпуске', 'Учёт' => 0],
        ];
        $empty = DayController::editData(
            $group,
            '2026-12-09',
            self::TODAY,
            null,
            [],
            $musicians,
            $statuses,
            self::MINUTE_STEP,
            self::EDIT_WINDOW_DAYS
        );
        $emptyForm = self::rows($empty);

        $runner->assertSame(1, count($emptyForm), 'пустой день — только считаемые в среднем');
        $runner->assertSame('Иванов', $emptyForm[0]['Фамилия'], 'музыкант — из карточки');
        $runner->assertSame('ОК', $emptyForm[0]['Статус'], 'статус — из карточки');
        $runner->assertSame(0, $emptyForm[0]['Часы'], 'времени нет — ноль часов');
        $runner->assertSame('', $emptyForm[0]['Оплата'], 'оплаты нет — поле пустое');
        $runner->assertSame('', $empty['norm'], 'нормы нет — поле пустое');
        $runner->assertSame('', $empty['comment'], 'комментария нет — поле пустое');

        // День вне окна: форма работает всё равно, но над ней стоит слово.
        $expired = DayController::editData(
            $group,
            '2026-12-01',
            self::TODAY,
            null,
            [],
            $musicians,
            $statuses,
            self::MINUTE_STEP,
            self::EDIT_WINDOW_DAYS
        );
        $runner->assertSame(self::EXPIRED_WORDS, $expired['warning'], 'день вне окна — слово над формой');
    }

    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Форма правки: разметка');

        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);
        $html = $view->renderPartial('day/edit.php', [
            'title' => 'Правка работы группы скрипок',
            'dayUrl' => '/day/skripki/2026-12-08',
            'warning' => self::EXPIRED_WORDS,
            'rows' => [
                [
                    'Фамилия' => 'Иванов',
                    'Имя' => 'Иван',
                    'Статус' => 'ОК',
                    'Часы' => 22,
                    'Минуты' => 25,
                    'ЧасыВарианты' => range(0, 24),
                    'МинутыВарианты' => self::MINUTES,
                    'Оплата' => '5000',
                    'Класс' => '',
                ],
            ],
            'statuses' => ['ОК', 'В отпуске'],
            'norm' => '1000',
            'comment' => 'тест',
            'csrf' => self::CSRF,
        ]);

        $runner->assertTrue(str_contains($html, 'data-day-row'), 'строка формы помечена для скрипта');
        $runner->assertTrue(str_contains($html, '<select name="r0_Часы" data-field="Часы">'), 'часы — списком');
        $runner->assertTrue(str_contains($html, '<option value="22" selected'), 'выбранные часы стоят явно');
        $runner->assertTrue(str_contains($html, '<select name="r0_Статус" data-field="Статус">'), 'статус — списком');
        $runner->assertTrue(str_contains($html, 'value="5000"'), 'сырая оплата — в поле');
        $runner->assertTrue(str_contains($html, 'value="1000"'), 'норма — в поле');
        $runner->assertTrue(str_contains($html, 'class="error"'), 'слово о дне вне окна — предупреждением');
        $runner->assertTrue(str_contains($html, 'href="/day/skripki/2026-12-08"'), 'возврат к дню — ссылкой');

        // Запись дня уходит на адрес дня, а не на адрес страницы правки: правка — это чтение (§5).
        $runner->assertTrue(
            str_contains($html, '<form method="post" action="/day/skripki/2026-12-08">'),
            'форма отправляет запрос на адрес дня'
        );
        $runner->assertTrue(
            str_contains($html, '<input name="_csrf" type="hidden" value="' . self::CSRF . '">'),
            'защитная отметка — скрытым полем'
        );
        $runner->assertTrue(
            str_contains($html, '<input name="r0_Фамилия" type="hidden" value="Иванов">'),
            'фамилия — скрытым полем строки'
        );
        $runner->assertTrue(
            str_contains($html, '<input name="r0_Имя" type="hidden" value="Иван">'),
            'имя — скрытым полем строки'
        );
        $runner->assertTrue(
            str_contains($html, '<input name="r0_Оплата" type="number"'),
            'оплата строки — полем с именем строки'
        );
        $runner->assertTrue(str_contains($html, '<input name="norm"'), 'норма дня — полем с именем дня');
        $runner->assertTrue(str_contains($html, '<textarea name="comment"'), 'комментарий — полем с именем дня');
        $runner->assertTrue(
            str_contains($html, '<button type="submit">Сохранить в базе данных</button>'),
            'кнопка записи — словами v2'
        );

        // Строки после неудачного сохранения: те же поля плюс слова о находках над таблицей.
        // Ни одного поля с чужим номером строки — номера идут подряд, с нуля (так их ждёт DaySave).
        $again = $view->renderPartial('day/edit.php', [
            'title' => 'Правка работы группы скрипок',
            'dayUrl' => '/day/skripki/2026-12-08',
            'warning' => null,
            'rows' => [
                [
                    'Фамилия' => 'Иванов',
                    'Имя' => 'Иван',
                    'Статус' => 'ОК',
                    'Часы' => 24,
                    'Минуты' => 0,
                    'ЧасыВарианты' => range(0, 24),
                    'МинутыВарианты' => [0],
                    'Оплата' => 'не рубль',
                    'Класс' => '',
                ],
            ],
            'statuses' => ['ОК'],
            'norm' => '',
            'comment' => 'без ошибок не бывает',
            'csrf' => self::CSRF,
            'errors' => ['Строка формы r0: оплата — целое число от 0 до 99999 рублей.'],
        ]);

        $runner->assertTrue(
            str_contains($again, 'name="r0_Оплата"'),
            'после неудачного сохранения строка остаётся на месте'
        );
        $runner->assertTrue(
            str_contains($again, 'value="не рубль"'),
            'в поле — набранное, а не подставленный ноль'
        );
        $runner->assertTrue(
            str_contains($again, '<p class="error">День не сохранён: в форме есть ошибки.</p>'),
            'перед словами о находках — слово о том, что день не сохранён'
        );
        $runner->assertTrue(
            str_contains($again, 'оплата — целое число от 0 до 99999 рублей.'),
            'слово о находке — на странице'
        );
        $runner->assertSame(
            false,
            str_contains($html, 'День не сохранён'),
            'без находок слова о них нет'
        );
    }

    private static function dayLink(CheckRunner $runner): void
    {
        $runner->group('Форма правки: ссылка с экрана дня');

        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);
        $html = $view->renderPartial('day/show.php', [
            'title' => 'Работа группы скрипок',
            'date' => '2026-12-08',
            'editUrl' => '/day/skripki/2026-12-08/edit',
            'stateWord' => null,
            'wordClass' => null,
            'norm' => null,
            'paid' => false,
            'comment' => '',
            'editor' => '',
            'rows' => [],
            'calendarHtml' => '',
        ]);

        $runner->assertTrue(
            str_contains($html, 'href="/day/skripki/2026-12-08/edit"'),
            'ссылка на правку — на экране дня'
        );
    }

    private static function dayFromBase(CheckRunner $runner, Pdo $pdo): void
    {
        $runner->group('Форма правки: день из базы');

        // День выбран по данным (решение 32): норма оплаты есть, строки занятости есть.
        $statement = $pdo->prepare(
            'SELECT d.Дата AS Дата, d.Инструмент AS Инструмент FROM Дни d'
            . ' JOIN Занятость z ON z.Дата = d.Дата AND z.Инструмент = d.Инструмент'
            . ' WHERE d.НормаОплаты > 0'
            . ' GROUP BY d.Инструмент, d.Дата ORDER BY d.Дата DESC LIMIT 1'
        );
        $statement->execute();

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        if ($row === false) {
            $runner->skip('Форма правки: день из базы', 'дня с нормой и строками в базе нет');

            return;
        }

        $date = (string) $row['Дата'];
        $instrument = (string) $row['Инструмент'];
        $days = new DayRepository($pdo);
        $musicians = new MusicianRepository($pdo);

        // Ключи группы здесь — только те, что читает форма; норма дня берётся из «Дни».
        $group = ['Инструмент' => $instrument, 'Instrument' => $instrument, 'Ирм' => $instrument, 'НормаОплаты' => null];
        $rows = $days->dayForEdit($instrument, $date);

        $data = DayController::editData(
            $group,
            $date,
            self::TODAY,
            $days->dayRow($instrument, $date),
            $rows,
            $musicians->all($instrument),
            $musicians->statuses(),
            self::MINUTE_STEP,
            self::EDIT_WINDOW_DAYS
        );
        $form = self::rows($data);

        $runner->assertNotNull($data['title'], 'заголовок собран');
        $runner->assertSame(count($rows), count($form), 'строки формы — все строки дня');
        $runner->assertTrue(count($form) > 0, 'строки дня есть');
        $runner->assertTrue(count(self::list($data['statuses'])) > 0, 'статусы читаются из «Статусы»');
        $runner->assertTrue(count($musicians->all($instrument)) > 0, 'музыканты группы читаются');

        // Оплата на правке — сырая колонка базы, а не пересчёт с нормы: в этом и разница экранов.
        // Оплата в базе — целое число рублей, поэтому сравнение строкой честно.
        $raw = (int) ($rows[0]['Оплата'] ?? 0);
        $runner->assertSame((string) $raw, $form[0]['Оплата'], 'оплата на правке — сырая из базы');
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(array $data): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $data['rows'];

        return $rows;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        /** @var list<mixed> $list */
        $list = $value;

        return $list;
    }
}