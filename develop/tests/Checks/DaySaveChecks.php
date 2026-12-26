<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Day\DayDraft;
use App\Domain\Day\DaySave;
use App\Infrastructure\Database\DayRepository;
use App\Infrastructure\Database\DayWriter;
use App\Infrastructure\Database\MusicianRepository;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use Pdo;
use RuntimeException;
use Throwable;

/**
 * Проверки записи дня: шаг 7 плана (sql-layer/11), записка §10 и sql-layer/10 и 12.
 *
 * Запись дня — единственное место, куда страница что-то пишет, поэтому проверяется она
 * с трёх сторон: что разобрано из формы (`DaySave`), что сказано человеку (слово на экране дня)
 * и что в самом деле легло в базу (`DayWriter`).
 *
 * Правила записаны здесь ЗАНОВО — своим счётом и своими словами: сколько минут в 22:25, что
 * при 24 часах минут быть не может, что пустая норма — это NULL, а не ноль, что день без работы
 * не пишется вовсе. Проверка, которая зовёт DaySave и повторяет его ответ, осталась бы зелёной
 * при любой ошибке в нём; проверка, которая повторяет правило, ломается вместе с ним.
 *
 * Предел денег проверка задаёт себе числом (таким же, как умолчание настройки, решение 122):
 * правилу всё равно, откуда пришло число, — а что оно доходит до формы из настроек, сторожат
 * `DayEditChecks` и `SettingsChecks`.
 *
 * Последняя группа пишет в базу по-настоящему — и убирает за собой. Без этого запись нельзя
 * проверить честно: «ничего не сломалось» видно только по строкам, которые появились, и по
 * отмене, после которой их не осталось вовсе. Дни для проверки взяты за 1899 год: таких дат
 * в копии не бывает, и вместо чужого дня берётся пустое место. Уборка делается в конце и в любом
 * случае — даже если проверка упала: база копии остаётся такой, какой была до прогона.
 *
 * Без соединения все случаи, кроме записи, выполняются, а запись честно помечается пропущенной:
 * страница /_tests должна открываться и там, где базы нет.
 */
final class DaySaveChecks
{
    /** Сколько знаков помещается в колонку комментария — число сказано здесь заново. */
    private const COMMENT_LIMIT = 300;

    /**
     * Шаг минут — из настройки input.minute_step (§16), здесь он задан числом: проверка чистая.
     */
    private const MINUTE_STEP = 5;

    /**
     * Предел денег — из настройки input.money_limit (§16, решение 122), и здесь он тоже задан числом:
     * проверка чистая, а с базой не связана. Умолчание взято то же: 10000.
     */
    private const MONEY_LIMIT = 10000;

    /** Статусы группы для выдуманных случаев: четыре слова из «Статусы», кроме «На гастролях». */
    private const STATUSES = ['ОК', 'На больничном', 'В отпуске'];

    /** Работающий статус — то же слово, что в v2 и в формуле баллов. */
    private const WORKING = 'ОК';

    /**
     * Музыканты группы для выдуманных случаев: один считается в среднем, другой нет.
     */
    private const MUSICIANS = [
        ['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Статус' => 'ОК', 'Учёт' => 1],
        ['Фамилия' => 'Петров', 'Имя' => 'Пётр', 'Статус' => 'В отпуске', 'Учёт' => 0],
    ];

    /**
     * Дни, которых в копии не бывает: 1899 год в базе не встречается. Первый — запись
     * и обнуление, второй — отмена при беде.
     */
    private const WRITE_DATE = '1899-12-31';
    private const FAIL_DATE = '1899-12-30';

    public static function run(CheckRunner $runner, ?Pdo $pdo): void
    {
        self::form($runner);

        try {
            self::flash($runner);
        } catch (Throwable $e) {
            $runner->fail('Слово о записи на экране дня', 'экран дня не собран: ' . $e->getMessage());
        }

        if ($pdo === null) {
            $runner->group('Сохранение дня: запись в базу');
            $runner->skip('Запись дня в копию', 'нет соединения с базой');

            return;
        }

        try {
            self::base($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Запись дня в копию', 'запись не проверена: ' . $e->getMessage());
        }
    }

    /**
     * Что понято из формы: времена, оплата, норма и все находки.
     */
    private static function form(CheckRunner $runner): void
    {
        $runner->group('Сохранение дня: разбор формы');

        // Правильная форма: время из часов и минут, оплата числом, норма числом, день рабочий
        // и оплаченный. Норма здесь есть потому, что день оплаченный: с шага 2 без неё (решения
        // 121 и 123) та же форма дала бы находку, и проверять её отдельным случаем ниже.
        $draft = self::draft([self::row()], '1000');
        $runner->assertSame([], $draft->errors(), 'правильная форма — без находок');
        $runner->assertSame(true, $draft->worked(), 'кто-то работал');
        $runner->assertSame(true, $draft->paid(), 'кому-то заплатили');
        $runner->assertSame(
            [['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Статус' => 'ОК', 'Время' => 1345, 'Оплата' => 5000]],
            $draft->writeRows(),
            '22 ч 25 мин — 1345 минут, оплата — числом'
        );

        // Норма: целое число рублей (решение 122), и напечатанное возвращается в форму как есть.
        $draft = self::draft([self::row()], '1000');
        $runner->assertSame(1000.0, $draft->norm(), 'норма — целое число рублей');
        $runner->assertSame('1000', $draft->normText(), 'норма возвращается в форму как напечатана');

        // Дробь нормой дня больше не является: «1000,50» — находка, а не 1000,5 (решение 122).
        // Слово ошибки с шага 2 — «больше нуля» (решение 121): одной норме — одно правило.
        $draft = self::draft([self::row()], '1000,50');
        $runner->assertSame(
            ['Норма оплаты — целое число больше нуля, но меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'дробная норма — находка'
        );
        $runner->assertNull($draft->norm(), 'норма с находкой не сохраняется');

        // Пустое поле нормы там, где кому-то заплатили, — находка (решение 121): день, за который
        // заплатили, обязан быть посчитан по норме. Слово у пустого поля и у негодного числа одно:
        // правило одно, и человеку нужно назвать норму, а не разбираться, какая из двух бед у него в поле.
        $draft = self::draft([self::row()]);
        $runner->assertSame(
            ['Норма оплаты — целое число больше нуля, но меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'пустая норма при чьей-то оплате — находка'
        );
        $runner->assertNull($draft->norm(), 'без нормы оплаченный день не сохраняется');

        // Ноль нормой не принимается никогда (решение 121): на нулевой норме оплаченное время
        // считается делением. Ноль — находка и в тот день, когда никому не платили: «ноль» и «нет
        // нормы» — разные вещи, и пустое поле для «нет» уже есть (§13 п. 12).
        $draft = self::draft([self::row()], '0');
        $runner->assertSame(
            ['Норма оплаты — целое число больше нуля, но меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'ноль в норме — находка'
        );
        $runner->assertNull($draft->norm(), 'ноль в норму не пишется');
        $draft = self::draft([self::row(payment: '0')], '0');
        $runner->assertSame(
            ['Норма оплаты — целое число больше нуля, но меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'ноль в норме — находка и у дня без оплаты'
        );
        $runner->assertNull($draft->norm(), 'ноль в норму не пишется и без оплаты');

        // Пустое поле нормы без оплаты — это «день не оплачивался», а не ноль (записка, §10 п. 12).
        $draft = self::draft([self::row(payment: '0')]);
        $runner->assertSame([], $draft->errors(), 'пустая норма без оплаты — не находка');
        $runner->assertNull($draft->norm(), 'пустая норма — NULL, а не ноль');

        // Норма есть, а платить некому: нормы у дня всё равно нет (записка, §10 п. 3, решение 123).
        $draft = self::draft([self::row(payment: '0')], '1000');
        $runner->assertSame(false, $draft->paid(), 'никто не платил');
        $runner->assertNull($draft->norm(), 'норма без оплаты не сохраняется');

        // День без работы: ни одной строки на запись — день обнуляется, и нормы у него тоже нет.
        $draft = self::draft([
            self::row(hours: '0', minutes: '0', payment: '0'),
            self::row('Петров', 'Пётр', 'В отпуске', '8', '0', '0'),
        ], '1000');
        $runner->assertSame([], $draft->errors(), 'день без работы — не ошибка');
        $runner->assertSame([], $draft->writeRows(), 'день без работы — ни одной строки: день обнуляется');
        $runner->assertNull($draft->norm(), 'день без работы — и нормы у него нет');

        // Часы отпускника — не работа: строка остаётся, а время у неё ноль, как в v2.
        $draft = self::draft([
            self::row(),
            self::row('Петров', 'Пётр', 'В отпуске', '8', '0', '0'),
        ], '1000');
        $write = $draft->writeRows();
        $runner->assertSame(2, count($write), 'строки дня — все до одной');
        $runner->assertSame(0, $write[1]['Время'], 'часы отпускника — не работа: время ноль');
        $runner->assertSame(true, $draft->worked(), 'отпускник не мешает работе');

        // «24 ч 30 мин» — находка, а не запись (в v2 такое уезжало в базу как 1470 минут).
        $draft = self::draft([self::row(hours: '24', minutes: '30', payment: '0')]);
        $runner->assertSame(
            ['Иванов Иван: при 24 часах минут быть не может — только 0.'],
            $draft->errors(),
            '24 ч 30 мин — находка'
        );
        $runner->assertSame([], $draft->writeRows(), 'время с находкой не считается: день остаётся без работы');

        // Чужой статус: в базу он не влез бы, а сюда приходит с любой страницы.
        $draft = self::draft([self::row(status: 'На гастролях')], '1000');
        $runner->assertSame(
            ['Иванов Иван: статус «На гастролях» не из списка статусов группы.'],
            $draft->errors(),
            'чужой статус — находка'
        );

        // Незнакомый музыкант и повтор строки: состав формы серверу не указ, он сверяется с группой.
        $draft = self::draft([self::row('Сидоров', 'Сидор')], '1000');
        $runner->assertSame(
            ['Сидоров Сидор: такого музыканта в этой группе нет.'],
            $draft->errors(),
            'музыканта нет в группе — находка'
        );
        $draft = self::draft([self::row(), self::row()], '1000');
        $runner->assertSame(['Иванов Иван: строка повторяется.'], $draft->errors(), 'повтор строки — находка');

        // Строки идут подряд с нуля: дыра в нумерации значит, что страница старше списка группы.
        $post = self::post([self::row()], '1000');
        foreach (self::row('Петров', 'Пётр') as $field => $value) {
            $post['r2_' . $field] = $value;
        }
        $draft = DaySave::read(
            $post,
            self::STATUSES,
            self::MUSICIANS,
            self::COMMENT_LIMIT,
            self::MINUTE_STEP,
            self::MONEY_LIMIT,
            true
        );
        $runner->assertSame(
            ['Строки формы идут не подряд: страница устарела, обновите её.'],
            $draft->errors(),
            'дыра в нумерации строк — находка'
        );

        // Пустая форма и пропавшее поле строки.
        $draft = self::draft([]);
        $runner->assertSame(
            ['В форме нет ни одной строки: сохранять нечего.'],
            $draft->errors(),
            'пустая форма — находка'
        );
        $runner->assertSame([], $draft->writeRows(), 'пустая форма — ни одной строки на запись');

        $post = self::post([self::row()], '1000');
        unset($post['r0_Минуты']);
        $draft = DaySave::read(
            $post,
            self::STATUSES,
            self::MUSICIANS,
            self::COMMENT_LIMIT,
            self::MINUTE_STEP,
            self::MONEY_LIMIT,
            true
        );
        $errors = $draft->errors();
        $runner->assertTrue(
            in_array('Строка формы r0: не хватает полей — Минуты.', $errors, true),
            'пропавшее поле строки названо по номеру строки'
        );
        $runner->assertTrue(
            in_array('Иванов Иван: минуты — 0, 5 … 55.', $errors, true),
            'без минут время не считается'
        );

        // Оплата — поле не всегдашнее: у группы без нормы и дня без денег колонки оплаты на форме
        // нет, и поля оплаты в запросе тоже нет (решение 123). Требовать его нельзя — именно
        // на этом и встал заказчик, сохраняя день у группы без нормы после выкладки шага 2.
        $post = self::post([self::row()], '');
        unset($post['r0_Оплата']);
        $draft = DaySave::read(
            $post,
            self::STATUSES,
            self::MUSICIANS,
            self::COMMENT_LIMIT,
            self::MINUTE_STEP,
            self::MONEY_LIMIT,
            false
        );
        $runner->assertSame([], $draft->errors(), 'без колонки оплаты форма без поля оплаты — не находка');
        $runner->assertSame(false, $draft->paid(), 'в такой форме оплаты нет: никто не платил');
        $runner->assertNull($draft->norm(), 'и нормы такому дню не пишется');
        $runner->assertSame(
            [['Фамилия' => 'Иванов', 'Имя' => 'Иван', 'Статус' => 'ОК', 'Время' => 1345, 'Оплата' => 0]],
            $draft->writeRows(),
            'оплата строки — ноль: ноль и есть «не платили» (решение 120)'
        );

        // Там, где колонка оплаты на форме есть, пропавшее поле — попрежнему находка: оно значит,
        // что форма пришла не целиком. Одно и то же поле, один и тот же запрос — разница только
        // в том, что форма напечатала.
        $draft = DaySave::read(
            $post,
            self::STATUSES,
            self::MUSICIANS,
            self::COMMENT_LIMIT,
            self::MINUTE_STEP,
            self::MONEY_LIMIT,
            true
        );
        $runner->assertTrue(
            in_array(
                'Строка формы r0: не хватает полей — Оплата.',
                $draft->errors(),
                true
            ),
            'с колонкой оплаты пропавшее поле — находка'
        );

        // Запрос, который в такую форму не помещался: оплата есть, а нормы нет. Не сохраняется —
        // и это не смягчается: за день, за который заплатили, норма нужна (решение 121).
        $draft = self::draft([self::row()], '', '', null, null, self::COMMENT_LIMIT, false);
        $runner->assertSame(
            ['Норма оплаты — целое число больше нуля, но меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'оплата без нормы не сохраняется и там, где поля оплаты не было'
        );

        // Числа: часы, минуты, оплата и норма проверяются, а не приводятся `(int)`, как в v2.
        $draft = self::draft([self::row(hours: '25', minutes: '7')], '1000');
        $runner->assertSame(
            ['Иванов Иван: часы — целое число от 0 до 24.', 'Иванов Иван: минуты — 0, 5 … 55.'],
            $draft->errors(),
            'часы вне суток и минуты не шагом 5 — находки'
        );

        $draft = self::draft([self::row(payment: '12.5')]);
        $runner->assertSame(
            ['Иванов Иван: оплата — целое число рублей от 0 и меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'дробная оплата — находка'
        );
        $draft = self::draft([self::row(payment: '100000')]);
        $runner->assertSame(
            ['Иванов Иван: оплата — целое число рублей от 0 и меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'оплата сверх предела — находка'
        );

        // Предел — тот же у оплаты и у нормы, и проверка у обоих «строго меньше» (решение 122):
        // число на единицу меньше предела годится, а сам предел — нет.
        $draft = self::draft([self::row(payment: (string) (self::MONEY_LIMIT - 1))], '1000');
        $runner->assertSame([], $draft->errors(), 'оплата на рубль меньше предела — годится');
        $draft = self::draft([self::row(payment: (string) self::MONEY_LIMIT)]);
        $runner->assertSame(
            ['Иванов Иван: оплата — целое число рублей от 0 и меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'оплата в самый предел — находка: проверка «строго меньше», а не «не больше»'
        );

        $draft = self::draft([self::row()], 'сто');
        $runner->assertSame(
            ['Норма оплаты — целое число больше нуля, но меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'норма не числом — находка'
        );
        $draft = self::draft([self::row()], (string) self::MONEY_LIMIT);
        $runner->assertSame(
            ['Норма оплаты — целое число больше нуля, но меньше ' . self::MONEY_LIMIT . '.'],
            $draft->errors(),
            'норма в самый предел — находка: предел у неё тот же, что у оплаты'
        );

        // Комментарий: считается знаками, а не байтами (колонка в utf8).
        $runner->assertSame(
            [],
            self::draft([self::row()], '1000', str_repeat('я', self::COMMENT_LIMIT))->errors(),
            'комментарий ровно по длине колонки — не находка'
        );
        $draft = self::draft([self::row()], '1000', str_repeat('я', self::COMMENT_LIMIT + 1));
        $runner->assertSame(
            ['Комментарий длиннее, чем помещается: 300 знаков, а в нём 301.'],
            $draft->errors(),
            'длинный комментарий — находка со счётом знаков'
        );

        // Подделанный запрос не заставляет сервер разбирать тысячу строк.
        $many = [];
        for ($number = 0; $number <= DaySave::MAX_ROWS; $number++) {
            $many[] = self::row();
        }

        $draft = self::draft($many);
        $runner->assertTrue(
            in_array('В форме больше 60 строк: столько музыкантов в группе не бывает.', $draft->errors(), true),
            'строк сверх предела — находка'
        );
        $runner->assertSame(DaySave::MAX_ROWS, count($draft->rows()), 'строки сверх предела не разбираются');
    }

    /**
     * Слово о записи доезжает до экрана дня и показывается один раз (Flash + 303).
     */
    private static function flash(CheckRunner $runner): void
    {
        $runner->group('Сохранение дня: слово о записи');

        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);
        $screen = [
            'title' => 'Работа группы скрипок',
            'date' => '2026-12-08',
            'editUrl' => '/day/skripki/2026-12-08/edit',
            'stateWord' => null,
            'wordClass' => null,
            'norm' => null,
            'paid' => false,
            'comment' => '',
            'editor' => '',
            // Ссылка на статистику месяца: шаблон печатает её всегда, и без неё он напечатал бы
            // пустой адрес, а `href=""` — это ссылка на ту же страницу (решение 102).
            'statsLink' => [
                'href' => '/statistics/skripki/2026-12-08?level=1',
                'text' => 'Показать статистику за декабрь 2026 г.',
            ],
            'rows' => [],
            'calendarHtml' => '',
        ];

        $saved = $view->renderPartial('day/show.php', $screen + ['flash' => 'Информация сохранена в базе данных']);
        $runner->assertTrue(
            str_contains($saved, '<p class="success">Информация сохранена в базе данных</p>'),
            'слово о записи — на экране дня'
        );

        // Слово экранируется, как и всё остальное на странице: оно хоть и наше, а показывается
        // тем же шаблоном, и своё правило для него заводить нечего.
        $checked = $view->renderPartial('day/show.php', $screen + ['flash' => 'записано <script>']);
        $runner->assertTrue(str_contains($checked, 'записано &lt;script&gt;'), 'слово экранируется');
        $runner->assertSame(false, str_contains($checked, '<script>'), 'чужой разметки в слове нет');

        // Обновление страницы слова не повторяет: оно забрано из сессии один раз.
        $quiet = $view->renderPartial('day/show.php', $screen);
        $runner->assertSame(false, str_contains($quiet, 'class="success"'), 'без слова — и места под него нет');
    }

    /**
     * Запись в копию: строки, день, архив, статус в карточке и отмена при беде.
     */
    private static function base(CheckRunner $runner, Pdo $pdo): void
    {
        $runner->group('Сохранение дня: запись в базу');

        // Группа и музыканты — из самой копии: выдуманных строк писать нельзя, внешние ключи
        // связывают занятость с карточками музыкантов и со статусами.
        $statement = $pdo->query(
            'SELECT Инструмент AS Инструмент FROM Музыканты'
            . ' GROUP BY Инструмент HAVING COUNT(*) >= 2 ORDER BY COUNT(*) DESC LIMIT 1'
        );
        $instrument = $statement === false ? null : $statement->fetchColumn();

        $musiciansRepository = new MusicianRepository($pdo);
        $musicians = is_string($instrument) ? $musiciansRepository->all($instrument) : [];
        $statuses = is_string($instrument) ? $musiciansRepository->statuses() : [];

        if (!is_string($instrument) || count($musicians) < 2 || $statuses === []) {
            $runner->skip('Запись дня в копию', 'в копии нет группы с двумя музыкантами');

            return;
        }

        $first = $musicians[0];
        $second = $musicians[1];

        // Первым берём того, у кого в карточке стоит не «ОК»: так видно, что запись дня
        // и впрямь поменяла карточку, а не оставила её как была.
        if ($first['Статус'] === self::WORKING && $second['Статус'] !== self::WORKING) {
            [$first, $second] = [$second, $first];
        }

        // Статус второй строки: не рабочий (иначе часы отпускника стали бы работой) и не тот,
        // что уже стоит в карточке — по той же причине.
        $other = null;
        $spare = null;
        foreach ($statuses as $status) {
            if ($status === self::WORKING) {
                continue;
            }

            $spare ??= $status;

            if ($status !== $second['Статус']) {
                $other = $status;
                break;
            }
        }

        $other ??= $spare;

        if ($other === null) {
            $runner->skip('Запись дня в копию', 'в «Статусы» нет ни одного статуса, кроме «ОК»');

            return;
        }

        $limit = (new DayRepository($pdo))->commentLimit();
        $dates = [self::WRITE_DATE, self::FAIL_DATE];

        try {
            $runner->assertSame(
                ['Занятость' => 0, 'АрхивЗанятости' => 0, 'Дни' => 0, 'АрхивДней' => 0],
                self::counts($pdo, $instrument, self::WRITE_DATE),
                'дня, на котором проверяем запись, в копии нет'
            );

            // Две строки: работающая с оплатой и отпускник. Так у дня есть и работа, и оплата,
            // а у архива — обе строки, из которых одна с нулевым временем.
            $draft = self::draft([
                self::row((string) $first['Фамилия'], (string) $first['Имя'], 'ОК', '22', '25', '5000'),
                self::row((string) $second['Фамилия'], (string) $second['Имя'], $other, '8', '0', '0'),
            ], '1000', 'проверка записи', $musicians, $statuses, $limit);

            $runner->assertSame([], $draft->errors(), 'разобранная форма — без находок');

            (new DayWriter($pdo))->write($instrument, self::WRITE_DATE, $draft, self::editor());

            $written = self::counts($pdo, $instrument, self::WRITE_DATE);
            $runner->assertSame(2, $written['Занятость'], 'две строки занятости');
            $runner->assertSame(2, $written['АрхивЗанятости'], 'та же версия — в архиве занятости');
            $runner->assertSame(1, $written['Дни'], 'одна строка дня');
            $runner->assertSame(1, $written['АрхивДней'], 'та же версия — в архиве дней');

            $rows = self::employmentRows($pdo, $instrument, self::WRITE_DATE);
            $runner->assertSame([1345, 0], self::column($rows, 'Время'), 'время в минутах, у отпускника ноль');
            $runner->assertSame([5000, 0], self::column($rows, 'Оплата'), 'оплата строк — числом');
            $runner->assertSame([0, 0], self::column($rows, 'Время1'), '«Время1» — мёртвая колонка, и в ней ноль');

            $day = self::dayRow($pdo, 'Дни', $instrument, self::WRITE_DATE);
            $runner->assertEqualsWithDelta(1000.0, (float) $day['НормаОплаты'], 0.001, 'норма дня — целое число из поля нормы');
            $runner->assertSame('проверка записи', (string) $day['Комментарий'], 'комментарий — как написан');
            $runner->assertSame('', (string) $day['ФамилияРедактора'], 'до входа редактор безымянный');
            $runner->assertSame('203.0.113.7', (string) $day['EditorIP'], 'адрес редактора — из заголовка прокси');
            $runner->assertSame('проверка прогона', (string) $day['EditorUserAgent'], 'браузер редактора — из запроса');
            $runner->assertNotNull($day['МоментИзменения'], 'момент правки записан');
            $runner->assertNotNull($day['Timestamp'], 'версия дня помечена временем');

            $archived = self::dayRow($pdo, 'АрхивДней', $instrument, self::WRITE_DATE);
            $runner->assertSame(
                (string) $day['Timestamp'],
                (string) $archived['Timestamp'],
                'строка дня и её архивная копия — одна версия'
            );

            $runner->assertSame(
                self::WORKING,
                self::cardStatus($pdo, $instrument, $first),
                'статус из строки дня встал в карточку музыканта'
            );
            $runner->assertSame(
                $other,
                self::cardStatus($pdo, $instrument, $second),
                'и второй статус — в свою карточку'
            );

            // Обнуление того же дня: строки уходят, строки дня нет, а в архиве остаётся версия
            // без единой строки занятости — так «день обнулён» отличается от «дня не было».
            $zero = self::draft([
                self::row((string) $first['Фамилия'], (string) $first['Имя'], 'ОК', '0', '0', '0'),
                self::row((string) $second['Фамилия'], (string) $second['Имя'], $other, '0', '0', '0'),
            ], '', '', $musicians, $statuses, $limit);
            $runner->assertSame([], $zero->writeRows(), 'день без работы — ни одной строки занятости');

            (new DayWriter($pdo))->write($instrument, self::WRITE_DATE, $zero, self::editor());

            $zeroed = self::counts($pdo, $instrument, self::WRITE_DATE);
            $runner->assertSame(0, $zeroed['Занятость'], 'обнуление убирает строки дня');
            $runner->assertSame(0, $zeroed['Дни'], 'обнуление убирает и строку дня');
            $runner->assertSame(2, $zeroed['АрхивДней'], 'архив прибавляется, а не переписывается');
            $runner->assertSame(2, $zeroed['АрхивЗанятости'], 'в архиве занятости — только версия с работой');

            // Беда в середине записи: комментарий, который колонка не принимает. Предел, названный
            // проверке, больше настоящего — так и бывает, если схему поменяли, а длину взяли старую.
            // Строки занятости к этому шагу уже записаны, и всё записанное обязано откатиться.
            //
            // Отказ базы взят именно здесь потому, что он не зависит от нашей воли: строгий режим
            // соединения (его ставит Connection) длинный текст отвергает, а не подрезает молча.
            // Если режим окажется нестрогим, случай скажет об этом прямо — и это тоже правда о базе.
            $broken = self::draft(
                [self::row((string) $first['Фамилия'], (string) $first['Имя'], 'ОК', '8', '0', '1000')],
                '1000',
                str_repeat('я', $limit + 5),
                $musicians,
                $statuses,
                $limit + 20
            );
            $runner->assertSame([], $broken->errors(), 'форма разобрана: предел взят не тот');
            $runner->assertThrows(
                Throwable::class,
                static function () use ($pdo, $instrument, $broken): void {
                    (new DayWriter($pdo))->write($instrument, self::FAIL_DATE, $broken, self::editor());
                },
                'запись, которую база не принимает, — беда, а не тихая половина дня'
            );
            $runner->assertSame(
                ['Занятость' => 0, 'АрхивЗанятости' => 0, 'Дни' => 0, 'АрхивДней' => 0],
                self::counts($pdo, $instrument, self::FAIL_DATE),
                'после беды не осталось ни живой записи, ни архивной'
            );
        } finally {
            // Уборка — в любом случае, даже если проверка упала: чужих строк в копии не остаётся,
            // и следующий прогон видит то же самое, что и этот.
            self::cleanup($pdo, $instrument, $dates);
            self::restore($pdo, $instrument, [$first, $second]);
        }
    }

    /**
     * Разбор формы с выдуманными музыкантами и статусами — случай без базы.
     *
     * Своими значениями по умолчанию подставляются музыканты и статусы этой проверки;
     * случай на копии присылает настоящие: разбор один и тот же, а данные разные. Последним
     * доводом идёт признак «деньги на форме есть»: у группы без нормы колонки оплаты не бывает,
     * и тогда поля оплаты от формы не спрашивают (решение 123).
     *
     * @param list<array<string, string>> $rows
     * @param list<array<string, mixed>>|null $musicians
     * @param list<string>|null $statuses
     */
    private static function draft(
        array $rows,
        string $norm = '',
        string $comment = '',
        ?array $musicians = null,
        ?array $statuses = null,
        int $limit = self::COMMENT_LIMIT,
        bool $moneyShown = true
    ): DayDraft {
        /** @var list<array<string, mixed>> $people */
        $people = $musicians ?? self::MUSICIANS;
        /** @var list<string> $words */
        $words = $statuses ?? self::STATUSES;

        return DaySave::read(
            self::post($rows, $norm, $comment),
            $words,
            $people,
            $limit,
            self::MINUTE_STEP,
            self::MONEY_LIMIT,
            $moneyShown
        );
    }

    /**
     * Строка формы: как её прислал бы браузер. Имена полей — из v2, номера строк ставит post().
     *
     * @return array<string, string>
     */
    private static function row(
        string $surname = 'Иванов',
        string $name = 'Иван',
        string $status = 'ОК',
        string $hours = '22',
        string $minutes = '25',
        string $payment = '5000'
    ): array {
        return [
            'Фамилия' => $surname,
            'Имя' => $name,
            'Статус' => $status,
            'Часы' => $hours,
            'Минуты' => $minutes,
            'Оплата' => $payment,
        ];
    }

    /**
     * Форма целиком: строки нумеруются с нуля и подряд — так их называет и настоящая форма.
     *
     * @param list<array<string, string>> $rows
     *
     * @return array<string, string>
     */
    private static function post(array $rows, string $norm = '', string $comment = ''): array
    {
        $post = ['norm' => $norm, 'comment' => $comment];

        foreach ($rows as $number => $row) {
            foreach ($row as $field => $value) {
                $post['r' . $number . '_' . $field] = $value;
            }
        }

        return $post;
    }

    /**
     * Кто правит день: до шага входа имена пустые, а адрес и браузер приходят заголовками.
     *
     * @return array{Фамилия: string, Имя: string, Инструмент: string, Адрес: string, Браузер: string}
     */
    private static function editor(): array
    {
        return [
            'Фамилия' => '',
            'Имя' => '',
            'Инструмент' => '',
            'Адрес' => '203.0.113.7',
            'Браузер' => 'проверка прогона',
        ];
    }

    /**
     * Сколько строк про этот день лежит в каждой из четырёх таблиц.
     *
     * @return array{Занятость: int, АрхивЗанятости: int, Дни: int, АрхивДней: int}
     */
    private static function counts(Pdo $pdo, string $instrument, string $date): array
    {
        return [
            'Занятость' => self::count($pdo, 'Занятость', $instrument, $date),
            'АрхивЗанятости' => self::count($pdo, 'АрхивЗанятости', $instrument, $date),
            'Дни' => self::count($pdo, 'Дни', $instrument, $date),
            'АрхивДней' => self::count($pdo, 'АрхивДней', $instrument, $date),
        ];
    }

    private static function count(Pdo $pdo, string $table, string $instrument, string $date): int
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE Дата = ? AND Инструмент = ?');
        $statement->execute([$date, $instrument]);

        return (int) $statement->fetchColumn();
    }

    /**
     * Строки занятости дня — от большей к меньшей, чтобы порядок не зависел от базы.
     *
     * @return list<array<string, mixed>>
     */
    private static function employmentRows(Pdo $pdo, string $instrument, string $date): array
    {
        $statement = $pdo->prepare(
            'SELECT Время, Оплата, Время1, Статус FROM Занятость'
            . ' WHERE Дата = ? AND Инструмент = ? ORDER BY Время DESC'
        );
        $statement->execute([$date, $instrument]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }

    /**
     * Одна колонка строк — числами: сравнение списком сразу показывает, где что не так.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<int>
     */
    private static function column(array $rows, string $name): array
    {
        return array_map(static fn (array $row): int => (int) $row[$name], $rows);
    }

    /**
     * @return array<string, mixed>
     */
    private static function dayRow(Pdo $pdo, string $table, string $instrument, string $date): array
    {
        $statement = $pdo->prepare(
            'SELECT * FROM ' . $table . ' WHERE Дата = ? AND Инструмент = ? LIMIT 1'
        );
        $statement->execute([$date, $instrument]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        if ($row === false) {
            throw new RuntimeException('В таблице ' . $table . ' нет строки дня, которую только что записали.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $musician
     */
    private static function cardStatus(Pdo $pdo, string $instrument, array $musician): string
    {
        $statement = $pdo->prepare(
            'SELECT Статус FROM Музыканты WHERE Инструмент = ? AND Фамилия = ? AND Имя = ?'
        );
        $statement->execute([$instrument, $musician['Фамилия'], $musician['Имя']]);

        return (string) $statement->fetchColumn();
    }

    /**
     * Убрать за проверкой: строки обоих выдуманных дней — из всех четырёх таблиц.
     *
     * @param list<string> $dates
     */
    private static function cleanup(Pdo $pdo, string $instrument, array $dates): void
    {
        foreach (['Занятость', 'АрхивЗанятости', 'Дни', 'АрхивДней'] as $table) {
            $statement = $pdo->prepare('DELETE FROM ' . $table . ' WHERE Дата = ? AND Инструмент = ?');

            foreach ($dates as $date) {
                $statement->execute([$date, $instrument]);
            }
        }
    }

    /**
     * Вернуть карточкам музыкантов те статусы, что были до записи.
     *
     * @param list<array<string, mixed>> $musicians
     */
    private static function restore(Pdo $pdo, string $instrument, array $musicians): void
    {
        $statement = $pdo->prepare(
            'UPDATE Музыканты SET Статус = ? WHERE Инструмент = ? AND Фамилия = ? AND Имя = ?'
        );

        foreach ($musicians as $musician) {
            $statement->execute([
                $musician['Статус'],
                $instrument,
                $musician['Фамилия'],
                $musician['Имя'],
            ]);
        }
    }
}
