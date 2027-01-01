<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Sum\PeriodRange;
use App\Domain\Sum\PointsColor;
use App\Domain\Sum\PointsDiagram;
use App\Http\Controller\SumController;
use App\Infrastructure\Database\PeriodRepository;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Проверки экрана суммы за период: шаг 5 плана (sql-layer/11), записка §6.
 *
 * Проверяется показ, а не запрос: каким выходит на экран период из адреса, какой из трёх видов
 * открывается, что напечатано про человека, который за период не работал, и где стоит кружок
 * на диаграмме. Это место, где ошибку видно заказчику и где её не поймал бы ни один запрос:
 * подставленный вместо непонятой даты сегодняшний день, не тот вид, который назван адресом, красная
 * клетка у честного нуля, кружок не на своей полосе.
 *
 * Правила показа записаны здесь ЗАНОВО — своим счётом, своими числами и словами: сколько знаков
 * у баллов, как записываются часы, что печатается вместо нуля в счётчике дней, какой цвет
 * у данного числа баллов, где стоит указатель при данном разбросе. Проверка, которая зовёт Format
 * и PointsColor, повторила бы их ответ и осталась бы зелёной при любой ошибке в них; проверка,
 * которая повторяет правило, ломается вместе с правилом. По той же причине цвета считаются здесь
 * по формуле v2, а не через PointsColor::of, а заголовок собирается здесь, а не в SumController.
 *
 * Часть случаев — на выдуманных строках: группы, у которой все баллы равны, в копии может
 * не оказаться, а предел шкалы и вовсе не зависит от базы. Вторая часть — на настоящей группе
 * копии, выбранной по данным (решение 32): самой полной по числу считаемых музыкантов, за месяц
 * её последней занятости. Там сверяются таблица, диаграмма и «дни и часы работы».
 *
 * Разметка проверяется настоящим View: шаблоны рендерятся в строку, и в строке ищутся клетки.
 * Это ловит то, чего не видно в данных, — потерянный столбец, невыключенное экранирование,
 * ссылку не на тот вид.
 *
 * Без базы выдуманные случаи и разметка выполняются, а случаи на копии честно помечаются
 * пропущенными: страница /_tests должна открываться и там, где копии нет.
 */
final class SumScreenChecks
{
    /** «Сегодня» для выдуманных случаев: им закрывается период у группы без дней (решение 47). */
    private const TODAY = '2026-12-10';

    /** Границы учёта выдуманной группы: за них подставляется период, если его нет в адресе. */
    private const FIRST_DATE = '2019-10-07';
    private const LAST_DATE = '2026-12-10';

    /** Период выдуманных случаев: целый месяц — так его и называют в адресе. */
    private const PERIOD_FROM = '2026-09-01';
    private const PERIOD_TO = '2026-09-30';

    /** Адрес экрана выдуманной группы: он же действие формы выбора периода. */
    private const ADDRESS = '/sum/test_group';

    /** Сколько расхождений показывать в списочных случаях: остальное только портит отчёт. */
    private const SHOWN_PROBLEMS = 5;

    /**
     * Знаки после запятой у баллов на экране суммы и запись даты в строке периода — умолчания
     * настроек display.sum_precision и calendar.date_format (§16).
     *
     * Значения записаны здесь, а не прочитаны из настроек: правила показа проверка повторяет
     * своим счётом (pointsText, dateNumeric), а экрану то же самое уходит аргументами вызова
     * SumController::screenData — как оно уходит и на самой странице.
     *
     * Знаков у суммы один (решение 127), и это её собственная настройка, а не общая «Знаков после
     * запятой при выводе» с умолчанием три: у дней и статистики она и остаётся тройкой, а экран
     * суммы печатает и таблицу, и диаграмму одним числом знаков.
     */
    private const SUM_PRECISION = 1;

    /** Место знака у нуля: неразрывный пробел (решение 103) — так печатал v2. */
    private const SIGN_PLACE = "\u{00A0}";
    private const DATE_FORMAT = 'дд.мм.гггг';

    /** Начало имени выдуманной группы: по нему же она потом и убирается. */
    private const MARK = 'Автопроверка';

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        self::periodWords($runner);

        // Цвет и геометрия — свои случаи: это правила, которые видно только на картинке,
        // и проверяются они числами, а не разметкой.
        self::colourScale($runner);
        self::diagramGeometry($runner);

        self::viewChoice($runner);

        // Знаков у суммы своя настройка (решение 127): какое число знаков экран берёт — видно
        // по тому, какую настройку он читает, и это единственное место, где это видно.
        self::precisionSetting($runner);

        self::screenRows($runner);
        self::markup($runner);

        $runner->group('Экран суммы в базе');

        if ($pdo === null) {
            $runner->skip(
                'Экран суммы из базы',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        try {
            self::database($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Экран суммы из базы', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    // ─── Период из адреса ────────────────────────────────────────────────────────

    /**
     * Что подставляется вместо отсутствующей даты, что считается непонятой датой, почему пустая
     * строка — это отсутствие, а не ошибка, и почему обратный порядок не переставляется молча.
     * Ни один случай не переадресовывает: v2 подставляла даты ответом 302, здесь период
     * разбирается на месте и о непонятой дате говорит экран.
     */
    private static function periodWords(CheckRunner $runner): void
    {
        $runner->group('Экран суммы: период в адресе');

        $bounds = self::range(null, null);
        $runner->assertSame(self::FIRST_DATE, $bounds->from, 'периода в адресе нет: начало — первая дата группы');
        $runner->assertSame(self::LAST_DATE, $bounds->to, 'периода в адресе нет: конец — последняя дата группы');
        $runner->assertSame(null, $bounds->problem, 'периода в адресе нет — показывать можно');
        $runner->assertSame(true, $bounds->isUsable(), 'периода в адресе нет: период пригоден');

        $emptyGroup = self::range(null, null, null, null);
        $runner->assertSame(self::TODAY, $emptyGroup->from, 'у группы без дней вместо начала — сегодня');
        $runner->assertSame(self::TODAY, $emptyGroup->to, 'у группы без дней вместо конца — сегодня');
        $runner->assertSame(null, $emptyGroup->problem, 'у группы без дней период всё равно понятен');

        $cleared = self::range('', '');
        $runner->assertSame(self::FIRST_DATE, $cleared->from, 'пустое поле формы — то же, что отсутствие');
        $runner->assertSame(self::LAST_DATE, $cleared->to, 'пустое поле формы — то же, что отсутствие');
        $runner->assertSame(null, $cleared->problem, 'пустое поле формы — не ошибка разбора');

        $half = self::range(self::PERIOD_FROM, null);
        $runner->assertSame(self::PERIOD_FROM, $half->from, 'в адресе только начало — оно и берётся');
        $runner->assertSame(self::LAST_DATE, $half->to, 'второй даты нет — подставляется последняя дата группы');

        $oneDay = self::range(self::PERIOD_FROM, self::PERIOD_FROM);
        $runner->assertSame(null, $oneDay->problem, 'один и тот же день началом и концом — не обратный период');
        $runner->assertSame(true, $oneDay->isUsable(), 'за один день сумму показать можно');

        $leap = self::range('2024-02-29', '2024-02-29', null, null);
        $runner->assertSame(null, $leap->problem, '29 февраля високосного года — настоящая дата');

        $wrongLeap = self::range('2026-02-29', self::PERIOD_TO);
        $runner->assertSame(PeriodRange::PROBLEM_FROM, $wrongLeap->problem, '29 февраля невисокосного года — не дата');
        $runner->assertSame(null, $wrongLeap->from, 'непонятой дате не подставляется вместо неё ничего');

        $badFrom = self::range('2026-13-45', self::PERIOD_TO);
        $runner->assertSame(null, $badFrom->from, 'непонятое начало остаётся пустым');
        $runner->assertSame(self::PERIOD_TO, $badFrom->to, 'вторая дата остаётся понятой, даже если первая — нет');
        $runner->assertSame(PeriodRange::PROBLEM_FROM, $badFrom->problem, 'непонятая дата названа началом периода');
        $runner->assertSame(false, $badFrom->isUsable(), 'с непонятой датой показывать нечего');

        $badTo = self::range(self::PERIOD_FROM, '2026-09-31');
        $runner->assertSame(self::PERIOD_FROM, $badTo->from, 'начало остаётся понятым, даже если конец — нет');
        $runner->assertSame(null, $badTo->to, 'непонятому концу не подставляется ничего');
        $runner->assertSame(PeriodRange::PROBLEM_TO, $badTo->problem, 'непонятая дата названа концом периода');

        $words = self::range('первое сентября', self::PERIOD_TO);
        $runner->assertSame(PeriodRange::PROBLEM_FROM, $words->problem, 'слово вместо даты — непонятая дата');

        $backwards = self::range('2026-12-10', '2026-12-01');
        $runner->assertSame(PeriodRange::PROBLEM_ORDER, $backwards->problem, 'конец раньше начала — обратный период');
        $runner->assertSame('2026-12-10', $backwards->from, 'обратный период не переставляется: начало как в адресе');
        $runner->assertSame('2026-12-01', $backwards->to, 'обратный период не переставляется: конец как в адресе');
        $runner->assertSame(false, $backwards->isUsable(), 'обратный период показывать нельзя');

        $unclearTransfer = self::range('2026-09-31', '2026-09-01');
        $runner->assertSame(
            PeriodRange::PROBLEM_FROM,
            $unclearTransfer->problem,
            'у непонятой даты порядок не проверяется: сначала говорится о разборе'
        );
    }

    // ─── Цвет и геометрия картинки ───────────────────────────────────────────────

    /**
     * Цвет считается от ЧИСЛА баллов: ноль — серый, предел шкалы — насыщенный зелёный
     * или красный, дальше предела цвет не меняется. Случаи записаны готовыми цветами, чтобы
     * ошибку было видно как цвет, а не как расхождение чисел: половина шкалы — ровно середина
     * между серым и пределом.
     *
     * Предел шкалы для периода — 16 (§16, «месяцы и годы»): за день отвечает своя шкала 6,
     * и эта страница её не использует.
     */
    private static function colourScale(CheckRunner $runner): void
    {
        $runner->group('Экран суммы: цвет по баллам');

        $runner->assertSame('e0e0e0', self::colour(0.0), 'ноль баллов — серый');
        $runner->assertSame('dfe1df', self::colour(1.0), 'один балл — чуть зеленее серого');
        $runner->assertSame('d1efd1', self::colour(8.0), 'половина шкалы — наполовину зелёный');
        $runner->assertSame('c1ffc1', self::colour(16.0), 'предел шкалы — самый зелёный');
        $runner->assertSame('ffc1c1', self::colour(-16.0), 'минус предел шкалы — самый красный');
        $runner->assertSame('e6dada', self::colour(-3.25), 'минус три с четвертью — красный на четверть шкалы');
        $runner->assertSame('dee2de', self::colour(1.0625), 'цвет берётся от числа, а не от напечатанных знаков');
        $runner->assertSame('c1ffc1', self::colour(100.0), 'дальше предела цвет не меняется');
        $runner->assertSame('ffc1c1', self::colour(-100.0), 'дальше предела красный тоже не меняется');
        $runner->assertSame('c1ffc1', self::colour(8.0, 8.0), 'своя шкала: предел 8 делает восемь баллов пределом');

        // Дальше уже проверяется сам класс цвета: длину записи и негодный предел шкалы
        // на готовых цветах не увидеть.
        $runner->assertSame(6, strlen(PointsColor::of(3.75)), 'цвет записывается шестью знаками');
        $runner->assertSame(PointsColor::of(0.0), self::colour(0.0), 'класс цвета отвечает то же, что счёт проверки');
        $runner->assertSame('e0e0e0', PointsColor::of(0.0), 'ноль баллов — серый и в самом классе цвета');
        $runner->assertSame('c1ffc1', PointsColor::of(1000.0), 'дальше предела цвет не меняется и в классе');
        $runner->assertSame('c1ffc1', PointsColor::of(8.0, 8.0), 'предел шкалы можно задать');
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): string => PointsColor::of(1.0, 0.0),
            'предел шкалы ноль — ошибка настройки, а не серый цвет'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): string => PointsColor::of(1.0, -1.0),
            'отрицательный предел шкалы отклоняется'
        );
    }

    /**
     * Геометрия диаграммы: размеры картинки, положение полос, разброс значений и место указателя.
     * Числа взяты из v2 (lib/classSummaryTableSVG.php): полоса 35, отступ 5, шрифт 21pt, полупрозрачная
     * подпись 0,2. Это размеры картинки, а не настройка заказчика, и меняться без его слова не должны.
     */
    private static function diagramGeometry(CheckRunner $runner): void
    {
        $runner->group('Экран суммы: диаграмма');

        $runner->assertSame(40.0, PointsDiagram::rowHeight(), 'строка с отступом — 40');
        $runner->assertSame(35.0, PointsDiagram::stripHeight(), 'сама полоса — 35');
        $runner->assertSame(31.0, PointsDiagram::pointerRadiusX(), 'полуось указателя по горизонтали — 31');
        $runner->assertSame(15.5, PointsDiagram::pointerRadiusY(), 'полуось указателя по вертикали — 15,5');
        $runner->assertSame(46.5, PointsDiagram::pointerWidth(), 'на такую ширину растянуты напечатанные баллы');
        $runner->assertSame(4.0, PointsDiagram::pointerStroke(), 'обводка указателя — 4');
        $runner->assertSame(0.2, PointsDiagram::NAME_OPACITY, 'имя напечатано прозрачно: 0,2');
        $runner->assertSame('21pt', PointsDiagram::FONT_SIZE, 'размер шрифта — 21pt');

        $runner->assertSame(0.0, PointsDiagram::width(0), 'на пустой картинке ширины нет');
        $runner->assertSame(105.0, PointsDiagram::width(3), 'ширина — по 35 на человека');
        $runner->assertSame(0.0, PointsDiagram::height(0), 'на пустой картинке высоты нет');
        $runner->assertSame(35.0, PointsDiagram::height(1), 'высота одной полосы — 35, без нижнего отступа');
        $runner->assertSame(115.0, PointsDiagram::height(3), 'высота — по 40 на человека минус нижний отступ');

        $runner->assertSame(0.0, PointsDiagram::rowTop(0), 'первая полоса начинается сверху');
        $runner->assertSame(80.0, PointsDiagram::rowTop(2), 'третья полоса начинается на 80');
        $runner->assertSame(97.5, PointsDiagram::centreY(2), 'середина третьей полосы — 97,5');
        $runner->assertSame(113.0, PointsDiagram::pointsY(2), 'баллы печатаются ниже середины на полуось');
        $runner->assertSame(115.0, PointsDiagram::nameY(2), 'имя печатается под полосой');

        $runner->assertSame(
            ['min' => -1.0, 'max' => 1.0],
            PointsDiagram::bounds([]),
            'без баллов разброс — от минус единицы до единицы: делить на ноль нельзя'
        );
        $runner->assertSame(
            ['min' => -1.0, 'max' => 1.0],
            PointsDiagram::bounds([5.0, 5.0]),
            'у равных баллов разброс задаётся заново'
        );
        $runner->assertSame(
            ['min' => -3.25, 'max' => 12.5],
            PointsDiagram::bounds([12.5, 0.0, -3.25]),
            'разброс — от самого меньшего к самому большему'
        );

        $runner->assertSame(72.0, self::diagramX(3, 12.5, -3.25, 12.5), 'самый большой — указатель у правого края');
        $runner->assertSame(33.0, self::diagramX(3, -3.25, -3.25, 12.5), 'самый маленький — указатель у левого края');
        $runner->assertSame(52.5, self::diagramX(3, 4.625, -3.25, 12.5), 'середина разброса — середина картинки');
        $runner->assertSame(45.0, self::diagramX(2, 5.0, 5.0, 5.0), 'у равных баллов разброс подставляется: −1 и 1');

        // То же самое, но у самого класса: место указателя зависит от ширины картинки, и на узкой
        // картинке (одна полоса) оно выходит за её край — так было и в v2.
        $runner->assertSame(72.0, PointsDiagram::pointerX(3, 12.5, ['min' => -3.25, 'max' => 12.5]), 'класс ставит указатель туда же');
        $runner->assertSame(41.04761904761905, PointsDiagram::pointerX(3, 0.0, ['min' => -3.25, 'max' => 12.5]), 'нуль баллов — не середина разброса');
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): float => PointsDiagram::pointerX(3, 5.0, ['min' => 5.0, 'max' => 5.0]),
            'нулевой разброс в место указателя не принимается: сначала bounds'
        );

        $runner->assertSame('41.05', PointsDiagram::num(41.04761904761905), 'место указателя пишется двумя знаками');
        $runner->assertSame('0.00', PointsDiagram::num(0.0), 'нуль пишется с двумя знаками');
        $runner->assertSame('115.00', PointsDiagram::num(115.0), 'высота картинки пишется с двумя знаками');
    }

    // ─── Что показывается ───────────────────────────────────────────────────────

    /**
     * Вид выбирается адресом: по умолчанию диаграмма баллов, `view=table` — таблица баллов,
     * `details` — «дни и часы работы», `view=svg` — та же диаграмма, названная явно: так её зовут
     * ссылки, которые печатает экран. Умолчание — диаграмма, как в v2: на этот адрес ведут пункт
     * меню, переход после входа и «Сумма» в карточке группы (решение 126).
     *
     * Диаграмма сильнее: адрес с двумя видами сразу — противоречие, а не просьба, и ответ на него
     * один. Непонятый период сильнее всего остального: пока период не назван, показывать нечего
     * ни таблицей, ни картинкой.
     *
     * В v2 таблица включалась флагом `html`, а умолчанием была диаграмма; в v3 таблица называется
     * флагом `view=table`, а умолчание то же — расхождения с v2 здесь больше нет.
     */
    private static function viewChoice(CheckRunner $runner): void
    {
        $runner->group('Экран суммы: какой вид открывается');

        $runner->assertSame('svg', SumController::mode(self::range(self::PERIOD_FROM, self::PERIOD_TO), '', false), 'адрес без вида — диаграмма: она и есть умолчание');
        $runner->assertSame('table', SumController::mode(self::range(self::PERIOD_FROM, self::PERIOD_TO), 'table', false), 'view=table — таблица баллов');
        $runner->assertSame('details', SumController::mode(self::range(self::PERIOD_FROM, self::PERIOD_TO), '', true), 'details — дни и часы работы: режим сильнее умолчания');
        $runner->assertSame('svg', SumController::mode(self::range(self::PERIOD_FROM, self::PERIOD_TO), 'svg', false), 'view=svg — диаграмма, названная явно');
        $runner->assertSame('svg', SumController::mode(self::range(self::PERIOD_FROM, self::PERIOD_TO), 'svg', true), 'два вида сразу: диаграмма сильнее, и это одно из двух, а не смесь');
        $runner->assertSame('details', SumController::mode(self::range(self::PERIOD_FROM, self::PERIOD_TO), 'table', true), 'view=table с details — «дни и часы»: таблица режима не отменяет');
        $runner->assertSame('problem', SumController::mode(self::range('2026-13-45', self::PERIOD_TO), '', false), 'непонятый период: вместо диаграммы — слова');
        $runner->assertSame('problem', SumController::mode(self::range('2026-13-45', self::PERIOD_TO), 'svg', true), 'непонятый период сильнее любого вида');
        $runner->assertSame('svg', SumController::mode(self::range(null, null), '', false), 'периода в адресе нет — диаграмма за период группы');
    }

    /**
     * Данные экрана на выдуманных строках: что напечатано за человека, который за период
     * не работал, что — за честный ноль, откуда берётся период в заголовке и форме и что остаётся
     * от экрана, когда период не понять или показывать нечего.
     */
    private static function screenRows(CheckRunner $runner): void
    {
        $runner->group('Экран суммы: что напечатано');

        // Умолчание адреса — диаграмма (решение 126): это то, что человек видит, войдя в приложение.
        $default = self::screen(self::samplePoints());
        $runner->assertSame('svg', $default['mode'], 'адрес без вида — диаграмма');
        $runner->assertSame([], self::tableRows($default), 'на умолчании таблицы баллов нет');
        $runner->assertSame(3, count(self::diagram($default)['rows']), 'на умолчании картинка собрана — по полосе на музыканта');
        $runner->assertSame(false, $default['keepDetails'], 'на умолчании «дни и часы» в форму не передаются');
        $runner->assertSame(false, $default['keepTable'], 'на умолчании и вида в форму не передаётся: умолчанию поле не нужно');

        $table = self::screen(self::samplePoints(), 'table');
        $runner->assertSame('table', $table['mode'], 'таблица баллов: вид назван адресом прямо');
        $runner->assertSame(
            'Баллы группы Икс за период с 01.09.2026 по 30.09.2026',
            $table['title'],
            'заголовок: слова v2, период в записи дд.мм.гггг'
        );
        $runner->assertSame(null, $table['problem'], 'понятый период — без слов об ошибке');
        $runner->assertSame(false, $table['empty'], 'в группе есть считаемые музыканты — не «Нет данных»');
        $runner->assertSame(
            [
                ['Фамилия' => 'Иванов', 'Имя' => 'Пётр', 'Баллы' => '+12,5', 'Цвет' => 'c8f8c8', 'Нерабочий' => false],
                ['Фамилия' => 'Петров', 'Имя' => 'Илья', 'Баллы' => "\u{00A0}0,0", 'Цвет' => 'e0e0e0', 'Нерабочий' => false],
                ['Фамилия' => 'Сидоров', 'Имя' => 'Анна', 'Баллы' => '-3,3', 'Цвет' => 'e6dada', 'Нерабочий' => true],
            ],
            self::tableRows($table),
            'строки баллов: один знак после запятой — своя настройка суммы (решение 127), цвет — по числу, работавший за период помечен'
        );
        $runner->assertSame([], self::daysRows($table), 'на таблице баллов строк «дней и часов» нет');
        $runner->assertSame(null, self::footer($table), 'на таблице баллов итога «Вся группа» нет');
        $runner->assertSame([], self::diagram($table)['rows'], 'на таблице баллов картинка не собирается');
        $runner->assertSame('105.00', self::diagram($table)['width'], 'ширина картинки — 35 на человека');
        $runner->assertSame('115.00', self::diagram($table)['height'], 'высота картинки — 40 на человека без нижнего отступа');
        $runner->assertSame(['from' => self::PERIOD_FROM, 'to' => self::PERIOD_TO], self::form($table), 'в форме — показанный период');
        $runner->assertSame(false, $table['keepDetails'], 'режим «дни и часы» в форме не передаётся, пока он не открыт');
        $runner->assertSame(true, $table['keepTable'], 'таблица — не умолчание, поэтому её вид форма передаёт скрытым полем');
        $runner->assertSame(self::ADDRESS . '?from=2026-09-01&to=2026-09-30&details', $table['detailsLink'], 'ссылка на дни и часы — тот же период');
        $runner->assertSame(self::ADDRESS . '?from=2026-09-01&to=2026-09-30&view=svg', $table['diagramLink'], 'ссылка на диаграмму — тот же период');

        // Период не назвали — он берётся из границ учёта группы, и в форме стоит он же:
        // так человек видит, что именно показано.
        $bounds = self::screen(self::samplePoints(), 'table', [], null, null);
        $runner->assertSame(['from' => self::FIRST_DATE, 'to' => self::LAST_DATE], self::form($bounds), 'периода нет — в поле подставлены границы учёта группы');
        $runner->assertSame(
            'Баллы группы Икс за период с 07.10.2019 по 10.12.2026',
            $bounds['title'],
            'периода нет — в заголовке границы учёта группы'
        );
        $runner->assertSame(
            self::ADDRESS . '?from=2019-10-07&to=2026-12-10&details',
            $bounds['detailsLink'],
            'периода нет — ссылки ведут на показанный период, а не на пустоту'
        );
        $runner->assertSame(
            self::ADDRESS . '?from=2019-10-07&to=2026-12-10&view=svg',
            $bounds['diagramLink'],
            'и диаграмма — на тот же показанный период'
        );

        $cleared = self::screen(self::samplePoints(), 'table', [], '', '');
        $runner->assertSame(['from' => self::FIRST_DATE, 'to' => self::LAST_DATE], self::form($cleared), 'пустое поле формы — то же, что отсутствие периода');

        // Все баллы равны — разброса нет, и вместо него подставляются −1 и 1: указатель встаёт
        // по той же формуле, что и всегда. Место при этом выходит за край узкой полосы —
        // так было и в v2, и это видно только на картинке.
        $flat = self::screen(
            [
                ['Фамилия' => 'Иванов', 'Имя' => 'Пётр', 'Баллы' => 5.0, 'РабочихСтрок' => 1],
                ['Фамилия' => 'Петров', 'Имя' => 'Илья', 'Баллы' => 5.0, 'РабочихСтрок' => 1],
            ],
            'svg'
        );
        $runner->assertSame('45.00', self::diagram($flat)['rows'][0]['X'], 'у равных баллов указатель — по формуле на подставленных границах');
        $runner->assertSame(
            self::diagram($flat)['rows'][0]['X'],
            self::diagram($flat)['rows'][1]['X'],
            'у равных баллов указатели стоят на одном месте'
        );
        $runner->assertSame('70.00', self::diagram($flat)['width'], 'картинка из двух полос — 70 шириной');

        // Ни одного считаемого музыканта: таблица была бы из одних заголовков.
        $empty = self::screen([], 'table');
        $runner->assertSame(true, $empty['empty'], 'пустая группа — «Нет данных»');
        $runner->assertSame([], self::tableRows($empty), 'пустая группа — ни одной строки');
        $runner->assertSame([], self::diagram($empty)['rows'], 'пустая группа — ни одной полосы');
        $runner->assertSame('0.00', self::diagram($empty)['width'], 'пустая группа — ширина ноль');
        $runner->assertSame('0.00', self::diagram($empty)['height'], 'пустая группа — высота ноль, а не минус пять');
        $runner->assertSame(['from' => self::PERIOD_FROM, 'to' => self::PERIOD_TO], self::form($empty), 'у пустой группы форма всё равно наполнена');

        // «Дни и часы работы»: семь колонок, ноль в счётчике не печатается, а итог «Вся группа»
        // стоит последней строкой и всегда.
        $details = self::screen([], 'details', self::sampleDays());
        $runner->assertSame(
            'Статистика работы группы Икс за период с 01.09.2026 по 30.09.2026',
            $details['title'],
            '«дни и часы»: свой заголовок, как в v2'
        );
        $runner->assertSame(true, $details['keepDetails'], '«дни и часы» переживают смену периода');
        $runner->assertSame([], self::tableRows($details), 'в режиме «дней и часов» таблицы баллов нет');
        $runner->assertSame(false, $details['empty'], '«дни и часы» печатаются и на пустом периоде: в них есть итог');
        $runner->assertSame(
            [
                ['Фамилия' => 'Иванов', 'Имя' => 'Пётр', 'Время' => '5,00', 'РабочиеДни' => '5', 'НерабочиеДни' => '25', 'БольничныеДни' => '', 'ОтпускныеДни' => '2'],
                ['Фамилия' => 'Сидоров', 'Имя' => 'Анна', 'Время' => '0,00', 'РабочиеДни' => '', 'НерабочиеДни' => '30', 'БольничныеДни' => '3', 'ОтпускныеДни' => ''],
            ],
            self::daysRows($details),
            'строки «дней и часов»: часы двумя знаками, ноль в счётчике — пустая клетка'
        );
        $runner->assertSame(
            ['Фамилия' => 'Вся группа', 'Имя' => '', 'Время' => '—', 'РабочиеДни' => '12', 'НерабочиеДни' => '18', 'БольничныеДни' => '—', 'ОтпускныеДни' => '—'],
            self::footer($details),
            'итог «Вся группа» — числа разных дат, часы по группе не считают'
        );
        $runner->assertSame(self::ADDRESS . '?from=2026-09-01&to=2026-09-30&view=svg', $details['diagramLink'], 'ссылка «Показать баллы» ведёт на диаграмму: баллы показывает она');
        $runner->assertSame(false, $details['keepTable'], 'в «днях и часах» вида в форму не передаётся: это не таблица');

        $emptyDays = self::screen([], 'details', ['calendarDays' => 30, 'group' => ['РабочихДат' => 0, 'НерабочихДат' => 30], 'musicians' => []]);
        $runner->assertSame([], self::daysRows($emptyDays), 'на пустом периоде строк нет');
        $runner->assertSame(
            ['Фамилия' => 'Вся группа', 'Имя' => '', 'Время' => '—', 'РабочиеДни' => '0', 'НерабочиеДни' => '30', 'БольничныеДни' => '—', 'ОтпускныеДни' => '—'],
            self::footer($emptyDays),
            'на пустом периоде итог всё равно печатается — и с нулём рабочих дней'
        );

        // Период не понять: слова вместо таблицы, значения из адреса названы целиком,
        // и ни одного числа, которое нельзя было бы объяснить.
        $badFrom = self::screen([], 'problem', [], '2026-13-45', self::PERIOD_TO);
        $runner->assertSame(
            'Начало периода — не дата: «2026-13-45». Дату нужно указывать в виде ГГГГ-ММ-ДД, например 2026-09-01.',
            $badFrom['problem'],
            'непонятое начало названо вместе с тем, что именно не понято'
        );
        $runner->assertSame(['from' => '2026-13-45', 'to' => self::PERIOD_TO], self::form($badFrom), 'непонятая дата остаётся в поле: её будут править');
        $runner->assertSame('Баллы группы Икс', $badFrom['title'], 'период не понять — в заголовке только группа');
        $runner->assertSame([], self::tableRows($badFrom), 'период не понять — таблицы нет');
        $runner->assertSame([], self::daysRows($badFrom), 'период не понять — и «дней и часов» нет');
        $runner->assertSame(null, self::footer($badFrom), 'период не понять — и итога нет');
        $runner->assertSame([], self::diagram($badFrom)['rows'], 'период не понять — и картинки нет');

        $badTo = self::screen([], 'problem', [], self::PERIOD_FROM, '2026-09-31');
        $runner->assertSame(
            'Конец периода — не дата: «2026-09-31». Дату нужно указывать в виде ГГГГ-ММ-ДД, например 2026-09-30.',
            $badTo['problem'],
            'непонятый конец назван так же точно'
        );
        $runner->assertSame('Баллы группы Икс', $badTo['title'], 'вторая граница не понять — период в заголовок не идёт');

        $backwards = self::screen([], 'problem', [], '2026-12-10', '2026-12-01');
        $runner->assertSame(
            'Конец периода раньше начала: такой период показать нельзя.',
            $backwards['problem'],
            'обратный период — свои слова, а не молчаливая перестановка'
        );
        $runner->assertSame([], self::tableRows($backwards), 'обратный период — таблицы нет');
    }

    // ─── Разметка ──────────────────────────────────────────────────────────────

    /**
     * Разметка проверяется настоящими шаблонами и целиком за один вид, а не отдельными клетками:
     * так видно и потерянный столбец, и лишнюю строку, и ссылку не туда. Сравниваются куски
     * готового текста — те, на которые смотрит человек: заголовок, шапка, строка, форма, ссылки.
     */
    private static function markup(CheckRunner $runner): void
    {
        $runner->group('Экран суммы: разметка');

        $view = self::view();

        // ─── Таблица баллов ───
        $table = self::flatten(self::render($view, self::screen(self::samplePoints(), 'table')));

        $runner->assertTrue(
            str_contains($table, '<p><span class="h">Баллы группы Икс за период с 01.09.2026 по 30.09.2026</span></p>'),
            'баллы: заголовок с периодом — выделенным текстом'
        );
        $runner->assertTrue(
            str_contains($table, '<td>Фамилия</td> <td>Имя</td> <td>Баллы</td>'),
            'баллы: шапка из трёх столбцов — слова v2'
        );
        $runner->assertTrue(
            str_contains($table, '<tr style="background-color: #c8f8c8"> <td>Иванов</td> <td>Пётр</td> <td class="points">+12,5</td>'),
            'баллы: фон всей строки — по числу баллов, баллы — вправо моноширинным'
        );
        $runner->assertTrue(
            str_contains($table, '<td class="points no_data">-3,3</td>'),
            'баллы: за неработавшего — видно, что он не работал, а не только его ноль'
        );
        $runner->assertSame(4, substr_count($table, '<tr'), 'баллы: строк столько, сколько нужно — шапка и три музыканта');
        $runner->assertTrue(!str_contains($table, '<svg'), 'баллы: картинки на таблице нет');
        // Рамка прокрутки нужна не всякой таблице: у баллов три столбца, и на телефон они влезают целиком
        // (решение 142). Сторожится это затем, чтобы рамка не расползлась на все виды сразу.
        $runner->assertTrue(
            !str_contains($table, 'table_scroll'),
            'баллы: рамки прокрутки нет — три столбца влезают на телефон целиком'
        );
        $runner->assertTrue(!str_contains($table, '<table class="musicians"> <thead> <tr> <td>Фамилия</td> <td>Имя</td> <td>Рабочие'), 'баллы: семи столбцов «дней и часов» нет');
        $runner->assertSame(1, substr_count($table, '<form '), 'баллы: форма выбора периода одна');
        $runner->assertTrue(str_contains($table, '<form method="get" action="/sum/test_group">'), 'баллы: форма ведёт на тот же экран');
        $runner->assertTrue(str_contains($table, '<p>Изменить период:</p>'), 'баллы: поле периода подписано');
        $runner->assertTrue(str_contains($table, '<input name="from" type="date" value="2026-09-01">'), 'баллы: начало периода — в поле браузера');
        $runner->assertTrue(str_contains($table, '<input name="to" type="date" value="2026-09-30">'), 'баллы: конец периода — в поле браузера');
        $runner->assertTrue(str_contains($table, '<button type="submit">изменить</button>'), 'баллы: кнопка — слова v2');
        $runner->assertTrue(!str_contains($table, 'name="details"'), 'баллы: режим в форму не передаётся, пока он не открыт');
        $runner->assertTrue(
            str_contains($table, '<input name="view" type="hidden" value="table">'),
            'баллы: вид переживает смену периода — иначе «изменить» увело бы с таблицы на диаграмму'
        );
        $runner->assertSame(2, substr_count($table, '<a href='), 'баллы: ссылок две — «дни и часы» и диаграмма, и ни одной на саму таблицу');
        $runner->assertTrue(
            str_contains($table, '<a href="/sum/test_group?from=2026-09-01&amp;to=2026-09-30&amp;details">Показать дни и часы работы</a>'),
            'баллы: ссылка на «дни и часы» — тот же период'
        );
        $runner->assertTrue(
            str_contains($table, '<a href="/sum/test_group?from=2026-09-01&amp;to=2026-09-30&amp;view=svg">Показать диаграмму</a>'),
            'баллы: ссылка на диаграмму — тот же период'
        );
        $runner->assertTrue(!str_contains($table, 'title='), 'баллы: всплывающих подсказок в разметке нет — слова стоят на экране');

        // ─── Дни и часы работы ───
        $details = self::flatten(self::render($view, self::screen([], 'details', self::sampleDays())));

        $runner->assertTrue(
            str_contains($details, '<p class="warning caption">Таблица ниже не может быть использована для определения очерёдности отдыха! С этой целью используйте таблицу баллов.</p>'),
            'дни и часы: предупреждение — слова v2 буквально, и цвет у него общий со всеми предупреждениями сайта (решение 130)'
        );
        $runner->assertTrue(str_contains($details, '<td>Рабочие<br>часы</td>'), 'дни и часы: шапка столбцов разбита переводом строки — так тесно');
        $runner->assertTrue(
            str_contains($details, '<tr> <td>Иванов</td> <td>Пётр</td> <td>5,00</td> <td>5</td> <td>25</td> <td></td> <td>2</td> </tr>'),
            'дни и часы: строка музыканта — часы, дни работы, нерабочие, больничный, отпуск'
        );
        $runner->assertTrue(
            str_contains($details, '<td colspan="2">Вся группа</td> <td class="centered">&mdash;</td> <td>12</td> <td>18</td> <td class="centered">&mdash;</td> <td class="centered">&mdash;</td>'),
            'дни и часы: итог «Вся группа» — два столбца названия и тире вместо часов'
        );
        $runner->assertSame(4, substr_count($details, '<tr'), 'дни и часы: шапка, два музыканта и итог');

        // Таблица «дни и часы» стоит в рамке прокрутки — той же, что таблица дня (решение 111) и список
        // группы (решение 134): семь столбцов на телефон не влезают, а v3 берёт ширину от экрана. Вбок
        // прокручивается она одна, а страница с заголовком, предупреждением, формой и ссылкой остаётся
        // по ширине экрана. Рамка обнимает таблицу целиком — от шапки до строки «Вся группа», и шапка
        // уезжает вместе с ней.
        $runner->assertTrue(
            str_contains($details, '<div class="table_scroll"> <table class="musicians">'),
            'дни и часы: таблица — в рамке прокрутки, как таблица дня'
        );
        $runner->assertSame(1, substr_count($details, 'table_scroll'), 'дни и часы: рамка одна — второй вокруг той же таблицы не надо');

        // Вторая половина этой рамки живёт оформлением: разметка даёт рамку, а прокрутку вбок — правило
        // `.table_scroll`. Имя класса произносится в двух файлах, и расхождение между ними молчит
        // (урок 404, журнал 109), поэтому правило читается здесь текстом — тем же, что у таблицы дня.
        $runner->assertTrue(
            str_contains(self::source('assets/main.css'), '.table_scroll {clear: both; overflow-x: auto}'),
            'дни и часы: прокрутка вбок — то же правило .table_scroll, что у таблицы дня (решение 111)'
        );
        $runner->assertTrue(str_contains($details, '<input name="details" type="hidden" value="">'), 'дни и часы: режим переживает смену периода — скрытое поле');
        $runner->assertTrue(!str_contains($details, 'name="view"'), 'дни и часы: вида в форме нет — это не таблица');
        $runner->assertTrue(
            str_contains($details, '<a href="/sum/test_group?from=2026-09-01&amp;to=2026-09-30&amp;view=svg">Показать баллы</a>'),
            'дни и часы: «Показать баллы» — слова v2, а ведут они на диаграмму'
        );
        $runner->assertSame(1, substr_count($details, '<a href='), 'дни и часы: ссылка одна — на баллы, и больше никаких');
        $runner->assertTrue(!str_contains($details, 'Показать диаграмму'), 'дни и часы: «Показать диаграмму» больше не печатается');
        $runner->assertTrue(!str_contains($details, '<svg'), 'дни и часы: картинки здесь нет');

        // ── Диаграмма ──
        $svg = self::flatten(self::render($view, self::screen(self::samplePoints(), 'svg')));

        $runner->assertTrue(str_contains($svg, '<svg width="105.00" height="115.00">'), 'диаграмма: размеры картинки — по числу музыкантов');
        $runner->assertSame(6, substr_count($svg, '<mask '), 'диаграмма: у каждой полосы две маски — фон и указатель');
        $runner->assertTrue(str_contains($svg, '<mask id="MaskBackground0">'), 'диаграмма: маски пронумерованы по строкам');
        $runner->assertTrue(str_contains($svg, '<mask id="MaskPoints2">'), 'диаграмма: и указатели тоже');
        $runner->assertTrue(
            str_contains($svg, '<ellipse cx="72.00" cy="17.50" rx="31.00" ry="15.50" fill="black" stroke="white" stroke-width="4.00"/>'),
            'диаграмма: указатель — круг с обводкой в четыре пикселя'
        );
        $runner->assertTrue(
            str_contains($svg, 'style="font-size: 21pt; font-weight: bold" fill="white" text-anchor="middle" textLength="46.50" lengthAdjust="spacingAndGlyphs">+12,5</text>'),
            'диаграмма: баллы напечатаны в кружке — размер шрифта в разметке, а не в CSS'
        );
        $runner->assertTrue(
            str_contains($svg, '<rect x="0" y="0.00" width="105.00" height="35.00" fill="#c8f8c8" mask="url(#MaskBackground0)"/>'),
            'диаграмма: полоса залита своим цветом и видна только внутри своей маски'
        );
        $runner->assertTrue(
            str_contains($svg, '<rect x="0" y="0.00" width="105.00" height="35.00" fill="url(#GradientRedGreenSaturated)" mask="url(#MaskPoints0)"/>'),
            'диаграмма: поверх полосы — градиент, но только в кружке'
        );
        $runner->assertTrue(
            str_contains($svg, 'style="font-size: 21pt" textLength="105.00" lengthAdjust="spacingAndGlyphs" opacity="0.2">Иванов Пётр</text>'),
            'диаграмма: имя растянуто на всю полосу и потому полупрозрачно'
        );
        $runner->assertTrue(!str_contains($svg, '<table'), 'диаграмма: таблицы под картинкой нет');
        $runner->assertTrue(
            str_contains($svg, '<a href="/sum/test_group?from=2026-09-01&amp;to=2026-09-30&amp;details">Показать дни и часы работы</a>'),
            'диаграмма: с картинки — дорога к «дням и часам работы»'
        );
        $runner->assertTrue(!str_contains($svg, 'Показать баллы'), 'диаграмма: «Показать баллы» на ней нет — баллы и есть эта картинка');
        $runner->assertTrue(!str_contains($svg, 'Показать диаграмму'), 'диаграмма: ссылки на саму себя нет');
        $runner->assertSame(1, substr_count($svg, '<a href='), 'диаграмма: ссылка на экране одна');
        $runner->assertTrue(!str_contains($svg, 'name="view"'), 'диаграмма: вида в форме нет — она и есть умолчание');

        // ─── Слова вместо таблицы ───
        $empty = self::flatten(self::render($view, self::screen([], 'table')));
        $runner->assertTrue(str_contains($empty, '<p class="no_data">Нет данных</p>'), 'пустая группа: слово «Нет данных» вместо таблицы');
        $runner->assertTrue(!str_contains($empty, '<table'), 'пустая группа: таблицы из одних заголовков нет');
        $runner->assertTrue(str_contains($empty, '<form method="get"'), 'пустая группа: из пустого периода остаётся дорога — форма');

        // Умолчание — диаграмма, и на пустой группе оно тоже говорит словами, а не пустой картинкой.
        $emptyDefault = self::flatten(self::render($view, self::screen([], 'svg')));
        $runner->assertTrue(str_contains($emptyDefault, '<p class="no_data">Нет данных</p>'), 'пустая группа на умолчании: «Нет данных» и здесь');
        $runner->assertTrue(!str_contains($emptyDefault, '<svg'), 'пустая группа на умолчании: пустой картинки нет');

        $problem = self::flatten(self::render($view, self::screen([], 'problem', [], '2026-13-45', self::PERIOD_TO)));
        $runner->assertTrue(
            str_contains($problem, '<p class="error">Начало периода — не дата: «2026-13-45». Дату нужно указывать в виде ГГГГ-ММ-ДД, например 2026-09-01.</p>'),
            'непонятый период: слова об ошибке — красным'
        );
        $runner->assertTrue(!str_contains($problem, '<table'), 'непонятый период: таблицы нет — в ней были бы числа ни за какой период');
        $runner->assertTrue(!str_contains($problem, 'Показать'), 'непонятый период: ссылок на другие виды нет — вести их некуда');
        $runner->assertTrue(str_contains($problem, '<form method="get"'), 'непонятый период: форма остаётся — иначе нечем исправить');

        // ─── Экранирование ───
        $escaped = self::flatten(
            self::render(
                $view,
                self::screen([['Фамилия' => 'Иванов<b>', 'Имя' => '<Пётр>', 'Баллы' => 1.0, 'РабочихСтрок' => 1]], 'table')
            )
        );
        $runner->assertTrue(str_contains($escaped, '<td>Иванов&lt;b&gt;</td>'), 'экранирование: знаки в фамилии не становятся разметкой');
        $runner->assertTrue(str_contains($escaped, '<td>&lt;Пётр&gt;</td>'), 'экранирование: и в имени тоже');
        $runner->assertTrue(!str_contains($escaped, '<b>'), 'экранирование: чужой разметки в ответе нет');

        $escapedSvg = self::flatten(
            self::render(
                $view,
                self::screen([['Фамилия' => 'Иванов<b>', 'Имя' => '<Пётр>', 'Баллы' => 1.0, 'РабочихСтрок' => 1]], 'svg')
            )
        );
        $runner->assertTrue(str_contains($escapedSvg, '>Иванов&lt;b&gt; &lt;Пётр&gt;</text>'), 'экранирование: имя в картинке тоже экранировано');
    }

    // ─── Настройка знаков у суммы ────────────────────────────────────────────

    /**
     * Знаков после запятой у суммы — своя настройка (решение 127).
     *
     * Числами разметки этого не покажешь: сменив настройку, экран напечатал бы другое, и случаи
     * на выдуманных строках остались бы зелёными. Здесь читается сам код экрана — какую настройку
     * он берёт. Так же проверяется и обратное: что дни и статистика остались на общей настройке.
     * Она про баллы вообще, и трогать её экран суммы не вправе — иначе одно число знаков стало бы
     * трогать три экрана вместо одного, а этого ни заказчик не просил, и в решении 127 нет.
     *
     * Читается файлом, а не через класс: значение настройки приходит в контроллер из таблицы
     * и config.php, а «какое имя он спрашивает» видно только в нём самом.
     */
    private static function precisionSetting(CheckRunner $runner): void
    {
        $runner->group('Экран суммы: знаков после запятой');

        $sum = self::source('src/Http/Controller/SumController.php');

        if ($sum === '') {
            $runner->fail('Экран суммы: знаков после запятой', 'не прочитан файл src/Http/Controller/SumController.php');

            return;
        }

        $runner->assertTrue(
            str_contains($sum, "'display.sum_precision'"),
            'экран суммы берёт своё число знаков — настройку display.sum_precision'
        );
        $runner->assertTrue(
            !str_contains($sum, "'display.precision'"),
            'общей настройки знаков экран суммы не читает: у него своя (решение 127)'
        );

        $others = [
            'src/Http/Controller/DayController.php' => 'экран дня',
            'src/Http/Controller/StatsController.php' => 'экран статистики',
        ];

        foreach ($others as $path => $word) {
            $code = self::source($path);

            if ($code === '') {
                $runner->fail('Экран суммы: знаков после запятой', 'не прочитан файл ' . $path);

                continue;
            }

            $runner->assertTrue(
                str_contains($code, "'display.precision'"),
                $word . ': баллы печатаются по общей настройке знаков — display.precision'
            );
            $runner->assertTrue(
                !str_contains($code, "'display.sum_precision'"),
                $word . ': настройка знаков суммы здесь ни при чём — она у экрана суммы'
            );
        }
    }

    /** Текст файла программы: по нему видно, какую настройку читает экран. */
    private static function source(string $path): string
    {
        $full = dirname(__DIR__, 2) . '/' . $path;

        return is_file($full) ? (string) file_get_contents($full) : '';
    }

    // ─── Копия базы ───────────────────────────────────────────────────────

    /**
     * Случаи на настоящей копии. Группа выбирается по данным (решение 32), а не по имени: самая
     * полная по числу считаемых музыкантов и с занятостью, за месяц её последней занятости. Период
     * свой, а не из MetaRepository: границы учёта проверяются отдельно, а здесь важно, чтобы в периоде
     * были и работавшие, и строка со статусом, и ноль в счётчике.
     *
     * Сверяется не запрос, а показ: какие музыканты попали в таблицу, какими числами записаны их
     * баллы, где стоят указатели и что напечатано в итоге «Вся группа». Всё ожидаемое считается здесь
     * заново — своими запросами и своими числами.
     */
    private static function database(CheckRunner $runner, PDO $pdo): void
    {
        $group = self::pickGroup($pdo);

        if ($group === null) {
            $runner->skip('Экран суммы из базы', 'в копии нет группы со считаемыми музыкантами и занятостью');

            return;
        }

        $instrument = $group['Инструмент'];
        $from = self::monthStart($group['Последняя']);
        $to = self::monthEnd($from);
        $periods = new PeriodRepository($pdo);

        // ── Таблица баллов ──
        $points = $periods->pointsByMusician($instrument, $from, $to);
        $data = self::databaseScreen($group, $points, 'table', [], $from, $to);

        $runner->assertSame(
            self::accountedMusicians($pdo, $instrument),
            self::namesOf(self::tableRows($data)),
            'таблица баллов: показаны все считаемые музыканты группы и никто лишний'
        );
        $runner->assertSame(
            'Баллы группы ' . $group['Ирм'] . ' за период с ' . self::dateNumeric($from) . ' по ' . self::dateNumeric($to),
            (string) $data['title'],
            'таблица баллов: в заголовке — группа и показанный период'
        );
        $runner->assertSame(false, $data['empty'], 'таблица баллов: самая полная группа не пуста');
        $runner->assertSame(['from' => $from, 'to' => $to], self::form($data), 'таблица баллов: в форме — показанный период');

        $rows = self::tableRows($data);
        $problems = [];
        /** @var float|null $previous */
        $previous = null;

        foreach ($points as $index => $row) {
            $shown = $rows[$index] ?? null;

            if ($shown === null) {
                $problems[] = 'строка ' . ($index + 1) . ': музыканта нет в таблице';
                continue;
            }

            if ($shown['Баллы'] !== self::pointsText($row['Баллы'])) {
                $problems[] = $row['Фамилия'] . ' ' . $row['Имя'] . ': баллы «' . $shown['Баллы']
                    . '», а по числу — «' . self::pointsText($row['Баллы']) . '»';
            }

            if ($shown['Цвет'] !== self::colour($row['Баллы'])) {
                $problems[] = $row['Фамилия'] . ' ' . $row['Имя'] . ': цвет #' . $shown['Цвет']
                    . ' вместо #' . self::colour($row['Баллы']);
            }

            if ($shown['Нерабочий'] !== ($row['РабочихСтрок'] === 0)) {
                $problems[] = $row['Фамилия'] . ' ' . $row['Имя'] . ': пометка «не работал» не сходится с '
                    . $row['РабочихСтрок'] . ' рабочими строками';
            }

            if ($previous !== null && $previous < $row['Баллы']) {
                $problems[] = 'порядок: ' . $row['Фамилия'] . ' ' . $row['Имя'] . ' стоит выше тех, у кого баллов меньше';
            }

            $previous = $row['Баллы'];
        }

        $runner->assertSame([], self::first($problems), 'таблица баллов: числа, цвета и порядок — по строкам запроса');

        $markup = self::flatten(self::render(self::view(), $data));
        $runner->assertSame(
            count($points),
            substr_count($markup, '<tr style="background-color: #'),
            'таблица баллов: фон задан каждой строке'
        );
        $runner->assertSame(
            count($points),
            substr_count($markup, '<td class="points'),
            'таблица баллов: баллы — моноширинным шрифтом в каждой строке'
        );
        $runner->assertTrue(!str_contains($markup, 'Нет данных'), 'таблица баллов: на непустой группе «Нет данных» не пишется');

        // ── Диаграмма ──
        // Разброс считается здесь заново: в проверке он не должен приходить из проверяемого класса.
        $values = array_map(static fn (array $row): float => $row['Баллы'], $points);
        $min = $values === [] ? -1.0 : min($values);
        $max = $values === [] ? 1.0 : max($values);
        $svg = self::diagram(self::databaseScreen($group, $points, 'svg', [], $from, $to));

        $runner->assertSame(
            self::numText((float) (35 * count($points))),
            $svg['width'],
            'диаграмма: ширина — 35 на музыканта'
        );
        $runner->assertSame(
            self::numText((float) max(0, 40 * count($points) - 5)),
            $svg['height'],
            'диаграмма: высота — 40 на музыканта без нижнего отступа'
        );
        $runner->assertSame(count($points), count($svg['rows']), 'диаграмма: полоса каждому музыканту');

        $svgProblems = [];

        foreach ($points as $index => $row) {
            $shownRow = $svg['rows'][$index] ?? null;

            if ($shownRow === null) {
                $svgProblems[] = 'полосы нет: ' . $row['Фамилия'];
                continue;
            }

            $expectedX = self::numText(self::diagramX(count($points), $row['Баллы'], $min, $max));

            if ($shownRow['X'] !== $expectedX) {
                $svgProblems[] = $row['Фамилия'] . ': указатель на ' . $shownRow['X'] . ', а по разбросу — на ' . $expectedX;
            }

            if ($shownRow['Название'] !== $row['Фамилия'] . ' ' . $row['Имя']) {
                $svgProblems[] = $row['Фамилия'] . ': подпись «' . $shownRow['Название'] . '»';
            }

            if ($shownRow['Цвет'] !== self::colour($row['Баллы'])) {
                $svgProblems[] = $row['Фамилия'] . ': цвет полосы #' . $shownRow['Цвет'];
            }
        }

        $runner->assertSame([], self::first($svgProblems), 'диаграмма: указатели стоят по разбросу баллов и подписаны именами');

        // ── Дни и часы работы ──
        $days = $periods->daysAndHours($instrument, $from, $to);
        $details = self::databaseScreen($group, [], 'details', $days, $from, $to);
        $daysRows = self::daysRows($details);

        $runner->assertSame(
            self::workedMusicians($pdo, $instrument, $from, $to),
            self::namesOf($daysRows),
            'дни и часы: показаны те, кто за период работал, и никто лишний'
        );
        $runner->assertSame(true, $details['keepDetails'], 'дни и часы: режим переживает смену периода');

        $dayProblems = [];

        foreach ($days['musicians'] as $index => $row) {
            $shown = $daysRows[$index] ?? null;

            if ($shown === null) {
                $dayProblems[] = 'строки нет: ' . $row['Фамилия'];
                continue;
            }

            foreach (
                [
                    'часы' => [self::hoursText($row['Время']), $shown['Время']],
                    'рабочие дни' => [self::countText($row['РабочиеДни']), $shown['РабочиеДни']],
                    'нерабочие дни' => [(string) $row['НерабочиеДни'], $shown['НерабочиеДни']],
                    'дни на больничном' => [self::countText($row['БольничныеДни']), $shown['БольничныеДни']],
                    'дни в отпуске' => [self::countText($row['ОтпускныеДни']), $shown['ОтпускныеДни']],
                ] as $column => [$expected, $actual]
            ) {
                if ($expected !== $actual) {
                    $dayProblems[] = $row['Фамилия'] . ' ' . $row['Имя'] . ': ' . $column . ' — «'
                        . $actual . '», а по запросу — «' . $expected . '»';
                }
            }
        }

        $runner->assertSame(
            [],
            self::first($dayProblems),
            'дни и часы: числа строк — по запросу, ноль в счётчике не печатается'
        );

        // Итог по группе — число разных дат, в которые группа работала, а нерабочие — длина периода
        // без них. Оба числа считаются здесь заново, своими запросами.
        $workingDates = self::workingDates($pdo, $instrument, $from, $to);
        $calendarDays = self::calendarDays($from, $to);
        $runner->assertSame(
            [
                'Фамилия' => 'Вся группа',
                'Имя' => '',
                'Время' => '—',
                'РабочиеДни' => (string) $workingDates,
                'НерабочиеДни' => (string) ($calendarDays - $workingDates),
                'БольничныеДни' => '—',
                'ОтпускныеДни' => '—',
            ],
            self::footer($details),
            'дни и часы: итог «Вся группа» — даты работы группы и длина периода без них'
        );

        $detailsMarkup = self::flatten(self::render(self::view(), $details));
        $runner->assertTrue(
            str_contains($detailsMarkup, '<p class="warning caption">Таблица ниже не может быть использована'),
            'дни и часы: предупреждение об очерёдности отдыха напечатано, и размер подписи — свой, 6pt, от класса .caption'
        );
        $runner->assertSame(
            2 + count($days['musicians']),
            substr_count($detailsMarkup, '<tr'),
            'дни и часы: шапка, музыканты и итог — лишних строк нет'
        );

        // ── Группа без считаемых музыкантов ──
        // Такой группы в копии может не быть — тогда её заводит сама проверка, на время случая.
        $emptyGroup = self::emptyGroup($pdo);
        $made = null;

        if ($emptyGroup === null) {
            $emptyGroup = self::makeEmptyGroup($pdo);
            $made = $emptyGroup === null ? null : $emptyGroup['Инструмент'];
        }

        try {
            if ($emptyGroup === null) {
                $runner->skip(
                    'Пустая группа',
                    'в копии нет группы без считаемых музыкантов, и завести её не удалось:'
                    . ' в таблице «Группы» нет ни одной строки-образца'
                );

                return;
            }

            $emptyData = self::databaseScreen($emptyGroup, [], 'table', [], $from, $to);
            $runner->assertSame(true, $emptyData['empty'], 'пустая группа: «Нет данных»');
            $runner->assertTrue(
                str_contains(self::flatten(self::render(self::view(), $emptyData)), '<p class="no_data">Нет данных</p>'),
                'пустая группа: слово «Нет данных» стоит на месте таблицы'
            );
        } finally {
            if ($made !== null) {
                self::dropGroup($pdo, $made);
            }
        }
    }

    // ─── Служебное ───────────────────────────────────────────────────────────

    /**
     * Период на выдуманных границах: границы учёта группы — из образца, а «сегодня» — одна
     * и та же дата во всех случаях, иначе проверка перестала бы повторяться завтра.
     */
    private static function range(
        ?string $from,
        ?string $to,
        ?string $firstDate = self::FIRST_DATE,
        ?string $lastDate = self::LAST_DATE
    ): PeriodRange {
        return PeriodRange::of($from, $to, $firstDate, $lastDate, self::TODAY);
    }

    /**
     * Данные экрана на выдуманных строках — без базы и без настроек: то, чем проверяются
     * заголовок, строки, форма и ссылки. Умолчание вида здесь то же, что у адреса, — диаграмма
     * (решение 126): случай, которому нужен другой вид, называет его прямо.
     *
     * @param list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}> $points
     * @param array{calendarDays: int, group: array{РабочихДат: int, НерабочихДат: int},
     *              musicians: list<array{Фамилия: string, Имя: string, Время: int, РабочиеДни: int,
     *                                    НерабочиеДни: int, БольничныеДни: int, ОтпускныеДни: int}>}|array{} $days
     *
     * @return array<string, mixed>
     */
    private static function screen(
        array $points,
        string $mode = 'svg',
        array $days = [],
        ?string $from = self::PERIOD_FROM,
        ?string $to = self::PERIOD_TO
    ): array {
        return SumController::screenData(
            self::groupRow(),
            self::range($from, $to),
            $mode,
            $points,
            $days,
            self::ADDRESS,
            $from,
            $to,
            // §16: знаки у баллов и запись даты экран читает из настроек — сюда они приходят
            // значениями, потому что настроек проверка не читает.
            self::SUM_PRECISION,
            self::DATE_FORMAT
        );
    }

    /**
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}> $points
     * @param array{calendarDays: int, group: array{РабочихДат: int, НерабочихДат: int},
     *              musicians: list<array{Фамилия: string, Имя: string, Время: int, РабочиеДни: int,
     *                                    НерабочиеДни: int, БольничныеДни: int, ОтпускныеДни: int}>}|array{} $days
     *
     * @return array<string, mixed>
     */
    private static function databaseScreen(
        array $group,
        array $points,
        string $mode,
        array $days,
        string $from,
        string $to
    ): array {
        return SumController::screenData(
            $group,
            // Границы учёта здесь ни при чём: обе даты периода приходят из запроса и в них есть.
            PeriodRange::of($from, $to, null, null, self::TODAY),
            $mode,
            $points,
            $days,
            '/sum/' . rawurlencode($group['Instrument']),
            $from,
            $to,
            // §16: то же, что на странице, — знаки у баллов и запись даты из настроек.
            self::SUM_PRECISION,
            self::DATE_FORMAT
        );
    }

    /** @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} */
    private static function groupRow(): array
    {
        return [
            'Инструмент' => 'test_group',
            'Instrument' => 'test_group',
            'Ирм' => 'Икс',
            'НормаОплаты' => null,
        ];
    }

    /**
     * Три случая, которые различает экран: честно заработанные баллы, честный ноль и человек,
     * у которого за период нет ни одной рабочей строки (баллы при этом могут быть любыми).
     *
     * @return list<array{Фамилия: string, Имя: string, Баллы: float, РабочихСтрок: int}>
     */
    private static function samplePoints(): array
    {
        return [
            ['Фамилия' => 'Иванов', 'Имя' => 'Пётр', 'Баллы' => 12.5, 'РабочихСтрок' => 7],
            ['Фамилия' => 'Петров', 'Имя' => 'Илья', 'Баллы' => 0.0, 'РабочихСтрок' => 3],
            ['Фамилия' => 'Сидоров', 'Имя' => 'Анна', 'Баллы' => -3.25, 'РабочихСтрок' => 0],
        ];
    }

    /**
     * «Дни и часы работы»: человек с часами, человек без рабочих дней (но с больничным)
     * и итог «Вся группа» — как его отдаёт PeriodRepository.
     *
     * @return array{calendarDays: int, group: array{РабочихДат: int, НерабочихДат: int},
     *               musicians: list<array{Фамилия: string, Имя: string, Время: int, РабочиеДни: int,
     *                                     НерабочиеДни: int, БольничныеДни: int, ОтпускныеДни: int}>}
     */
    private static function sampleDays(): array
    {
        return [
            'calendarDays' => 30,
            'group' => ['РабочихДат' => 12, 'НерабочихДат' => 18],
            'musicians' => [
                [
                    'Фамилия' => 'Иванов', 'Имя' => 'Пётр', 'Время' => 300,
                    'РабочиеДни' => 5, 'НерабочиеДни' => 25, 'БольничныеДни' => 0, 'ОтпускныеДни' => 2,
                ],
                [
                    'Фамилия' => 'Сидоров', 'Имя' => 'Анна', 'Время' => 0,
                    'РабочиеДни' => 0, 'НерабочиеДни' => 30, 'БольничныеДни' => 3, 'ОтпускныеДни' => 0,
                ],
            ],
        ];
    }

    /** Шаблон с помощниками e/url/asset: в вебе их подключает точка входа, в проверках — этот вызов. */
    private static function view(): View
    {
        require_once dirname(__DIR__, 2) . '/src/Support/View/helpers.php';

        return new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);
    }

    /**
     * Разметка целиком: шаблон страницы и, если открыта диаграмма, шаблон картинки — так же, как
     * это делает SumController. Разметку собирают настоящие шаблоны: проверка не переписывает их
     * своими словами, иначе она проверяла бы себя.
     *
     * @param array<string, mixed> $data
     */
    private static function render(View $view, array $data): string
    {
        $data['diagramHtml'] = $data['mode'] === 'svg'
            ? $view->renderPartial('sum/diagram.php', $data)
            : '';

        return $view->renderPartial('sum/show.php', $data);
    }

    /** Разметка одной строкой: переводы строк в шаблонах — для человека, а не для сравнения. */
    private static function flatten(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $html));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array{Фамилия: string, Имя: string, Баллы: string, Цвет: string, Нерабочий: bool}>
     */
    private static function tableRows(array $data): array
    {
        /** @var list<array{Фамилия: string, Имя: string, Баллы: string, Цвет: string, Нерабочий: bool}> $rows */
        $rows = $data['rows'];

        return $rows;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array{Фамилия: string, Имя: string, Время: string, РабочиеДни: string,
     *                    НерабочиеДни: string, БольничныеДни: string, ОтпускныеДни: string}>
     */
    private static function daysRows(array $data): array
    {
        /** @var list<array{Фамилия: string, Имя: string, Время: string, РабочиеДни: string,
         *                    НерабочиеДни: string, БольничныеДни: string, ОтпускныеДни: string}> $rows */
        $rows = $data['daysRows'];

        return $rows;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{Фамилия: string, Имя: string, Время: string, РабочиеДни: string,
     *               НерабочиеДни: string, БольничныеДни: string, ОтпускныеДни: string}|null
     */
    private static function footer(array $data): ?array
    {
        /** @var array{Фамилия: string, Имя: string, Время: string, РабочиеДни: string,
         *              НерабочиеДни: string, БольничныеДни: string, ОтпускныеДни: string}|null $footer */
        $footer = $data['footer'];

        return $footer;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{from: string, to: string}
     */
    private static function form(array $data): array
    {
        /** @var array{from: string, to: string} $form */
        $form = $data['form'];

        return $form;
    }

    /**
     * Картинка из данных экрана — то, что получает шаблон sum/diagram.php.
     *
     * @param array<string, mixed> $data
     *
     * @return array{width: string, height: string, stripHeight: string, font: string,
     *               opacity: string, radiusX: string, radiusY: string, pointerWidth: string,
     *               pointerStroke: string,
     *               rows: list<array{Название: string, Баллы: string, Цвет: string, Верх: string,
     *                                Середина: string, Точка: string, Подпись: string, X: string}>}
     */
    private static function diagram(array $data): array
    {
        /** @var array{width: string, height: string, stripHeight: string, font: string,
         *              opacity: string, radiusX: string, radiusY: string, pointerWidth: string,
         *              pointerStroke: string,
         *              rows: list<array{Название: string, Баллы: string, Цвет: string, Верх: string,
         *                               Середина: string, Точка: string, Подпись: string, X: string}>} $svg */
        $svg = $data['svg'];

        return $svg;
    }

    /**
     * Цвет по числу баллов — второй записью формулы v2 (первая — в PointsColor):
     * от серого #e0e0e0 в плюс — зелёный оттенок, в минус — красный, и дальше предела шкалы
     * цвет не меняется. Предел для этой страницы — 16 (§16, «месяцы и годы»).
     *
     * Считается от ЧИСЛА баллов и с отбрасыванием дробной части шага (в v2 — `(int)`):
     * 8 баллов при пределе 16 — это 15 шагов из 31, а не 16; проверка на готовых цветах
     * ловит именно такой сдвиг на шаг.
     */
    private static function colour(float $points, float $limit = 16.0): string
    {
        $base = 0xe0;
        $range = 0x1f;
        $steps = (int) (abs($points) * $range / $limit);

        if ($steps > $range) {
            $steps = $range;
        }

        $plus = dechex($base + $steps);
        $minus = dechex($base - $steps);

        return $points >= 0.0
            ? $minus . $plus . $minus
            : $plus . $minus . $minus;
    }

    /**
     * Место указателя по горизонтали — второй записью формулы v2: ширина полосы без двух полуосей
     * и толщины, умноженная на долю значения в разбросе, плюс полуось и половина толщины.
     *
     * У равных баллов разброса нет, и подставляются −1 и 1 — так делала v2
     * (lib/classSummaryTableSVG.php). Делить на ноль нельзя, а рисовать всем одно место
     * на узкой полосе не выйдет: указатель встанет там, куда его ставит формула, — за краем.
     */
    private static function diagramX(int $count, float $points, float $min, float $max): float
    {
        $radiusX = 31.0;
        $stroke = 4.0;

        if ($max <= $min) {
            $min = -1.0;
            $max = 1.0;
        }

        return (35.0 * $count - 2 * $radiusX - $stroke) * ($points - $min) / ($max - $min)
            + $radiusX + $stroke / 2;
    }

    /** Баллы на экране суммы — один знак (умолчание настройки display.sum_precision, §16) и запятая. */
    private static function pointsText(float $points): string
    {
        $rounded = round($points, self::SUM_PRECISION);
        $text = number_format($rounded, self::SUM_PRECISION, ',', '');

        // Ненулевой балл печатается со знаком, а у нуля на месте знака — неразрывный пробел
        // (решения 101 и 103): так писал v2 и так просил заказчик.
        if ($rounded === 0.0) {
            return self::SIGN_PLACE . $text;
        }

        // Минус приписывать нечего: он уже в самой записи number_format, и второй дал бы
        // «--3,3» — тот же урок, что и в Format::points (§12).
        return $rounded > 0.0 ? '+' . $text : $text;
    }

    /** Часы числом — два знака и запятая, как Format::hours (§6). */
    private static function hoursText(int $minutes): string
    {
        return number_format($minutes / 60, 2, ',', '');
    }

    /** Счётчик дней: ноль не печатается — пустая клетка, как в v2. */
    private static function countText(int $days): string
    {
        return $days === 0 ? '' : (string) $days;
    }

    /** Координата для разметки — два знака точкой, как PointsDiagram::num. */
    private static function numText(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    /**
     * Дата в записи экрана — дд.мм.гггг, как CalendarNames::dateNumeric.
     *
     * Запись собрана здесь, а не взята из CalendarNames: проверка повторяет правило показа своим
     * счётом, чтобы совпадение с экраном было доводом. Экрану та же запись уходит словом настройки
     * calendar.date_format (§16) — оно в аргументах SumController::screenData (DATE_FORMAT).
     */
    private static function dateNumeric(string $date): string
    {
        return implode('.', array_reverse(explode('-', $date)));
    }

    /**
     * Группа для случаев на копии — самая полная из тех, у которых есть и считаемые музыканты,
     * и занятость: так в одной группе нашётся и работавший, и ноль, и строка со статусом.
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null,
     *               Последняя: string}|null
     */
    private static function pickGroup(PDO $pdo): ?array
    {
        $statement = $pdo->prepare(
            'SELECT g.Инструмент AS Инструмент, g.Instrument AS Instrument, g.Ирм AS Ирм,'
            . ' g.НормаОплаты AS НормаОплаты,'
            . ' (SELECT COUNT(*) FROM Музыканты m'
            . '  WHERE m.Инструмент = g.Инструмент AND m.Учёт = 1) AS Считаемых,'
            . ' (SELECT COUNT(*) FROM Занятость z WHERE z.Инструмент = g.Инструмент) AS Строк,'
            . ' (SELECT MAX(z.Дата) FROM Занятость z WHERE z.Инструмент = g.Инструмент) AS Последняя'
            . ' FROM Группы g'
        );
        $statement->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $best = null;
        $bestCount = 0;
        $bestRows = 0;

        foreach ($rows as $row) {
            $count = (int) $row['Считаемых'];
            $rowCount = (int) $row['Строк'];
            $last = $row['Последняя'] === null ? '' : (string) $row['Последняя'];

            if ($count === 0 || $rowCount === 0 || $last === '') {
                continue;
            }

            // Больше считаемых музыкантов — лучше; при равном числе — та, где больше строк.
            if ($count < $bestCount || ($count === $bestCount && $rowCount <= $bestRows)) {
                continue;
            }

            $bestCount = $count;
            $bestRows = $rowCount;
            $best = [
                'Инструмент' => (string) $row['Инструмент'],
                'Instrument' => (string) $row['Instrument'],
                'Ирм' => (string) $row['Ирм'],
                'НормаОплаты' => $row['НормаОплаты'] === null ? null : (float) $row['НормаОплаты'],
                'Последняя' => $last,
            ];
        }

        return $best;
    }

    /**
     * Группа без считаемых музыкантов — на ней проверяется слово «Нет данных».
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    private static function emptyGroup(PDO $pdo): ?array
    {
        $statement = $pdo->prepare(
            'SELECT g.Инструмент AS Инструмент, g.Instrument AS Instrument, g.Ирм AS Ирм,'
            . ' g.НормаОплаты AS НормаОплаты'
            . ' FROM Группы g'
            . ' WHERE (SELECT COUNT(*) FROM Музыканты m'
            . '        WHERE m.Инструмент = g.Инструмент AND m.Учёт = 1) = 0'
            . ' ORDER BY g.Инструмент'
            . ' LIMIT 1'
        );
        $statement->execute();

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        if ($row === false) {
            return null;
        }

        return [
            'Инструмент' => (string) $row['Инструмент'],
            'Instrument' => (string) $row['Instrument'],
            'Ирм' => (string) $row['Ирм'],
            'НормаОплаты' => $row['НормаОплаты'] === null ? null : (float) $row['НормаОплаты'],
        ];
    }

    /**
     * Заводит группу без считаемых музыкантов и отдаёт её поля — или `null`, если завести не из чего.
     *
     * Строка собирается по образцу настоящей группы: колонки берутся у самой базы, а не перечислены
     * в проверке — иначе здесь завелась бы вторая копия схемы, которая стареет вместе с базой.
     * Имя своё, с номером: оно не должно совпасть ни с одной настоящей группой.
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    private static function makeEmptyGroup(PDO $pdo): ?array
    {
        $statement = $pdo->query('SELECT * FROM Группы LIMIT 1');

        if ($statement === false) {
            return null;
        }

        /** @var array<string, mixed>|false $sample */
        $sample = $statement->fetch();

        if ($sample === false) {
            return null;
        }

        $number = self::freeNumber($pdo);
        $name = self::MARK . ' ' . $number;

        $sample['Инструмент'] = $name;
        $sample['Instrument'] = 'autocheck-' . $number;
        $sample['Ирм'] = $name;

        self::insert($pdo, 'Группы', $sample);

        return [
            'Инструмент' => $name,
            'Instrument' => 'autocheck-' . $number,
            'Ирм' => $name,
            'НормаОплаты' => $sample['НормаОплаты'] === null ? null : (float) $sample['НормаОплаты'],
        ];
    }

    private static function dropGroup(PDO $pdo, string $name): void
    {
        $statement = $pdo->prepare('DELETE FROM Группы WHERE Инструмент = ?');
        $statement->execute([$name]);
    }

    /** Свободный номер для выдуманной группы: имя не должно совпасть с настоящим. */
    private static function freeNumber(PDO $pdo): int
    {
        $statement = $pdo->prepare('SELECT Инструмент FROM Группы WHERE Инструмент LIKE ?');
        $statement->execute([self::MARK . ' %']);

        /** @var array<int, mixed> $values */
        $values = $statement->fetchAll(PDO::FETCH_COLUMN);
        $taken = array_map(static fn (mixed $value): string => (string) $value, $values);

        for ($number = 1; $number <= 1000; $number++) {
            if (!in_array(self::MARK . ' ' . $number, $taken, true)) {
                return $number;
            }
        }

        throw new RuntimeException('нет свободного имени для выдуманной группы');
    }

    /**
     * Вставляет выдуманную строку по образцу: колонки берутся у самой базы, значение-счётчик
     * не задаётся — его выдаёт база.
     *
     * @param array<string, mixed> $values
     */
    private static function insert(PDO $pdo, string $table, array $values): void
    {
        $values = array_diff_key($values, array_flip(self::counters($pdo, $table)));
        $columns = array_keys($values);

        $statement = $pdo->prepare(
            'INSERT INTO ' . $table . ' (`' . implode('`, `', $columns) . '`) VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')'
        );
        $statement->execute(array_values($values));
    }

    /**
     * Колонки-счётчики таблицы: их значение база выдаёт сама, в выдуманной строке их не задают.
     *
     * @return list<string>
     */
    private static function counters(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare(
            'SELECT COLUMN_NAME AS Колонка FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA LIKE ?'
        );
        $statement->execute([$table, '%auto_increment%']);

        $columns = [];
        foreach ($statement->fetchAll() as $row) {
            $columns[] = (string) $row['Колонка'];
        }

        return $columns;
    }

    /**
     * Считаемые музыканты группы — свои запросом, а не через имена из ответа.
     *
     * @return list<string>
     */
    private static function accountedMusicians(PDO $pdo, string $instrument): array
    {
        $statement = $pdo->prepare(
            'SELECT m.Фамилия AS Фамилия, m.Имя AS Имя'
            . ' FROM Музыканты m'
            . ' WHERE m.Инструмент = ? AND m.Учёт = 1'
        );
        $statement->execute([$instrument]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return self::namesOf($rows);
    }

    /**
     * Кто за период работал — те, у кого есть хотя бы одна строка занятости (Учёт = 1):
     * именно их показывает режим «дни и часы работы».
     *
     * @return list<string>
     */
    private static function workedMusicians(PDO $pdo, string $instrument, string $from, string $to): array
    {
        $statement = $pdo->prepare(
            'SELECT DISTINCT z.Фамилия AS Фамилия, z.Имя AS Имя'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m'
            . '  ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' WHERE z.Инструмент = ? AND m.Учёт = 1 AND z.Дата BETWEEN ? AND ?'
        );
        $statement->execute([$instrument, $from, $to]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return self::namesOf($rows);
    }

    /** Сколько разных дат группа работала за период — итог «Вся группа» по рабочим дням. */
    private static function workingDates(PDO $pdo, string $instrument, string $from, string $to): int
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(DISTINCT z.Дата) AS Дат'
            . ' FROM Занятость z'
            . ' JOIN Музыканты m'
            . '  ON m.Фамилия = z.Фамилия AND m.Имя = z.Имя AND m.Инструмент = z.Инструмент'
            . ' WHERE z.Инструмент = ? AND m.Учёт = 1 AND z.Дата BETWEEN ? AND ?'
        );
        $statement->execute([$instrument, $from, $to]);

        return (int) $statement->fetchColumn();
    }

    /** Число календарных дней периода включительно — своё, через разницу дат. */
    private static function calendarDays(string $from, string $to): int
    {
        $start = new DateTimeImmutable($from);
        $end = new DateTimeImmutable($to);

        return (int) $start->diff($end)->format('%a') + 1;
    }

    /** Первое число месяца, в который попадает дата. */
    private static function monthStart(string $date): string
    {
        return substr($date, 0, 8) . '01';
    }

    /** Последнее число месяца, начатого этой датой. */
    private static function monthEnd(string $from): string
    {
        return date('Y-m-t', (int) strtotime($from));
    }

    /**
     * «Фамилия Имя» по возрастанию — так два списка сравниваются независимо от порядка строк в базе.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function namesOf(array $rows): array
    {
        $names = [];

        foreach ($rows as $row) {
            $names[] = (string) $row['Фамилия'] . ' ' . (string) $row['Имя'];
        }

        sort($names);

        return $names;
    }

    /**
     * Что не сошлось — первыми пятью строками: расхождений может быть столько же, сколько строк
     * в месяце, и повторять его целиком в отчёте незачем.
     *
     * @param list<string> $problems
     * @return list<string>
     */
    private static function first(array $problems): array
    {
        if (count($problems) <= self::SHOWN_PROBLEMS) {
            return $problems;
        }

        $rest = array_slice($problems, self::SHOWN_PROBLEMS);

        return array_merge(
            array_slice($problems, 0, self::SHOWN_PROBLEMS),
            ['…и ещё ' . count($rest) . ' расхождений']
        );
    }
}
