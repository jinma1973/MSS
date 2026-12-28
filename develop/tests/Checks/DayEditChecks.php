<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Day\DayInput;
use App\Domain\Day\DaySave;
use App\Domain\Day\EditWindow;
use App\Http\Controller\DayController;
use App\Infrastructure\Database\DayRepository;
use App\Infrastructure\Database\MusicianRepository;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use InvalidArgumentException;
use Pdo;
use RuntimeException;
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
 * Разметка формы и её скрипт сверяются ещё и друг с другом — по тексту обоих файлов: имя
 * таблицы, имена полей, слова нижней строки, слово статуса живут сразу в двух местах и без такой
 * сверки расходятся молча (журнал 109). Заодно проверяется, что скрипт ASCII-только
 * (architecture/01) и что имена классов, которые он вешает на строки, есть в оформлении.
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

    /**
     * Предел денег — из настройки input.money_limit (§16, решение 122): здесь он задан числом,
     * как и умолчание настройки, — проверка чистая. Что число доходит до формы из настроек,
     * видно по разметке: поле получает его из данных, а не печатает у себя (§16).
     */
    private const MONEY_LIMIT = 10000;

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
            self::norm($runner);
            self::markup($runner);
            self::dayLink($runner);
        } catch (Throwable $e) {
            $runner->fail('Форма правки: разметка', 'форма не собрана: ' . $e->getMessage());
        }

        // Разметка и скрипт живут в двух файлах и сверяются друг с другом отдельно: форма может
        // собраться и остаться исправной, а скрипт при этом будет искать другое имя.
        try {
            self::scriptPair($runner);
        } catch (Throwable $e) {
            $runner->fail('Форма правки: разметка и скрипт', 'файлы не прочитаны: ' . $e->getMessage());
        }

        // Значение и его размерность держатся правилом в оформлении, а имя класса живёт в трёх
        // файлах: форма правки, «Музыканты группы» и main.css. Врозь они расходятся молча.
        try {
            self::money($runner);
        } catch (Throwable $e) {
            $runner->fail('Форма правки: значение и размерность', 'файлы не прочитаны: ' . $e->getMessage());
        }

        // Первый пункт нижней строки — имя списка, а не первое его значение: слово стоит
        // в разметке, а унесённый копией выбор снимается в скрипте (решение 117).
        try {
            self::bottomRow($runner);
        } catch (Throwable $e) {
            $runner->fail('Форма правки: нижняя строка', 'файлы не прочитаны: ' . $e->getMessage());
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
        // Последняя строка — случай, который заказчик увидел 21.12.2026: в базе у неё ноль
        // (столько пишется всякому, кому не платили), а поле формы обязано открыться пустым.
        $rows = [
            ['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Учёт' => 1, 'Статус' => 'ОК', 'Время' => 1345, 'Оплата' => '5000'],
            ['Фамилия' => 'Петров', 'Имя' => 'Пётр', 'Учёт' => 0, 'Статус' => 'ОК', 'Время' => 0, 'Оплата' => null],
            ['Фамилия' => 'Сидоров', 'Имя' => 'Сидор', 'Учёт' => 1, 'Статус' => 'ОК', 'Время' => 1343, 'Оплата' => '4000'],
            ['Фамилия' => 'Кузнецов', 'Имя' => 'Лев', 'Учёт' => 1, 'Статус' => 'ОК', 'Время' => 615, 'Оплата' => 0],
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
            self::EDIT_WINDOW_DAYS,
            self::MONEY_LIMIT
        );
        $form = self::rows($data);

        $runner->assertSame(4, count($form), 'строки дня — как в базе');
        $runner->assertSame(22, $form[0]['Часы'], 'часы из времени строки');
        $runner->assertSame(25, $form[0]['Минуты'], 'минуты из времени строки');
        $runner->assertSame('5000', $form[0]['Оплата'], 'оплата — сырая, без пересчёта с нормы');
        $runner->assertSame('', $form[1]['Оплата'], 'оплаты нет — поле пустое');
        // Ноль в базе — тот же случай, что пустое: на форме «ноль рублей» и «оплаты нет»
        // неразличимы, и v2 гасила ноль прямо перед печатью (решение 120).
        $runner->assertSame('', $form[3]['Оплата'], 'ноль в базе — поле пустое, как в v2');
        $runner->assertTrue(
            in_array(23, self::list($form[2]['МинутыВарианты']), true),
            'некруглые минуты из базы — в списке, а не округлены молча'
        );
        $runner->assertSame('ignore', $form[1]['Класс'], 'строка без учёта помечена, как в v2');
        $runner->assertSame('1000', $data['norm'], 'норма дня — числом поля');
        $runner->assertSame('тест', $data['comment'], 'комментарий дня');
        $runner->assertSame($statuses, $data['statuses'], 'статусы — из таблицы «Статусы»');
        // Предел денег приходит из настроек тем же путём, что шаг минут: разметка его не выдумывает.
        $runner->assertSame(self::MONEY_LIMIT, $data['moneyLimit'], 'предел денег — числом из настроек');
        // Признак «деньги показывать» — из данных, а не из разметки: у дня с нормой и оплатой
        // столбец оплаты и поле нормы на месте (решение 123).
        $runner->assertSame(true, $data['showMoney'], 'у дня с нормой и оплатой деньги на месте');

        // Заголовок — словами v2 (edit_day.php): тот же, что на экране дня, и рядом слово
        // «отменить», а не «Правка работы группы». Слова записаны здесь заново, а не собраны
        // CalendarNames: проверка, которая зовёт тот же класс, что и страница, повторила бы его
        // ответ и осталась бы зелёной при любой ошибке в нём.
        $runner->assertSame(
            'Работа группы скрипок во вторник, 8 декабря 2026 г.',
            $data['title'],
            'заголовок формы — словами v2, как на экране дня'
        );
        $runner->assertSame(
            'Работа группы скрипок 8 декабря 2026 г. (редактирование)',
            $data['docTitle'],
            'имя окна — словами v2, с припиской'
        );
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
            self::EDIT_WINDOW_DAYS,
            self::MONEY_LIMIT
        );
        $emptyForm = self::rows($empty);

        $runner->assertSame(1, count($emptyForm), 'пустой день — только считаемые в среднем');
        $runner->assertSame('Иванов', $emptyForm[0]['Фамилия'], 'музыкант — из карточки');
        $runner->assertSame('ОК', $emptyForm[0]['Статус'], 'статус — из карточки');
        $runner->assertSame(0, $emptyForm[0]['Часы'], 'времени нет — ноль часов');
        $runner->assertSame('', $emptyForm[0]['Оплата'], 'оплаты нет — поле пустое');
        // Своей нормы у дня нет, и поле открывается нормой группы (решение 123): человек видит,
        // по чему день будет посчитан, и не набирает норму заново. У группы с нормой деньги
        // на месте и в пустом дне: норма есть — есть и по чему считать.
        $runner->assertSame('1000', $empty['norm'], 'своей нормы нет — поле открывается нормой группы');
        $runner->assertSame(true, $empty['showMoney'], 'у группы с нормой деньги на месте и в пустом дне');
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
            self::EDIT_WINDOW_DAYS,
            self::MONEY_LIMIT
        );
        $runner->assertSame(self::EXPIRED_WORDS, $expired['warning'], 'день вне окна — слово над формой');
    }

    /**
     * Норма дня и колонка оплаты — правила решений 121 и 123 (шаг 2 плана, sql-layer/11).
     *
     * Правила записаны здесь заново, а не выведены из данных: своя норма сильнее групповой,
     * подстановка бывает только там, где своей нормы нет, ноль в любой из двух колонок — не норма,
     * и деньги скрываются только там, где ни у группы, ни у дня ничего нет.
     *
     * Внизу те же данные отдаются счёту записи (`DayController::moneyShown`): и чтение, и запись
     * обязаны считать деньги одним правилом — иначе форма без колонки оплаты не сохранится.
     *
     * Строки дня и строка дня здесь выдуманы: в копии может не найтись ни группы без нормы, ни дня
     * с нулём в норме, а правило от этого не меняется (решение 70 — такие случаи только читаются).
     */
    private static function norm(CheckRunner $runner): void
    {
        $runner->group('Форма правки: норма дня и колонка оплаты');

        $statuses = ['ОК', 'В отпуске'];
        $musicians = [['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Статус' => 'ОК', 'Учёт' => 1]];

        // Строки дня: одна с оплатой и одна без — оплата считается по строкам, а не по норме.
        $paid = [['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Учёт' => 1, 'Статус' => 'ОК', 'Время' => 600, 'Оплата' => '5000']];
        $free = [['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Учёт' => 1, 'Статус' => 'ОК', 'Время' => 600, 'Оплата' => 0]];

        $withNorm = ['Инструмент' => 'скрипки', 'Instrument' => 'skripki', 'Ирм' => 'скрипок', 'НормаОплаты' => 1000.0];
        $noNorm = ['Инструмент' => 'скрипки', 'Instrument' => 'skripki', 'Ирм' => 'скрипок', 'НормаОплаты' => null];
        $day = static fn (?float $norm): array => ['НормаОплаты' => $norm, 'Комментарий' => ''];

        // Своей нормы у дня нет — поле открывается нормой группы.
        $substituted = self::edit($withNorm, null, [], $musicians, $statuses);
        $runner->assertSame('1000', $substituted['norm'], 'своей нормы нет — поле открывается нормой группы');

        // Своя норма дня сильнее групповой и ничем не заменяется.
        $own = self::edit($withNorm, $day(1500.0), $free, $musicians, $statuses);
        $runner->assertSame('1500', $own['norm'], 'своя норма дня — как есть, групповая её не заменяет');

        // Ноль в базе — не норма (решение 121): он читается как «нормы нет», и поле открывается
        // нормой группы.
        $zero = self::edit($withNorm, $day(0.0), $free, $musicians, $statuses);
        $runner->assertSame('1000', $zero['norm'], 'ноль в базе — не норма: поле открывается нормой группы');

        // Группа без нормы и день без денег: ни колонки оплаты, ни поля нормы (решение 123).
        $hidden = self::edit($noNorm, null, [], $musicians, $statuses);
        $runner->assertSame(false, $hidden['showMoney'], 'группа без нормы и день без денег — деньги скрыты');
        $runner->assertSame('', $hidden['norm'], 'подставлять нечего — поле пустое');

        // Ноль в оплате — не оплата: строки с нулём денег не показывают (§13, п. 5).
        $zeroPaid = self::edit($noNorm, $day(null), $free, $musicians, $statuses);
        $runner->assertSame(false, $zeroPaid['showMoney'], 'ноль в оплате — не оплата: деньги остаются скрытыми');

        // Группа без нормы, но за день кому-то заплатили: деньги на месте, а поле открывается пустым —
        // подставлять нечего, и такой день нельзя сохранить без нормы (решение 121). Ноль в колонке
        // нормы у такого дня читается так же, как NULL: нормы нет.
        $paidNoNorm = self::edit($noNorm, $day(null), $paid, $musicians, $statuses);
        $runner->assertSame(true, $paidNoNorm['showMoney'], 'у дня с оплатой деньги на месте и без нормы группы');
        $runner->assertSame('', $paidNoNorm['norm'], 'нормы группы нет — поле открывается пустым');
        $paidZeroNorm = self::edit($noNorm, $day(0.0), $paid, $musicians, $statuses);
        $runner->assertSame(true, $paidZeroNorm['showMoney'], 'ноль в норме дня не отменяет оплату: деньги на месте');
        $runner->assertSame('', $paidZeroNorm['norm'], 'ноль в норме дня — поле пустое: подставлять нечего');

        // Группа без нормы, но у дня своя норма: деньги на месте, и поле показывает её как есть.
        $ownNoNorm = self::edit($noNorm, $day(1500.0), $free, $musicians, $statuses);
        $runner->assertSame(true, $ownNoNorm['showMoney'], 'у дня со своей нормой деньги на месте и без нормы группы');
        $runner->assertSame('1500', $ownNoNorm['norm'], 'своя норма дня без нормы группы — как есть');

        // Тем же счётом решается и запись: `DayController::moneyShown` — то, что страница сохранения
        // берёт по строке дня и строкам дня из базы и отдаёт разбору формы (`DaySave::read`). Спрятанные
        // деньги значат, что полей оплаты и нормы в запросе не будет, и спрашивать их не с кого;
        // показанные — что поля напечатаны, и их пропажа будет находкой.
        $runner->assertSame(
            false,
            DayController::moneyShown($noNorm, null, []),
            'день без денег: и на записи поля оплаты не спрашивают'
        );
        $runner->assertSame(
            false,
            DayController::moneyShown($noNorm, $day(null), $free),
            'ноль в оплате — не оплата: и на записи деньги скрыты'
        );
        $runner->assertSame(
            true,
            DayController::moneyShown($noNorm, $day(null), $paid),
            'у дня с оплатой — деньги на месте и на записи'
        );
        $runner->assertSame(
            true,
            DayController::moneyShown($withNorm, null, []),
            'у группы с нормой деньги на месте и на записи'
        );
        // Признак записи и признак чтения — одно правило, а не два похожих: сверяются на тех же данных.
        $runner->assertSame(
            $hidden['showMoney'],
            DayController::moneyShown($noNorm, null, []),
            'спрятанные на чтении деньги спрятаны и на записи'
        );
        $runner->assertSame(
            $paidNoNorm['showMoney'],
            DayController::moneyShown($noNorm, $day(null), $paid),
            'показанные на чтении деньги показаны и на записи'
        );
    }

    /**
     * Сборка формы правки для случаев о норме: те же аргументы и в том же порядке, что у страницы.
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param array<string, mixed>|null $dayRow
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $musicians
     * @param list<string> $statuses
     *
     * @return array<string, mixed>
     */
    private static function edit(array $group, ?array $dayRow, array $rows, array $musicians, array $statuses): array
    {
        return DayController::editData(
            $group,
            '2026-12-08',
            self::TODAY,
            $dayRow,
            $rows,
            $musicians,
            $statuses,
            self::MINUTE_STEP,
            self::EDIT_WINDOW_DAYS,
            self::MONEY_LIMIT
        );
    }

    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Форма правки: разметка');

        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);
        $html = $view->renderPartial('day/edit.php', [
            'title' => 'Работа группы скрипок во вторник, 8 декабря 2026 г.',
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
            'moneyLimit' => self::MONEY_LIMIT,
            'showMoney' => true,
        ]);

        // Имя tbl и данные латиницей — то, по чему форму находит скрипт (assets/day-edit.js).
        $runner->assertTrue(
            str_contains($html, '<table id="tbl" class="musicians" data-ok-status="ОК"'),
            'таблица названа и несёт слово статуса «ОК»'
        );
        // Предел денег таблица несёт данными, а не числом в разметке: скрипт берёт его отсюда,
        // чтобы у копий полей нижней строки был тот же предел, что у строк формы (решение 122).
        $runner->assertTrue(
            str_contains($html, 'data-money-limit="' . self::MONEY_LIMIT . '"'),
            'предел денег — в данных формы, для скрипта'
        );
        $runner->assertTrue(str_contains($html, '<div class="table_scroll">'), 'таблица — в рамке прокрутки');
        $runner->assertTrue(
            str_contains($html, '<td colspan="2">Время работы</td>'),
            'часы и минуты — под одним заголовком, как в v2'
        );
        // Столбец оплаты у дня с деньгами на месте: без него не видно ни оплаты, ни того,
        // что день вообще оплачен (решение 123).
        $runner->assertTrue(str_contains($html, '<td>Оплата</td>'), 'у дня с деньгами столбец оплаты на месте');
        $runner->assertTrue(str_contains($html, 'data-day-row'), 'строка формы помечена для скрипта');
        $runner->assertTrue(str_contains($html, '<select name="r0_Статус" data-field="status">'), 'статус — списком');
        $runner->assertTrue(str_contains($html, '<select name="r0_Часы" data-field="hours">'), 'часы — списком');
        $runner->assertTrue(str_contains($html, '<select name="r0_Минуты" data-field="minutes">'), 'минуты — списком');

        // Слова в списках — v2: «22 часа», «ровно». Промежуток между числом и словом неразрывный
        // (решение 111), поэтому в разметке стоит знак U+00A0, а не ссылка &nbsp;.
        $runner->assertTrue(
            str_contains($html, '<option value="22" selected>22' . "\u{A0}" . 'часа</option>'),
            'выбранные часы стоят явно и словом'
        );
        $runner->assertTrue(
            str_contains($html, '<option value="0">ровно</option>'),
            'нулевые минуты — словом «ровно», как в v2'
        );
        $runner->assertTrue(
            str_contains($html, '<option value="5">5' . "\u{A0}" . 'минут</option>'),
            'минуты — словом'
        );
        $runner->assertTrue(str_contains($html, 'value="5000"'), 'сырая оплата — в поле');
        // Знак рубля держится запретом переноса в оформлении (решение 116): без него он уезжал
        // на вторую строку в каждой строке таблицы — места в клетке на телефоне не остаётся.
        $runner->assertTrue(
            str_contains($html, '<td class="money"><input name="r0_Оплата" type="number" min="0" max="' . self::MONEY_LIMIT . '" step="1" data-field="payment" value="5000">₽</td>'),
            'знак рубля — справа от значения, в клетке, которая запрещает перенос; предел — из настройки'
        );
        $runner->assertTrue(
            str_contains($html, '<span class="money"><input name="norm" type="number" min="0" max="' . self::MONEY_LIMIT . '" step="1" value="1000"> ₽/час</span>'),
            'размерность нормы — справа от значения, в неразрывной паре с полем; у предела и шага то же число'
        );
        $runner->assertTrue(
            str_contains($html, '<textarea name="comment" rows="5" cols="80">'),
            'размер поля комментария — как в v2'
        );
        $runner->assertTrue(str_contains($html, 'value="1000"'), 'норма — в поле');
        // Слово о дне вне окна — предупреждение, а не отказ: править день всё равно можно, и цвет
        // у него поэтому цвет всех предупреждений сайта (решение 130). Сверяется и класс, и слово:
        // класс без слова не сказал бы ничего, а слово без класса было бы неотличимо от отказа.
        $runner->assertTrue(
            str_contains($html, '<p class="warning">' . self::EXPIRED_WORDS . '</p>'),
            'слово о дне вне окна — предупреждение, и цвет у него общий со всеми предупреждениями сайта (решение 130)'
        );
        $runner->assertTrue(
            str_contains($html, '<span class="h">Работа группы скрипок во вторник, 8 декабря 2026 г.</span>'),
            'заголовок формы — тот же, что на экране дня, и напечатан целиком'
        );
        $runner->assertTrue(
            str_contains($html, '>отменить</a></p>'),
            'заголовок формы несёт слово «отменить», как в v2'
        );
        // Дорога на день — одна ссылка: «отменить» рядом с заголовком. Вторая, стоявшая над
        // формой словами «Вернуться к дню», вела туда же и убрана (решение 118). Проверяется
        // счёт ссылок, а не их наличие: случай «есть ссылка» остался бы зелёным и при двух.
        $runner->assertSame(
            1,
            substr_count($html, 'href="/day/skripki/2026-12-08"'),
            'дорога на день — одна ссылка'
        );
        $runner->assertSame(
            false,
            str_contains($html, 'Вернуться к дню'),
            'второй ссылки туда же над формой нет'
        );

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
            'title' => 'Работа группы скрипок во вторник, 8 декабря 2026 г.',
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
            'moneyLimit' => self::MONEY_LIMIT,
            'showMoney' => true,
            'errors' => ['Строка формы r0: оплата — целое число рублей от 0 и меньше ' . self::MONEY_LIMIT . '.'],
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
            str_contains($again, 'оплата — целое число рублей от 0 и меньше ' . self::MONEY_LIMIT . '.'),
            'слово о находке — на странице'
        );
        $runner->assertSame(
            false,
            str_contains($html, 'День не сохранён'),
            'без находок слова о них нет'
        );

        // Группа без нормы и день без денег: ни колонки оплаты, ни поля нормы (решение 123).
        // Случай отличается от $html одним признаком: строки и всё прочее на месте.
        $bare = $view->renderPartial('day/edit.php', [
            'title' => 'Работа группы скрипок во вторник, 8 декабря 2026 г.',
            'dayUrl' => '/day/skripki/2026-12-08',
            'warning' => null,
            'rows' => [
                [
                    'Фамилия' => 'Иванов',
                    'Имя' => 'Иван',
                    'Статус' => 'ОК',
                    'Часы' => 22,
                    'Минуты' => 25,
                    'ЧасыВарианты' => range(0, 24),
                    'МинутыВарианты' => self::MINUTES,
                    'Оплата' => '',
                    'Класс' => '',
                ],
            ],
            'statuses' => ['ОК', 'В отпуске'],
            'norm' => '',
            'comment' => 'тест',
            'csrf' => self::CSRF,
            'moneyLimit' => self::MONEY_LIMIT,
            'showMoney' => false,
        ]);

        $runner->assertSame(false, str_contains($bare, '<td>Оплата</td>'), 'без денег столбца оплаты нет');
        $runner->assertSame(false, str_contains($bare, 'data-field="payment"'), 'и поля оплаты в строках нет');
        $runner->assertSame(false, str_contains($bare, 'name="r0_Оплата"'), 'поля оплаты нет ни одним именем');
        $runner->assertSame(false, str_contains($bare, 'name="norm"'), 'и поля нормы нет');
        $runner->assertSame(false, str_contains($bare, 'Норма оплаты:'), 'и надписи к нему тоже нет');
        $runner->assertSame(false, str_contains($bare, '₽/час'), 'и размерности нормы нет');
        // Остальная форма от этого не меняется: время, статус, комментарий, кнопка и отметка — на месте.
        $runner->assertTrue(str_contains($bare, '<td colspan="2">Время работы</td>'), 'заголовок времени остаётся');
        $runner->assertTrue(str_contains($bare, '<select name="r0_Статус" data-field="status">'), 'статус остаётся');
        $runner->assertTrue(str_contains($bare, '<select name="r0_Часы" data-field="hours">'), 'часы остаются');
        $runner->assertTrue(
            str_contains($bare, '<textarea name="comment" rows="5" cols="80">'),
            'комментарий остаётся'
        );
        $runner->assertTrue(
            str_contains($bare, '<button type="submit">Сохранить в базе данных</button>'),
            'кнопка записи остаётся'
        );
        $runner->assertTrue(
            str_contains($bare, '<input name="_csrf" type="hidden" value="' . self::CSRF . '">'),
            'защитная отметка остаётся'
        );

        // Разметка и разбор — одна пара (решение 109): набор полей строки берётся из самой разметки
        // и им же проверяется запись. Форма без денег полей оплаты не печатает, и такой запрос обязан
        // сохраняться: иначе день у группы без нормы не сохранить вовсе — на этом и встал заказчик
        // живьём сразу после выкладки шага 2.
        $found = [];
        preg_match_all('/name="(r0_[^"]+)"/', $bare, $found);
        /** @var list<string> $names */
        $names = array_values(array_unique($found[1]));
        $runner->assertSame(5, count($names), 'в форме без денег у строки пять полей');
        $runner->assertSame(false, in_array('r0_Оплата', $names, true), 'оплаты среди них нет');

        // Значения берутся из той же разметки: скрытые поля — как есть, списки — выбранным словом.
        $value = static function (string $name) use ($bare): string {
            $match = [];
            if (preg_match('/<(?:input|textarea) name="' . $name . '"[^>]*value="([^"]*)"/', $bare, $match) === 1) {
                return $match[1] ?? '';
            }
            if (preg_match('/<select name="' . $name . '"[^>]*>.*?<option value="([^"]*)" selected/s', $bare, $match) === 1) {
                return $match[1] ?? '';
            }

            return '';
        };

        $post = ['norm' => '', 'comment' => ''];
        foreach ($names as $name) {
            $post[$name] = $value($name);
        }
        $runner->assertSame('Иванов', $post['r0_Фамилия'], 'фамилия взята из разметки');
        $runner->assertSame('22', $post['r0_Часы'], 'часы взяты из разметки выбранным словом');
        $runner->assertSame('25', $post['r0_Минуты'], 'минуты взяты из разметки выбранным словом');

        // Музыкант и слова статусов — те же, что на разметке: Иванов Иван, «ОК» и «В отпуске».
        $people = [['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Статус' => 'ОК', 'Учёт' => 1]];
        $words = ['ОК', 'В отпуске'];

        // Запрос из разметки разбирается без находок: разметка и разбор сходятся.
        $draft = DaySave::read($post, $words, $people, 300, self::MINUTE_STEP, self::MONEY_LIMIT, false);
        $runner->assertSame([], $draft->errors(), 'запрос из формы без оплаты сохраняется без находок');
        $runner->assertSame(false, $draft->paid(), 'оплаты в нём нет');
        $runner->assertNull($draft->norm(), 'и нормы такому дню не пишется');

        // Тот же запрос, но с колонкой оплаты на форме, — находка о пропавшем поле: разница только
        // в признаке, и признак-то и делает форму сохранимой.
        $draft = DaySave::read($post, $words, $people, 300, self::MINUTE_STEP, self::MONEY_LIMIT, true);
        $runner->assertTrue(
            in_array('Строка формы r0: не хватает полей — Оплата.', $draft->errors(), true),
            'с колонкой оплаты тот же запрос — находка о пропавшем поле'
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
            // Ссылка на статистику месяца: шаблон печатает её всегда, поэтому и здесь без неё
            // не обойтись — с пустой переменной он напечатал бы пустой адрес, а `href=""` — это
            // ссылка на ту же страницу (решение 102), и заметить её случай не мог.
            'statsLink' => [
                'href' => '/statistics/skripki/2026-12-08?level=1',
                'text' => 'Показать статистику за декабрь 2026 г.',
            ],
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
            self::EDIT_WINDOW_DAYS,
            self::MONEY_LIMIT
        );
        $form = self::rows($data);

        $runner->assertNotNull($data['title'], 'заголовок собран');
        $runner->assertSame(count($rows), count($form), 'строки формы — все строки дня');
        $runner->assertTrue(count($form) > 0, 'строки дня есть');
        $runner->assertTrue(count(self::list($data['statuses'])) > 0, 'статусы читаются из «Статусы»');
        $runner->assertTrue(count($musicians->all($instrument)) > 0, 'музыканты группы читаются');

        // Оплата на правке — сырая колонка базы, а не пересчёт с нормы: в этом и разница экранов.
        // Оплата в базе — целое число рублей, поэтому сравнение строкой честно. Ноль в базе —
        // тот случай, который заказчик увидел 21.12.2026: он стоит у всякого, кому не платили,
        // а поле формы открывается пустым (решение 120).
        foreach ($rows as $index => $dayRow) {
            $raw = (int) ($dayRow['Оплата'] ?? 0);
            $runner->assertSame(
                $raw === 0 ? '' : (string) $raw,
                $form[$index]['Оплата'],
                'оплата строки ' . $index . ' — сырая из базы, ноль — пустым полем'
            );
        }
    }

    /**
     * Разметка и скрипт связаны словами, и слова эти живут в двух файлах: имя таблицы, имена
     * полей строки, слова нижней строки, слово статуса «ОК». Урок 404 (журнал 109): правило,
     * разложенное по двум файлам, расходится молча — страница зовёт одно, скрипт ищет другое,
     * и оба выглядят исправными. Поэтому оба файла читаются текстом и сверяются друг с другом,
     * а заодно проверяется то, чего в разметке не видно вовсе: скрипт ASCII-только
     * (architecture/01). Русское слово внутри селектора не совпало бы с разметкой в UTF-8,
     * и скрипт молча ничего бы не сделал — на экране это выглядит как «скрипт не работает».
     *
     * Имена классов, которые скрипт вешает на строки, сверяются с оформлением: без правила
     * в main.css выделенная строка ничем не отличается от невыделенной, и человек не видит,
     * что именно он выбрал.
     */
    private static function scriptPair(CheckRunner $runner): void
    {
        $runner->group('Форма правки: разметка и скрипт');

        $root = dirname(__DIR__, 2);
        $page = self::file($root . '/views/day/edit.php');
        $script = self::file($root . '/assets/day-edit.js');
        $style = self::file($root . '/assets/main.css');

        $runner->assertTrue(str_contains($page, 'id="tbl"'), 'имя таблицы — в разметке');
        $runner->assertTrue(
            str_contains($script, "getElementById('tbl')"),
            'то же имя таблицы — в скрипте'
        );
        $runner->assertSame(0, preg_match('/[^\x00-\x7F]/', $script), 'скрипт — только ASCII');

        // Имя поля ищется в скрипте вызовом, а не словом в кавычках: слово стоит ещё и в списке
        // нижней строки, и пропавшее поле прошло бы незамеченным.
        foreach (['status', 'hours', 'minutes', 'payment'] as $name) {
            $runner->assertTrue(
                str_contains($page, 'data-field="' . $name . '"'),
                'поле ' . $name . ' — в разметке'
            );
            $runner->assertTrue(
                str_contains($script, "field(row, '" . $name . "')"),
                'поле ' . $name . ' — ищет скрипт'
            );
        }

        // Слова нижней строки скрипт не выдумывает: он читает их из разметки (data-word-*).
        foreach (['select', 'all', 'none', 'invert', 'hours', 'minutes', 'ruble'] as $name) {
            $runner->assertTrue(
                str_contains($page, 'data-word-' . $name . '="'),
                'слово ' . $name . ' — в разметке'
            );
            $runner->assertTrue(
                str_contains($script, "word('" . $name . "'"),
                'слово ' . $name . ' — читает скрипт'
            );
        }

        // Слово статуса «ОК» уезжает в разметку затем, чтобы скрипт сравнивал словами, а не
        // номером строки списка: порядок статусов задаёт таблица «Статусы».
        $runner->assertTrue(str_contains($page, 'data-ok-status="'), 'слово статуса «ОК» — в разметке');
        $runner->assertTrue(
            str_contains($script, "getAttribute('data-ok-status')"),
            'слово статуса «ОК» — читает скрипт'
        );

        foreach (['selected', 'selectedignore', 'ignore', 'table_bottom'] as $class) {
            $runner->assertTrue(
                str_contains($style, '.' . $class),
                'оформление .' . $class . ' — в main.css'
            );
            $runner->assertTrue(
                str_contains($script, "'" . $class . "'"),
                'класс ' . $class . ' — вешает скрипт'
            );
        }

        // Столбца оплаты на странице может не быть (решение 123), а скрипт один на оба случая:
        // он спрашивает строку о поле, а не берёт его наличие на веру. Сверяется не только
        // имя поля, но и то, что при пропавшей колонке живут правила часов и статуса, а нижняя
        // строка обходится без поля оплаты. Проверка словом в обоих файлах сразу — тот же приём,
        // что и со словами нижней строки: пропавшая половина правила здесь молчит, а не падает.
        $runner->assertTrue(
            str_contains($script, 'function hasPayment()'),
            'скрипт умеет спрашивать, есть ли колонка оплаты'
        );
        $runner->assertTrue(
            str_contains($script, 'if (hasPayment())'),
            'поле оплаты нижней строки рисуется только при живой колонке'
        );
        $runner->assertTrue(
            str_contains($script, 'if (payment !== null)'),
            'правило строки не требует поля оплаты'
        );
        // Ни один столбец не адресуется номером: столбцов перед часами одинаково и с колонкой
        // оплаты, и без неё, а клетка оплаты — последняя в строке (решение 123). Отсчёт по номерам
        // прошёл бы, пока колонка есть, и молча съехал бы на день группы без нормы.
        $runner->assertSame(
            false,
            str_contains($script, 'cells['),
            'столбцы не адресуются номерами'
        );
        $runner->assertSame(
            false,
            str_contains($script, 'cellIndex'),
            'и по счёту клеток тоже'
        );
    }

    /**
     * Значение и его размерность стоят одной строкой — и держит их не разметка, а оформление.
     *
     * Так было не всегда: заказчик 21.12.2026 увидел с телефона, что знак рубля уехал на вторую
     * строку в каждой строке таблицы, и размерность нормы уехала тоже. Причина на оба места одна:
     * перенос строки разрешён сразу после поля ввода — оно «атомарная» коробка (UAX #14, правило
     * LB20), — а места в клетке оплаты и в строке нормы на телефоне не остаётся: столбцы сжаты
     * до наименьших ширин. Неразрывный пробел перед размерностью тут не помогал: перенос шёл
     * до него, на границе поля (решение 116).
     *
     * Поэтому имя класса и правило сверяются текстом, как разметка со скриптом (журнал 109):
     * имя `money` носят клетка оплаты и строка нормы формы правки, а на экране «Музыканты группы»
     * — та же строка нормы; сам запрет переноса стоит в оформлении. Пропадёт правило — разметка
     * останется целой и будет выглядеть исправной, а знак снова уедет.
     */
    private static function money(CheckRunner $runner): void
    {
        $runner->group('Форма правки: значение и размерность');

        $root = dirname(__DIR__, 2);
        $page = self::file($root . '/views/day/edit.php');
        $users = self::file($root . '/views/settings/users.php');
        $style = self::file($root . '/assets/main.css');

        $runner->assertTrue(
            str_contains($page, '<td class="money">'),
            'клетка оплаты названа в разметке'
        );
        $runner->assertTrue(
            str_contains($page, '<span class="money"><input name="norm"'),
            'поле нормы и её размерность — в одной неразрывной паре'
        );
        $runner->assertTrue(
            str_contains($users, '<span class="money"><input name="norm"'),
            'на экране «Музыканты группы» норма укрыта тем же именем'
        );

        // Ищется правило, а не слово: имя класса в оформлении может стоять и без запрета
        // переноса. Промежутки внутри правила — одиночные, как в самом файле.
        $runner->assertSame(
            1,
            preg_match('/\.money\s*\{[^}]*white-space:\s*nowrap/', $style),
            'запрет переноса .money — в оформлении'
        );
    }

    /**
     * Первый пункт нижней строки — имя списка («часы», «минуты»), а не первое его значение.
     *
     * Названо заказчиком 21.12.2026: списки, которые скрипт рисует под часами и минутами,
     * открывались на «0 часов» и на «ровно». Списки нижней строки скрипт не печатает сам — он
     * копирует их из строки формы, чтобы шаг минут остался тем, что стоит в настройке (§16), —
     * а копия уносит с собой выбор той строки, из которой её взяли: `selected` стоит в разметке
     * на значении строки, и браузер выбирает его в новом списке. Поэтому копия приходит без
     * выбора, а имя списка выбирается явно. В v2 списки нижней строки строились заново
     * (`edit_day.php`), и уносить было нечего.
     *
     * Слово при этом остаётся словом из разметки: «часы» и «минуты» стоят в `data-word-*`,
     * и скрипт их не выдумывает — он ASCII-только (architecture/01).
     */
    private static function bottomRow(CheckRunner $runner): void
    {
        $runner->group('Форма правки: нижняя строка');

        $root = dirname(__DIR__, 2);
        $page = self::file($root . '/views/day/edit.php');
        $script = self::file($root . '/assets/day-edit.js');

        // Имя списка — слово из разметки: его и видит человек, пока ничего не выбрал.
        $runner->assertTrue(
            str_contains($page, 'data-word-hours="часы"'),
            'имя списка часов — в разметке'
        );
        $runner->assertTrue(
            str_contains($page, 'data-word-minutes="минуты"'),
            'имя списка минут — в разметке'
        );

        // Копия теряет выбор строки, из которой взята: без этого список открывается на её значении.
        // Обе половины проверяются порознь: атрибут и сам выбор — разные вещи, а клон несёт обе.
        $runner->assertTrue(
            str_contains($script, "copy.removeAttribute('selected')"),
            'копия пункта теряет разметочный выбор'
        );
        $runner->assertTrue(
            str_contains($script, 'copy.selected = false'),
            'копия пункта теряет и сам выбор'
        );
        $runner->assertTrue(
            str_contains($script, 'select.selectedIndex = 0'),
            'имя списка выбрано явно'
        );
    }

    /**
     * Текст файла: сверять разметку со скриптом можно только по тексту, а не по разбору.
     */
    private static function file(string $path): string
    {
        $text = file_get_contents($path);

        if ($text === false) {
            throw new RuntimeException('Файл не прочитан: ' . $path);
        }

        return $text;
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