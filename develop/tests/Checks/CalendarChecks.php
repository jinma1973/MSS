<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Day\DayState;
use App\Domain\Day\MonthGrid;
use App\Infrastructure\Database\DayRepository;
use App\Tests\Support\CheckRunner;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Проверки календаря месяца и состояний дня: шаг 4 плана (sql-layer/11), записка §4 и §5.
 *
 * Сетка и состояния — чистый PHP: они зависят от первого дня недели, от сегодняшней даты
 * и от порога «нет данных», но не от базы. Ожидание для сетки считается здесь заново — через
 * date и strtotime, — а не берётся из класса: проверка, которая повторяет арифметику кода,
 * остаётся зелёной при любой ошибке в этой арифметике. Состояния же называются прямо
 * (`DayState::of()` против константы): пересчитывать их тут вторым способом значило бы завести
 * второе правило, а его у нас нет — своё правило состояния есть только у проверок экрана дня
 * (`DayScreenChecks::state()`), и там оно нужно, чтобы сверять с ним разметку. Отдельным
 * случаем проверяется граница «пятый день назад»: на единицу здесь ошибиться проще всего,
 * и в v2 правило было записано как «сегодня минус порог >= дата».
 *
 * Третья группа — календарь в базе. Здесь два чтения (строки «Дни» и занятость по дням)
 * сверяются не сами с собой, а с тем, что покажет экран дня: он читает день своим путём.
 * В этом и смысл §5 — в v2 календарь занятость не смотрел вовсе, и состояния календаря
 * с экраном дня могли расходиться.
 *
 * Группа и месяц выбираются по данным (решение 32), а не по названию: берётся группа с наибольшим
 * числом дней и её самый полный месяц. Если данных для сверки нет вовсе, случай пропускается
 * с причиной, а не считается пройденным. Чего не хватает именно случаю — группы без дней или
 * занятости без строки дня, — проверка заводит сама и убирает за собой: выдуманная группа иначе
 * попала бы в список групп на главной странице. Не завелось (не нашлось образца строки или
 * человека) — случай пропускается с причиной, как раньше.
 */
final class CalendarChecks
{
    /** Начало имени выдуманной группы: по нему же она потом и убирается. */
    private const MARK = 'Автопроверка';

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        self::grid($runner);
        self::states($runner);

        $runner->group('Календарь месяца в базе');

        if ($pdo === null) {
            $runner->skip('Календарь месяца', 'нет соединения с базой: проверяется там, где доступна копия vh42745_1');

            return;
        }

        try {
            self::database($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Календарь месяца', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    private static function grid(CheckRunner $runner): void
    {
        $runner->group('Сетка месяца');

        // 1 декабря 2026 — вторник: с понедельника впереди одна клетка (30 ноября), с воскресенья
        // две (29 и 30 ноября). Ожидание считается через strtotime, а не тем же вычитанием.
        $runner->assertSame(
            date('Y-m-d', (int) strtotime('2026-12-01 -1 day')),
            MonthGrid::cells('2026-12', 1)[0]['Дата'],
            'с понедельника декабрь 2026 начинается клеткой 30 ноября'
        );
        $runner->assertSame(
            date('Y-m-d', (int) strtotime('2026-12-01 -2 days')),
            MonthGrid::cells('2026-12', 7)[0]['Дата'],
            'с воскресенья тот же месяц начинается клеткой 29 ноября'
        );

        // 1 клетка хвоста + 31 число = 32, добрано до 35: пять недель.
        $runner->assertSame(35, count(MonthGrid::cells('2026-12', 1)), 'в декабре 2026 — 35 клеток');
        $runner->assertSame(42, count(MonthGrid::cells('2026-08', 1)), 'в августе 2026 — 42 клетки: шесть недель');
        $runner->assertSame(
            28,
            count(MonthGrid::cells('2027-02', 1)),
            'февраль 2027 начался с понедельника: ровно 28 клеток, хвостов нет'
        );

        $runner->assertSame(
            29,
            self::inMonth(MonthGrid::cells('2024-02', 1)),
            'в феврале 2024 — 29 чисел месяца: високосный год'
        );
        $runner->assertSame(
            28,
            self::inMonth(MonthGrid::cells('2027-02', 1)),
            'в феврале 2027 — 28 чисел месяца'
        );

        // Сплошной проход: все месяцы четырёх лет и оба конца настройки первого дня недели.
        $bad = [];
        $cases = 0;

        foreach (['2024', '2025', '2026', '2027'] as $year) {
            for ($number = 1; $number <= 12; $number++) {
                $month = $year . '-' . str_pad((string) $number, 2, '0', STR_PAD_LEFT);
                $days = (int) date('t', (int) strtotime($month . '-01'));

                foreach ([MonthGrid::MIN_WEEK_FIRST_DAY, MonthGrid::MAX_WEEK_FIRST_DAY] as $weekFirstDay) {
                    $cases++;
                    $cells = MonthGrid::cells($month, $weekFirstDay);

                    if (count($cells) % 7 !== 0) {
                        $bad[] = $month . '/' . $weekFirstDay . ': длина не кратна семи';
                    }
                    if (count($cells) > MonthGrid::MAX_CELLS) {
                        $bad[] = $month . '/' . $weekFirstDay . ': клеток больше 42';
                    }
                    if ((int) self::at($cells[0]['Дата'])->format('N') !== $weekFirstDay) {
                        $bad[] = $month . '/' . $weekFirstDay . ': первая клетка не попала на заданный день недели';
                    }

                    // Клетки идут подряд, ровно сутками, а числа месяца — 1-е, 2-е, … последнее.
                    $numbers = [];
                    $previous = null;

                    foreach ($cells as $cell) {
                        $date = $cell['Дата'];

                        if ($cell['ВМесяце']) {
                            $numbers[] = (int) self::at($date)->format('j');
                        }
                        if ($previous !== null && self::at($date)->getTimestamp() - self::at($previous)->getTimestamp() !== 86400) {
                            $bad[] = $month . '/' . $weekFirstDay . ': клетки идут не подряд';
                        }

                        $previous = $date;
                    }

                    if ($numbers !== range(1, $days)) {
                        $bad[] = $month . '/' . $weekFirstDay . ': числа месяца идут не подряд или их не ' . $days;
                    }
                }
            }
        }

        $runner->assertSame(
            '',
            implode(' | ', $bad),
            'сетка ' . $cases . ' случаев (2024–2027, первый день недели 1 и 7): длина кратна семи и не больше 42,'
            . ' клетки подряд, все числа месяца на месте и первая клетка — заданный день недели'
        );

        $runner->assertTrue(MonthGrid::isMonth('2026-12'), 'месяц из адреса принимается: «2026-12»');
        $runner->assertTrue(!MonthGrid::isMonth('2026-1'), '«2026-1» не принимается: номер месяца всегда двумя цифрами');
        $runner->assertTrue(!MonthGrid::isMonth('2026-13'), '«2026-13» не принимается: месяца 13 не бывает');
        $runner->assertTrue(!MonthGrid::isMonth('декабрь 2026'), 'месяц словами не принимается');

        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): array => MonthGrid::cells('2026-13', 1),
            'несуществующий месяц — ошибка кода, а не пустая сетка'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): array => MonthGrid::cells('2026-1', 1),
            'месяц одной цифрой — ошибка кода'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): array => MonthGrid::cells('2026-12', 0),
            'первый день недели 0 — ошибка кода'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): array => MonthGrid::cells('2026-12', 8),
            'первый день недели 8 — ошибка кода'
        );
    }

    private static function states(CheckRunner $runner): void
    {
        $runner->group('Состояние дня');

        $today = '2026-12-03';
        $threshold = 5;
        $firstDate = '2018-08-27';

        $paid = DayState::of(true, 350.0, '2026-12-01', $today, $threshold, $firstDate);
        $runner->assertSame(DayState::PAID, $paid, 'день с работой и нормой — оплаченный рабочий день');
        $runner->assertSame('Рабочий день', DayState::label($paid), 'подпись оплаченного дня в календаре');
        $runner->assertSame('day_paid', DayState::cssClass($paid), 'класс оплаченного дня');
        $runner->assertNull(DayState::screenLabel($paid), 'на экране дня рабочий день слова о состоянии не получает');

        $working = DayState::of(true, null, '2026-12-01', $today, $threshold, $firstDate);
        $runner->assertSame(DayState::WORKING, $working, 'день с работой без нормы — рабочий день');
        $runner->assertSame('', DayState::cssClass($working), 'у рабочего дня своего класса нет, как и в v2');
        $runner->assertSame(
            DayState::WORKING,
            DayState::of(true, 0.0, '2026-12-01', $today, $threshold, $firstDate),
            'норма 0 — оплаты нет: день рабочий, а не оплаченный'
        );

        // Граница порога: третий день месяца минус пять дней — 28 ноября. В v2 правило было
        // «сегодня минус 5 >= дата», то есть выходным становился и сам пятый день назад.
        $runner->assertSame(
            DayState::DAY_OFF,
            DayState::of(false, null, '2026-11-28', $today, $threshold, $firstDate),
            'ровно на границе (пятый день назад) пустой день — выходной, как в v2'
        );
        $runner->assertSame(
            DayState::NO_DATA,
            DayState::of(false, null, '2026-11-29', $today, $threshold, $firstDate),
            'на день ближе к сегодняшнему — уже «Нет данных»'
        );
        $runner->assertSame(
            DayState::DAY_OFF,
            DayState::of(false, null, $today, $today, 0, $firstDate),
            'при пороге 0 пустым выходным становится и сегодняшний день'
        );
        $runner->assertSame(
            DayState::NO_DATA,
            DayState::of(false, null, $today, $today, $threshold, $firstDate),
            'сегодняшний пустой день — «Нет данных»: день ещё не прошёл'
        );

        $runner->assertSame('Выходной день', DayState::label(DayState::DAY_OFF), 'подпись выходного дня в календаре');
        $runner->assertSame('Нет данных', DayState::label(DayState::NO_DATA), 'подпись «данных нет» в календаре');
        $runner->assertSame('Выходной день', DayState::screenLabel(DayState::DAY_OFF), 'выходной день — слово и на экране дня');
        $runner->assertSame('Нет данных', DayState::screenLabel(DayState::NO_DATA), '«данных нет» — слово и на экране дня');

        // Будущая дата без записей — «вне учёта», тем же приглушённым классом, что и дата до начала
        // учёта: так красил v2, и это решение 113. День с записями остаётся рабочим и в будущем.
        $future = DayState::of(false, null, '2027-01-15', $today, $threshold, $firstDate);
        $runner->assertSame(
            DayState::OUT_OF_RANGE,
            $future,
            'будущая дата без записей — «вне учёта», как в v2'
        );
        $runner->assertNull(DayState::label($future), 'будущая дата подписи не получает: клетка приглушена');
        $runner->assertSame(
            'out_of_range_date',
            DayState::cssClass($future),
            'класс будущей даты — тот же оливковый, что у даты до начала учёта'
        );
        $runner->assertSame(
            'Нет данных',
            DayState::screenLabel($future),
            'на экране дня будущая дата читается как «Нет данных»'
        );
        $runner->assertSame(
            DayState::PAID,
            DayState::of(true, 350.0, '2027-01-15', $today, $threshold, $firstDate),
            'будущая дата с записями — обычный оплаченный день: работа сильнее календаря'
        );
        $runner->assertSame(
            DayState::WORKING,
            DayState::of(true, null, '2027-01-15', $today, $threshold, $firstDate),
            'будущая дата с записями и без нормы — рабочий день, а не «вне учёта»'
        );

        $before = DayState::of(false, null, '2018-08-26', '2018-09-05', $threshold, $firstDate);
        $runner->assertSame(DayState::OUT_OF_RANGE, $before, 'дата раньше первой даты группы — «вне учёта»');
        $runner->assertNull(DayState::label($before), 'в клетке календаря такая дата подписи не получает');
        $runner->assertSame('out_of_range_date', DayState::cssClass($before), 'класс приглушённой даты — как в v2');
        $runner->assertSame('Нет данных', DayState::screenLabel($before), 'на экране дня та же дата читается как «Нет данных»');

        // Группа без дней: границ учёта нет, поэтому «вне учёта» не наступает ни для одной даты.
        $runner->assertSame(
            DayState::NO_DATA,
            DayState::of(false, null, '2018-08-26', '2018-08-27', 5, null),
            'у группы без дней свежая дата — «Нет данных», а не «вне учёта»'
        );
        $runner->assertSame(
            DayState::DAY_OFF,
            DayState::of(false, null, '2018-08-26', '2018-09-05', $threshold, null),
            'у группы без дней давняя дата — выходной, а не «вне учёта»'
        );

        $wrong = [];
        foreach (
            [
                '2018-08-26', '2018-08-27', '2018-08-28', '2026-11-27', '2026-11-28', '2026-11-29',
                $today, '2026-12-04', '2027-06-01',
            ] as $date
        ) {
            $state = DayState::of(false, null, $date, $today, $threshold, $firstDate);

            if ($state === DayState::OUT_OF_RANGE && $date >= $firstDate && $date <= $today) {
                $wrong[] = $date . ': вне учёта внутри учёта';
            }
            if ($state === DayState::PAID || $state === DayState::WORKING) {
                $wrong[] = $date . ': рабочий день без работы';
            }
        }
        $runner->assertSame(
            '',
            implode(' | ', $wrong),
            'пустой день «вне учёта» бывает только раньше первой даты группы или позже сегодняшней:'
            . ' состояния не пересекаются'
        );

        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): string => DayState::of(false, null, '01.12.2026', $today, 5, null),
            'дата не в формате ГГГГ-ММ-ДД — ошибка кода'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): string => DayState::of(false, null, '2026-02-30', $today, 5, null),
            '30 февраля не бывает — ошибка кода'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): string => DayState::of(false, null, $today, $today, -1, null),
            'отрицательный порог «нет данных» — ошибка кода'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): string => DayState::of(false, null, $today, $today, 5, '27.08.2018'),
            'первая дата группы проверяется тем же правилом'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): ?string => DayState::label('праздник'),
            'неизвестное состояние дня в подписи — ошибка кода'
        );
        $runner->assertThrows(
            InvalidArgumentException::class,
            static fn (): string => DayState::cssClass('праздник'),
            'неизвестное состояние дня в классе — ошибка кода'
        );
    }

    private static function database(CheckRunner $runner, PDO $pdo): void
    {
        $repository = new DayRepository($pdo);
        $instrument = self::text(
            $pdo,
            'SELECT Инструмент FROM Дни GROUP BY Инструмент ORDER BY COUNT(*) DESC LIMIT 1'
        );

        if ($instrument === 'NULL') {
            $runner->skip('Календарь месяца', 'в таблице Дни нет строк — сверять нечего');

            return;
        }

        $month = self::text(
            $pdo,
            "SELECT DATE_FORMAT(Дата, '%Y-%m') AS Месяц FROM Дни WHERE Инструмент = ?"
            . ' GROUP BY Месяц ORDER BY COUNT(*) DESC LIMIT 1',
            [$instrument]
        );

        if (!MonthGrid::isMonth($month)) {
            $runner->fail('Календарь месяца', 'у группы «' . $instrument . '» не нашлось месяца с днями');

            return;
        }

        $cells = MonthGrid::cells($month, 1);
        $from = $cells[0]['Дата'];
        $to = $cells[count($cells) - 1]['Дата'];
        $calendar = $repository->calendar($instrument, $from, $to);

        // Ожидание — экран дня: он читает день своим запросом (dayForView), а не тем же, что
        // календарь. Совпадение и есть обещание §5: рабочий день у календаря и на экране дня —
        // это один и тот же день.
        $workedByDay = [];
        $workedByCalendar = [];
        $normDiffers = [];

        foreach ($cells as $cell) {
            $date = $cell['Дата'];

            if ($repository->dayForView($instrument, $date) !== []) {
                $workedByDay[] = $date;
            }
            if (($calendar[$date]['Строк'] ?? 0) > 0) {
                $workedByCalendar[] = $date;
            }

            $row = $repository->dayRow($instrument, $date);
            $inCalendar = $calendar[$date]['НормаОплаты'] ?? null;
            $inDay = $row === null ? null : self::norm($row['НормаОплаты'] ?? null);

            if ($inCalendar !== $inDay) {
                $normDiffers[] = $date;
            }
        }

        $runner->assertTrue(
            $workedByDay !== [],
            'в месяце «' . $month . '» группы «' . $instrument . '» есть рабочие дни: сравнение было не с пустым списком'
        );
        $runner->assertSame(
            implode(' ', $workedByDay),
            implode(' ', $workedByCalendar),
            'рабочие дни месяца по календарю и на экране дня (' . $month . ', «' . $instrument . '») — одни и те же'
        );
        $runner->assertSame(
            '',
            implode(' | ', $normDiffers),
            'норма оплаты в календаре сходится со строкой дня на всех ' . count($cells) . ' клетках месяца'
        );

        // Обе даты — из дня и из занятости — на месте и по возрастанию: ожидание собрано
        // отдельным запросом с UNION, а не тем же кодом, что в репозитории.
        $dates = self::column(
            $pdo,
            'SELECT Дата FROM Дни WHERE Инструмент = ? AND Дата BETWEEN ? AND ?'
            . ' UNION SELECT z.Дата FROM Занятость z'
            . ' JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE z.Инструмент = ? AND z.Дата BETWEEN ? AND ?',
            [$instrument, $from, $to, $instrument, $from, $to]
        );
        $keys = array_map(static fn (int|string $key): string => (string) $key, array_keys($calendar));

        $runner->assertSame(
            implode(' ', $dates),
            implode(' ', $keys),
            'календарь не теряет и не выдумывает дни: даты из строки дня и из занятости на месте, порядок по возрастанию'
        );
        $runner->assertTrue(
            $keys !== [] && $keys[0] >= $from && $keys[count($keys) - 1] <= $to,
            'календарь отвечает только про свой диапазон: с ' . $from . ' по ' . $to
        );

        // Группа без дней: календарь у неё пуст, а не «все даты вне учёта».
        $emptyGroup = self::text(
            $pdo,
            'SELECT Инструмент FROM Группы WHERE Инструмент NOT IN (SELECT Инструмент FROM Дни)'
            . ' ORDER BY Инструмент LIMIT 1'
        );
        $madeGroup = false;

        if ($emptyGroup === 'NULL') {
            $emptyGroup = self::makeGroup($pdo);
            $madeGroup = $emptyGroup !== 'NULL';
        }

        try {
            if ($emptyGroup === 'NULL') {
                $runner->skip(
                    'Календарь группы без дней',
                    'в базе нет группы без строк в Дни, и завести её не удалось: в таблице «Группы» нет ни одной строки-образца'
                );
            } else {
                $runner->assertSame(
                    [],
                    $repository->calendar($emptyGroup, $from, $to),
                    'у группы без дней календарь пуст: состояний «вне учёта» нет ни у одной даты'
                );
            }
        } finally {
            if ($madeGroup) {
                self::dropGroup($pdo, $emptyGroup);
            }
        }

        $runner->assertSame(
            [],
            $repository->calendar('такой-группы-нет', $from, $to),
            'у неизвестной группы календарь тоже пуст'
        );

        // Занятость без строки в «Дни»: экран дня её не покажет (соединение с Дни), и календарь
        // не должен называть такой день рабочим — иначе состояния разойдутся снова, как в v2.
        // Такой строки в копии может не быть — тогда её заводит сама проверка и убирает за собой.
        $madeOrphan = self::makeOrphan($pdo, $from, $to);
        $orphans = self::count(
            $pdo,
            'SELECT COUNT(*) FROM Занятость z'
            . ' LEFT JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
            . ' WHERE d.Дата IS NULL'
        );

        try {
            if ($orphans === 0) {
                $runner->skip(
                    'Занятость без строки дня',
                    'таких строк в базе нет, и завести её не из чего: в проверяемом месяце нет пары'
                    . ' «дата с занятостью — человек, у которого в этот день строки дня нет»'
                );

                return;
            }

            $orphan = self::first(
                $pdo,
                'SELECT z.Дата AS Дата, z.Инструмент AS Инструмент FROM Занятость z'
                . ' LEFT JOIN Дни d ON d.Дата = z.Дата AND d.Инструмент = z.Инструмент'
                . ' WHERE d.Дата IS NULL AND z.Дата BETWEEN ? AND ?'
                . ' ORDER BY z.Дата LIMIT 1',
                [$from, $to]
            );

            if ($orphan === []) {
                $runner->skip(
                    'Занятость без строки дня',
                    'такие строки есть (' . $orphans . '), но ни одна не попала в проверяемый месяц:'
                    . ' день с занятостью без строки в «Дни» рабочим не считается'
                );

                return;
            }

            // Сверяется календарь той группы, чья это строка: у соседней группы свой календарь,
            // и её ответ про чужую дату ничего не доказывает.
            $orphanCalendar = $repository->calendar((string) $orphan['Инструмент'], $from, $to);

            $runner->assertSame(
                0,
                $orphanCalendar[(string) $orphan['Дата']]['Строк'] ?? 0,
                'день с занятостью без строки в «Дни» рабочим не считается: экран дня его не показывает'
            );
        } finally {
            if ($madeOrphan !== []) {
                self::dropOrphan($pdo, $madeOrphan);
            }
        }
    }

    /**
     * @param list<array{Дата: string, ВМесяце: bool}> $cells
     */
    private static function inMonth(array $cells): int
    {
        return count(array_filter($cells, static fn (array $cell): bool => $cell['ВМесяце']));
    }

    private static function at(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    /**
     * Норма из базы по правилу решения 121: ноль (и меньше) — это «нормы нет», то есть `NULL`.
     *
     * Своим счётом, а не зовом DayRepository: проверка, которая зовёт тот же класс, что и страница,
     * повторила бы его ответ и осталась бы зелёной при любой ошибке в нём. Правило записано здесь
     * заново, и клетка календаря сверяется с ним, а не с тем, что вернул репозиторий.
     */
    private static function norm(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $norm = (float) $value;

        return $norm > 0.0 ? $norm : null;
    }

    /**
     * @param list<string> $params
     */
    private static function count(PDO $pdo, string $sql, array $params = []): int
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        return (int) $statement->fetchColumn();
    }

    /**
     * @param list<string> $params
     */
    private static function text(PDO $pdo, string $sql, array $params = []): string
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        /** @var mixed $value */
        $value = $statement->fetchColumn();

        return $value === null || $value === false ? 'NULL' : (string) $value;
    }

    /**
     * @param list<string> $params
     *
     * @return list<string>
     */
    private static function column(PDO $pdo, string $sql, array $params = []): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        /** @var array<int, mixed> $values */
        $values = $statement->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn (mixed $value): string => (string) $value, $values);
    }

    /**
     * @param list<string> $params
     *
     * @return array<string, mixed>
     */
    private static function first(PDO $pdo, string $sql, array $params = []): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row === false ? [] : $row;
    }

    // ── Выдуманные строки: только на время случая ────────────────────────────────────────────

    /**
     * Заводит группу без строк в «Дни» и отдаёт её имя — или `NULL`, если завести не из чего.
     *
     * Строка собирается по образцу настоящей: колонки берутся у самой базы, а не перечислены
     * в проверке — иначе здесь завелась бы вторая копия схемы, которая стареет вместе с базой.
     */
    private static function makeGroup(PDO $pdo): string
    {
        $sample = self::first($pdo, 'SELECT * FROM Группы LIMIT 1');

        if ($sample === []) {
            return 'NULL';
        }

        $number = self::freeNumber($pdo);
        $name = self::MARK . ' ' . $number;

        $sample['Инструмент'] = $name;
        $sample['Instrument'] = 'autocheck-' . $number;
        $sample['Ирм'] = $name;

        self::insert($pdo, 'Группы', $sample);

        return $name;
    }

    private static function dropGroup(PDO $pdo, string $name): void
    {
        $statement = $pdo->prepare('DELETE FROM Группы WHERE Инструмент = ?');
        $statement->execute([$name]);
    }

    /** Свободный номер для выдуманной группы: имя не должно совпасть с настоящим. */
    private static function freeNumber(PDO $pdo): int
    {
        $taken = self::column($pdo, 'SELECT Инструмент FROM Группы WHERE Инструмент LIKE ?', [self::MARK . ' %']);

        for ($number = 1; $number <= 1000; $number++) {
            if (!in_array(self::MARK . ' ' . $number, $taken, true)) {
                return $number;
            }
        }

        throw new RuntimeException('нет свободного имени для выдуманной группы');
    }

    /**
     * Заводит занятость без строки дня — на ней проверяется, что такой день рабочим не считается.
     *
     * Человек берётся настоящий и из своей же группы: подмена имени сделала бы случай недоказуемым
     * — строка не считалась бы рабочей по чужой причине, и вопрос остался бы открытым. Отличается
     * она одним: дня, в который она попала, в «Дни» нет.
     *
     * @return array{Дата: string, Фамилия: string, Имя: string, Инструмент: string}|array{}
     */
    private static function makeOrphan(PDO $pdo, string $from, string $to): array
    {
        $who = self::first(
            $pdo,
            'SELECT c.Дата AS Дата, m.Фамилия AS Фамилия, m.Имя AS Имя, m.Инструмент AS Инструмент'
            . ' FROM (SELECT DISTINCT Дата FROM Занятость WHERE Дата BETWEEN ? AND ?) c'
            . ' JOIN Музыканты m ON m.Учёт = 1'
            . ' LEFT JOIN Дни d ON d.Дата = c.Дата AND d.Инструмент = m.Инструмент'
            . ' LEFT JOIN Занятость z ON z.Дата = c.Дата AND z.Фамилия = m.Фамилия'
            . ' AND z.Имя = m.Имя AND z.Инструмент = m.Инструмент'
            . ' WHERE d.Дата IS NULL AND z.Дата IS NULL'
            . ' ORDER BY c.Дата, m.Инструмент LIMIT 1',
            [$from, $to]
        );
        $sample = self::first($pdo, 'SELECT * FROM Занятость LIMIT 1');

        if ($who === [] || $sample === []) {
            return [];
        }

        $orphan = [
            'Дата' => (string) $who['Дата'],
            'Фамилия' => (string) $who['Фамилия'],
            'Имя' => (string) $who['Имя'],
            'Инструмент' => (string) $who['Инструмент'],
        ];

        self::insert($pdo, 'Занятость', $orphan + $sample);

        return $orphan;
    }

    /**
     * @param array{Дата: string, Фамилия: string, Имя: string, Инструмент: string} $orphan
     */
    private static function dropOrphan(PDO $pdo, array $orphan): void
    {
        $statement = $pdo->prepare(
            'DELETE FROM Занятость WHERE Дата = ? AND Фамилия = ? AND Имя = ? AND Инструмент = ?'
        );
        $statement->execute([$orphan['Дата'], $orphan['Фамилия'], $orphan['Имя'], $orphan['Инструмент']]);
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
        return self::column(
            $pdo,
            'SELECT COLUMN_NAME AS Колонка FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND EXTRA LIKE ?',
            [$table, '%auto_increment%']
        );
    }
}
