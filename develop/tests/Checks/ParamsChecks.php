<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Http\Controller\SettingsParamsController;
use App\Infrastructure\Database\SettingsRepository;
use App\Support\Config\Config;
use App\Support\Config\Settings;
use App\Support\View\View;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Экран «Параметры» — правила-числа, общие для всех групп (architecture.md §16, решение 96).
 *
 * Экран этот особенный тем, что ошибиться в нём можно тихо: настройку видно на экране, а её
 * действие — на других страницах, и разошедшееся значение заметят не сразу. Поэтому проверяется
 * здесь не только разметка, но и само решение о записи:
 *
 *   - **разметка.** Собранная настоящим видом из тех же данных, что отдаёт контроллер: столько
 *     полей, сколько настроек описано, у каждого — имя, допустимое и умолчание, а формата даты —
 *     списком, а не полем ввода. Здесь же то, чего на экране **нет**: полей сессии, названия
 *     системы и часового пояса (решение 96), второй кнопки и ключа, напечатанного вместо имени
 *     настройки;
 *   - **списки.** `SettingsParamsController::keys()` сверяется с `Settings::keys()` — с порядком,
 *     а не как два множества. Настройка, описанная в коде и не показанная на экране, — это
 *     настройка, которую некуда вписать; поле, которого нет в описании, — это поле, которое некуда
 *     записать. Оба случая ловятся здесь и больше нигде;
 *   - **решение о записи** (`plan`): что уходит в базу, что убирается из неё и что отвергается.
 *     Это самое ценное в экране и самое незаметное: «вписал умолчание — строка ушла» и
 *     «неизменённое не пишется» через разметку не видны вовсе;
 *   - **запись** (`SettingsRepository::save`): одной сделкой, с памятью о том, кто и когда менял,
 *     и не трогая строк, которых ей не называли.
 *
 * Случаи на базе берут настройки из `self::TOUCHED` и возвращают их в `finally` (решение 70):
 * настройки — общие для всего приложения, и «своей» строки, как у группы, взять неоткуда. Возврат
 * идёт по снимку: строка, которая была, получает обратно и значение, и память о правке, а строка,
 * заведённая проверкой, убирается.
 *
 * Умолчания приходят из `config.php` (`Config`), а не переписываются здесь копией: копия проверяла
 * бы себя. Что умолчания есть и какие они — дело `SettingsChecks`; здесь они нужны затем, чтобы
 * отличить «значение изменили» от «значение вернули к умолчанию».
 */
final class ParamsChecks
{
    /** Отметка формы: у выдуманной страницы своя, настоящая здесь не нужна. */
    private const CSRF = 'отметка-проверки';

    /**
     * Настройки, которых касаются случаи на базе: число и слово из списка — по одному на каждый
     * вид настройки. Обе возвращаются в `finally`, какими были.
     */
    private const TOUCHED = ['input.minute_step', 'calendar.date_format'];

    /** Случаи на базе — одним списком: он же уходит в пропуски там, где копии нет. */
    private const BASE_CASES = [
        'Значение записано вместе с правкой',
        'Умолчание убирает строку',
        'Чужие строки не трогаются',
        'Строки возвращены',
    ];

    public static function run(CheckRunner $runner, ?PDO $pdo, Config $config): void
    {
        // Разметка и решение о записи базы не требуют: их беды — это беды кода и шаблона.
        self::attempt(
            $runner,
            'Разметка экрана «Параметры»',
            static function () use ($runner, $config): void {
                self::markup($runner, $config);
            }
        );

        self::attempt(
            $runner,
            'Списки настроек и полей',
            static function () use ($runner, $config): void {
                self::lists($runner, $config);
            }
        );

        self::attempt(
            $runner,
            'Что экран показывает у поля',
            static function () use ($runner, $config): void {
                self::shown($runner, $config);
            }
        );

        self::attempt(
            $runner,
            'Что записывается, а что убирается',
            static function () use ($runner, $config): void {
                self::planned($runner, $config);
            }
        );

        if ($pdo === null) {
            // Страница /_tests должна открываться и там, где копии нет: случаи на базе честно
            // помечаются пропущенными, а не делают вид, что прошли.
            $runner->group('Экран «Параметры»: запись');

            foreach (self::BASE_CASES as $case) {
                $runner->skip(
                    $case,
                    'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
                );
            }

            return;
        }

        try {
            self::base($runner, $pdo, $config);
        } catch (Throwable $e) {
            $runner->group('Экран «Параметры»: запись');
            $runner->fail('Случаи на базе', 'не проверено: ' . $e->getMessage());
        }
    }

    // ─── Разметка ───────────────────────────────────────────────────────────────

    /**
     * Разметка экрана: поля, их имена, допустимое и умолчание — и то, чего на экране быть
     * не должно.
     *
     * Проверяется каждый ключ по отдельности, а не «полей столько-то»: ошибка здесь — не число полей,
     * а забытое поле или поле, попавшее не в свою группу. Обе беды видны только поимённо.
     */
    private static function markup(CheckRunner $runner, Config $config): void
    {
        $runner->group('Экран «Параметры»: разметка');

        $html = self::html($config);

        $runner->assertTrue(
            str_contains($html, '<form method="post" action="' . url('/settings/params') . '">'),
            'форма отправляется на адрес экрана, а не на чужой'
        );
        $runner->assertTrue(
            str_contains($html, '<input name="_csrf" type="hidden" value="' . self::CSRF . '">'),
            'форма приходит с отметкой страницы — без неё запрос не разбирается (§10)'
        );
        $runner->assertTrue(
            substr_count($html, 'type="submit"') === 1,
            'кнопка на экране одна: поля правятся вместе, и запись идёт одной сделкой'
        );

        // Группы — заказчика, и их три: четвёртой («Сессия и служебное») на экране нет
        // (решение 96).
        foreach (['Правила ввода и правки', 'Шкала и вид таблиц', 'Календарь и даты'] as $title) {
            $runner->assertTrue(
                str_contains($html, $title),
                'на экране есть группа «' . $title . '»'
            );
        }

        $runner->assertTrue(
            !str_contains($html, 'Сессия и служебное'),
            'группы «Сессия и служебное» нет: эти настройки остались в config.php (решение 96)'
        );
        $runner->assertTrue(
            !str_contains($html, 'name="set[app') && !str_contains($html, 'app.session'),
            'полей сессии, названия системы и часового пояса на экране нет — и не появится'
        );

        // Поля: у каждого — своё имя, умолчание рядом и слова о том, что допустимо.
        foreach (Settings::keys() as $key) {
            $name = 'name="set[' . $key . ']"';

            $runner->assertTrue(
                str_contains($html, $name),
                'на экране есть поле настройки ' . $key
            );
            $runner->assertSame(
                1,
                substr_count($html, $key),
                'ключ ' . $key . ' стоит в разметке один раз — только именем поля, а не подписью'
            );
        }

        // Умолчание — рядом с полем, у каждой настройки: вопрос «а как было?» задаётся про поле.
        // Предел денег стоит в списке своим числом: 10000 не совпадает ни с чем из соседних
        // умолчаний, и «рядом с полем сказано умолчание» проверяется на нём отдельно (§16, 122).
        foreach (['5', '3', '12', '10000', 'дд.мм.гггг'] as $default) {
            $runner->assertTrue(
                str_contains($html, 'по умолчанию ' . $default),
                'у поля сказано умолчание: ' . $default
            );
        }

        // Запись даты — список, а не поле ввода: выбор из трёх, и список приходит из описания
        // настройки, а не из шаблона (шаблон второй копии списка не держит).
        $runner->assertTrue(
            str_contains($html, '<select name="set[calendar.date_format]">'),
            'запись даты выбирается списком: это выбор, а не ввод'
        );

        $words = Settings::choices('calendar.date_format') ?? [];
        $runner->assertSame(3, count($words), 'в списке записи даты три слова (решение 96)');

        foreach ($words as $word) {
            $runner->assertTrue(
                str_contains($html, '<option value="' . $word . '"'),
                'в списке есть слово ' . $word
            );
        }

        $runner->assertTrue(
            str_contains($html, '<option value="дд.мм.гггг" selected>'),
            'умолчание в списке отмечено выбранным: человек видит, что стоит сейчас'
        );

        // Числа набираются текстом, а не полем-числом: у поля-числа свои стрелки, своя запятая
        // и своя граница, а решает здесь проверка — одна на экран и на страницы (§16).
        $runner->assertTrue(
            !str_contains($html, 'type="number"'),
            'числовых полей нет: значение проверяет Settings, а не браузер'
        );

        // Слово о прошлом действии и отказ — на экране, а не только в сессии.
        $withWords = self::html($config, [], 'Сохранено: «Шаг минут при вводе» — 7.', ['беда']);

        $runner->assertTrue(
            str_contains($withWords, 'Сохранено: «Шаг минут при вводе» — 7.'),
            'слово о прошлом действии видно'
        );
        $runner->assertTrue(str_contains($withWords, 'беда'), 'и отказ виден');
    }

    /**
     * Что экран показывает у поля: записанное значение, память о правке и пометки о беде.
     *
     * Здесь же — введённое: человек, ошибшийся в одном поле, должен видеть остальные так, как их
     * набрал. Проверяется это на поле, которое в базе есть: иначе «введённое сильнее записанного»
     * не отличить от «поля не было вовсе».
     */
    private static function shown(CheckRunner $runner, Config $config): void
    {
        $runner->group('Экран «Параметры»: разметка');

        $rows = [
            'input.minute_step' => [
                'value' => '10',
                'who' => 'Проверка',
                'when' => '2019-10-07 12:34:56',
            ],
            'calendar.week_first_day' => ['value' => '9', 'who' => '', 'when' => ''],
            'calendar.date_format' => ['value' => 'гггг-мм-дд', 'who' => '', 'when' => ''],
        ];

        $html = self::html($config, $rows);

        $runner->assertTrue(
            str_contains($html, 'name="set[input.minute_step]" type="text" size="8"' . "\n"
                . '    value="10"'),
            'в поле стоит записанное значение, а не умолчание'
        );
        // Дата напечатана тем видом, который выбран в базе («гггг-мм-дд» в наборе ниже), а не
        // умолчанием: экран показывает момент так, как человек выбрал показывать даты.
        $runner->assertTrue(
            str_contains($html, 'менял: Проверка, 2019-10-07 12:34'),
            'рядом с полем сказано, кто и когда менял: дата — словом из настроек, время — часами'
        );
        $runner->assertTrue(
            !str_contains($html, 'менял: ,'),
            'пустое имя не печатается: «менял: , такого-то» ничего не объясняет'
        );
        $runner->assertTrue(
            str_contains($html, 'В базе записано недопустимое значение'),
            'недопустимое значение в базе видно у своего поля — здесь его и правят'
        );
        $runner->assertTrue(
            str_contains($html, '<option value="гггг-мм-дд" selected>'),
            'запись даты из базы отмечена в списке: экран работает на ней'
        );

        // Введённое перекрывает записанное: остальные верные значения не набирают заново из-за одного.
        $typed = self::html($config, $rows, null, [], ['input.minute_step' => '7']);

        $runner->assertTrue(
            str_contains($typed, 'value="7"') && !str_contains($typed, 'value="10"'),
            'введённое остаётся в поле: ошибка в одном поле не стирает остальные'
        );

        $problems = self::html(
            $config,
            $rows,
            null,
            [],
            [],
            ['input.minute_step' => 'вне границ 1..60: 90']
        );

        $runner->assertTrue(
            str_contains($problems, 'вне границ 1..60: 90'),
            'чем значение плохо — сказано у самого поля, а не одной строкой над формой'
        );
    }

    // ─── Списки ─────────────────────────────────────────────────────────────────

    /**
     * Ключи экрана против ключей описания: тот же состав и тот же порядок.
     *
     * Сверяются два списка целиком, а не по одному ключу: расхождение в порядке — это тоже
     * расхождение, потому что порядок настроек на экране повторяет порядок описания, и человек,
     * знающий экран, найдёт настройку там же, где её перечисляет §16.
     */
    private static function lists(CheckRunner $runner, Config $config): void
    {
        $runner->group('Экран «Параметры»: списки');

        $runner->assertSame(
            implode(', ', Settings::keys()),
            implode(', ', SettingsParamsController::keys()),
            'экран показывает все описанные настройки и в том же порядке, что описание'
        );

        // Имя настройки на экране — не ключ: ключ напечатался бы в поле вместо подписи, и это
        // видно сразу. За тем, что подписи есть у всех, следит разметка выше (ключ стоит один раз).
        $html = self::html($config);

        $runner->assertTrue(
            str_contains($html, 'Шаг минут при вводе') && str_contains($html, 'Сдвиг дня, часов'),
            'у полей стоят имена, а не ключи'
        );
    }

    // ─── Что записывается, а что убирается ──────────────────────────────────────

    /**
     * Решение о записи: изменил — пишем, вернул к умолчанию — убираем строку, не тронул — не пишем.
     *
     * Последнее — не мелочь: если писать всё, каждое нажатие «Сохранить» переписывало бы «кто и
     * когда» у всех настроек, и память о правке говорила бы о том, кто нажал последним, а не
     * о том, кто менял. Проверяется это на строке, у которой значение то же самое.
     */
    private static function planned(CheckRunner $runner, Config $config): void
    {
        $runner->group('Экран «Параметры»: что записывается');

        $settings = new Settings($config);
        $step = $settings->default('input.minute_step');

        $rows = [
            'input.minute_step' => [
                'value' => '10',
                'who' => 'Проверка',
                'when' => '2019-10-07 12:34:56',
            ],
        ];

        // Изменил: значение уходит в запись.
        $plan = SettingsParamsController::plan($settings, $rows, self::typed($settings, [
            'input.minute_step' => '15',
        ]));

        $runner->assertSame(
            '15',
            $plan['change']['input.minute_step'] ?? '',
            'изменённое значение записывается'
        );
        $runner->assertSame([], $plan['problems'], 'и ошибок при этом нет: значение в границах');
        $runner->assertSame(
            [],
            $plan['remove'],
            'а умолчание, вписанное вместо прежнего значения, убирает строку, а не пишет её'
        );

        // Не тронул: то же значение не пишется — и «кто менял» остаётся прежним.
        $same = SettingsParamsController::plan($settings, $rows, self::typed($settings, [
            'input.minute_step' => '10',
        ]));

        $runner->assertSame([], $same['change'], 'то же значение в базу не уходит');
        $runner->assertSame([], $same['remove'], 'и строку не убирает: она и так верна');

        // Вернул к умолчанию: строка уходит — так настройка и возвращается, кнопки для этого нет.
        $back = SettingsParamsController::plan($settings, $rows, self::typed($settings, [
            'input.minute_step' => $step,
        ]));

        $runner->assertSame(
            ['input.minute_step'],
            $back['remove'],
            'вписанное умолчание убирает строку: значение, равное умолчанию, в базе не хранится'
        );
        $runner->assertSame([], $back['change'], 'и в запись оно не попадает: писать нечего');

        // Недопустимое: не пишется ничего, и об ошибке сказано словами описания.
        $bad = SettingsParamsController::plan($settings, $rows, self::typed($settings, [
            'input.minute_step' => '90',
            'calendar.date_format' => 'Y-m-d',
        ]));

        $runner->assertSame([], $bad['change'], 'недопустимое значение не записывается');
        $runner->assertSame([], $bad['remove'], 'и строку не убирает');
        $runner->assertTrue(
            isset($bad['problems']['input.minute_step'], $bad['problems']['calendar.date_format']),
            'о каждом недопустимом значении сказано у его поля'
        );
        $runner->assertTrue(
            str_contains($bad['problems']['input.minute_step'] ?? '', 'вне границ 1..60'),
            'и сказано это словами описания настройки, а не своими: проверка одна на всех'
        );

        // Пустое поле — тоже ошибка, и она так и называется: «настройка не задана».
        $empty = SettingsParamsController::plan($settings, [], self::typed($settings, [
            'input.minute_step' => '  ',
        ]));

        $runner->assertTrue(
            str_contains($empty['problems']['input.minute_step'] ?? '', 'не задана'),
            'пустое поле отвергается со словами «настройка не задана»'
        );

        // Чужое поле в форме — не настройка: читается только описанное, как и на карточке
        // музыканта, которая не читает полей, которых не показывает (решение 86).
        $stranger = SettingsParamsController::plan($settings, [], self::typed($settings, [
            'чужое.поле' => 'что угодно',
        ]));

        $runner->assertSame(
            [],
            $stranger['change'],
            'поле, которого нет в описании, не записывается'
        );
        $runner->assertSame(
            [],
            $stranger['problems'],
            'и ошибкой не считается: его просто не читают'
        );
    }

    // ─── Случаи на базе ─────────────────────────────────────────────────────────

    /**
     * Запись настроек: значение с памятью о правке, возврат к умолчанию удалением строки и
     * неприкосновенность строк, которых проверка не называла.
     *
     * Снимок строк берётся здесь и возвращается в `finally`: настройки общие для всего приложения,
     * и оставить после себя чужое значение проверка не имеет права (решение 70).
     */
    private static function base(CheckRunner $runner, PDO $pdo, Config $config): void
    {
        $repository = new SettingsRepository($pdo);
        $before = array_intersect_key($repository->rows(), array_flip(self::TOUCHED));

        try {
            self::attempt($runner, 'Значение записано вместе с правкой', static function () use (
                $runner,
                $repository,
                $config
            ): void {
                self::written($runner, $repository, $config);
            });

            self::attempt($runner, 'Умолчание убирает строку', static function () use (
                $runner,
                $repository
            ): void {
                self::removed($runner, $repository);
            });

            self::attempt($runner, 'Чужие строки не трогаются', static function () use (
                $runner,
                $repository
            ): void {
                self::others($runner, $repository);
            });
        } finally {
            self::restore($repository, $before);
        }

        self::attempt($runner, 'Строки возвращены', static function () use (
            $runner,
            $repository,
            $before
        ): void {
            self::restored($runner, $repository, $before);
        });
    }

    /**
     * Значение записывается вместе с тем, кто и когда его менял: без этого экран не сказал бы,
     * чья это правка, а истории изменений настроек не ведётся (§16).
     */
    private static function written(
        CheckRunner $runner,
        SettingsRepository $repository,
        Config $config
    ): void {
        $runner->group('Экран «Параметры»: запись');

        // Двадцать минут — значение, которое правило принимает: час делится без остатка.
        // Недопустимое число до страниц не доходит вовсе (страница берёт умолчание), и случай
        // на нём проверял бы не запись, а отказ от неё.
        $repository->save(['input.minute_step' => '20'], [], 'Проверка', '2019-10-07 12:34:56');

        $rows = $repository->rows();
        $row = $rows['input.minute_step'] ?? ['value' => '', 'who' => '', 'when' => ''];

        $runner->assertSame(
            '20',
            $row['value'],
            'настройка записана: строка в таблице есть — и в ней то самое значение'
        );
        $runner->assertSame('Проверка', $row['who'], 'а рядом — кто менял');
        $runner->assertSame('2019-10-07 12:34:56', $row['when'], 'и когда');

        // И читается она тем же слоем, каким её читают страницы: экран и страница видят
        // одно и то же.
        $runner->assertSame(
            20,
            (new Settings($config, $repository))->int('input.minute_step'),
            'значение из базы доходит до страниц тем же слоем настроек'
        );
    }

    /**
     * Возврат к умолчанию — удаление строки: отдельного значения «по умолчанию» в таблице нет,
     * и пустая таблица значит «все по умолчанию» (§16).
     */
    private static function removed(CheckRunner $runner, SettingsRepository $repository): void
    {
        $runner->group('Экран «Параметры»: запись');

        $repository->set('input.minute_step', '10', 'Проверка', '2019-10-07 12:34:56');
        $repository->save([], ['input.minute_step'], 'Проверка', '2019-10-07 12:34:56');

        $runner->assertTrue(
            !isset($repository->rows()['input.minute_step']),
            'строка убрана: настройка снова живёт на умолчании из config.php'
        );

        // Уборка строки, которой нет, — не ошибка: двое сохраняли разом или её уже убрали.
        $repository->remove('input.minute_step');

        $runner->assertTrue(
            !isset($repository->rows()['input.minute_step']),
            'повторная уборка ничего не ломает: результат тот же'
        );

        // Пустая пачка — не сделка и не запись: в базу за этим ходить незачем.
        $repository->save([], [], 'Проверка', '2019-10-07 12:34:56');

        $runner->assertSame(
            [],
            array_intersect_key($repository->rows(), array_flip(self::TOUCHED)),
            'пустое сохранение не заводит ни одной строки'
        );
    }

    /**
     * Правка одной настройки не касается других: экран пишет только те строки, которые назвал.
     *
     * Это сторож сделки: пачка пишется одной сделкой, и «заодно переписали соседей» заметить
     * на живом экране было бы нечем — значения-то на месте, а память о правке чужая.
     */
    private static function others(CheckRunner $runner, SettingsRepository $repository): void
    {
        $runner->group('Экран «Параметры»: запись');

        $repository->set('input.minute_step', '10', 'Прежний', '2018-01-02 03:04:05');
        $repository->set('calendar.date_format', 'гггг-мм-дд', 'Прежний', '2018-01-02 03:04:05');

        $repository->save(['input.minute_step' => '15'], [], 'Проверка', '2019-10-07 12:34:56');

        $rows = $repository->rows();

        $runner->assertSame(
            '15',
            $rows['input.minute_step']['value'] ?? '',
            'названная настройка записана'
        );
        $runner->assertSame(
            'гггг-мм-дд',
            $rows['calendar.date_format']['value'] ?? '',
            'а неназванная осталась прежней'
        );
        $runner->assertSame(
            'Прежний',
            $rows['calendar.date_format']['who'] ?? '',
            'и память о её правке не переписана чужой'
        );
    }

    // ─── Помощники ──────────────────────────────────────────────────────────────

    /**
     * Разметка экрана, собранная настоящим видом из тех же данных, что отдаёт контроллер.
     *
     * @param array<string, array{value: string, who: string, when: string}> $rows
     * @param list<string> $errors
     * @param array<string, string> $typed
     * @param array<string, string> $problems
     */
    private static function html(
        Config $config,
        array $rows = [],
        ?string $flash = null,
        array $errors = [],
        array $typed = [],
        array $problems = [],
    ): string {
        $view = new View(dirname(__DIR__, 2) . '/views', 'layout.php', []);

        return $view->renderPartial('settings/params.php', SettingsParamsController::screenData(
            new Settings($config),
            $rows,
            $flash,
            $errors,
            $typed,
            $problems,
        ) + ['csrf' => self::CSRF]);
    }

    /**
     * Поля формы так, как их присылает сама форма: все настройки разом.
     *
     * Недостающие берутся по умолчанию, и это не упрощение, а верность экрану: форма шлёт все
     * поля — иначе очистка поля не значила бы ничего, — а пустое поле контроллер отвергает
     * («настройка не задана»). Поэтому «поменять одну настройку» в случае — это полная форма
     * с одним другим значением.
     *
     * @param array<string, string> $changes
     *
     * @return array<string, string>
     */
    private static function typed(Settings $settings, array $changes = []): array
    {
        $values = [];

        foreach (Settings::keys() as $key) {
            $values[$key] = $settings->default($key);
        }

        foreach ($changes as $key => $value) {
            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * Вернуть строки настроек, какими они были: значение, кто и когда. Строку, которой до проверки
     * не было, убираем — оставленная, она была бы уже правкой проверки.
     *
     * @param array<string, array{value: string, who: string, when: string}> $before
     */
    private static function restore(SettingsRepository $repository, array $before): void
    {
        foreach (self::TOUCHED as $key) {
            if (isset($before[$key])) {
                $repository->set(
                    $key,
                    $before[$key]['value'],
                    $before[$key]['who'],
                    $before[$key]['when']
                );

                continue;
            }

            $repository->remove($key);
        }
    }

    /**
     * Строки возвращены — теми же значениями и с той же памятью о правке.
     *
     * Проверяется снимком целиком, а не по одному значению: чужое значение настроек разошлось бы
     * с умолчаниями `config.php` и увело за собой поведение других страниц — а этого проверка
     * не имеет права оставить после себя (решение 70).
     *
     * @param array<string, array{value: string, who: string, when: string}> $before
     */
    private static function restored(
        CheckRunner $runner,
        SettingsRepository $repository,
        array $before,
    ): void {
        $runner->group('Экран «Параметры»: запись');

        $after = array_intersect_key($repository->rows(), array_flip(self::TOUCHED));

        $runner->assertSame(
            self::asText($before),
            self::asText($after),
            'строки возвращены такими, какими были: ни значения, ни память о правке не тронуты'
        );
    }

    /**
     * Снимок строк одной строкой — так его читает отчёт: «ключ = значение (кто, когда)».
     *
     * @param array<string, array{value: string, who: string, when: string}> $rows
     */
    private static function asText(array $rows): string
    {
        $parts = [];

        foreach (self::TOUCHED as $key) {
            $row = $rows[$key] ?? null;

            $parts[] = $row === null
                ? $key . ' = нет строки'
                : $key . ' = ' . $row['value'] . ' (' . $row['who'] . ', ' . $row['when'] . ')';
        }

        return implode('; ', $parts);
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
