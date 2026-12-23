<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Domain\Group\GroupNorm;
use App\Infrastructure\Database\GroupRepository;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Норма оплаты группы: правило и запись (architecture.md §5, §16 и решение 110).
 *
 * Проверка сторожит две вещи, и ни одна из них не про вёрстку ради вёрстки:
 *
 *   - **правило нормы.** Разбор поля, предел и запрет нуля живут в `GroupNorm`, и проверяются они
 *     без базы: правило — это не данные, а решение, и оно должно быть верным и там, где копии нет.
 *     Отдельно проверяется то, ради чего правило и писано: пустое поле — это «нормы нет» (`NULL`),
 *     а ноль нормой не принимается вовсе, потому что «не платят» и «нормы нет» — одно состояние
 *     (§9, решение 81). С решения 122 проверяется и третье: норма — **целое** число рублей, а предел
 *     приходит правилу значением (то же число, что у оплаты дня);
 *   - **запись.** Норма пишется отдельным действием (`GroupRepository::saveNorm`) и не трогает
 *     ни имён группы, ни норм других групп: чужие строки копии проверка только читает
 *     (решение 71).
 *
 * Разметки здесь нет и не будет: раздел нормы стоит внизу экрана «Управление группой» (решение 110),
 * и собранную разметку сторожит `UserAdminChecks` — там же, где и разметку остального экрана.
 * Держать её ещё и здесь значило бы завести одно правило в двух файлах: разошедшиеся копии молчат,
 * а расходятся они тихо (§12).
 *
 * Своя группа у проверки одна и выдуманная: под её именем в копии ничего нет, а если вдруг есть —
 * проверка молчит, а не переименовывает чужое (то же решение 71). Уборка — в `finally`:
 * решение 70. Нормы четырёх настоящих групп копии не трогаются ни при каком исходе.
 *
 * Предел в правилах берётся числом, а не из настроек: правилу всё равно, какое оно, — важно, что оно
 * приходит **значением** (решение 122), и что границы у него те же, что у оплаты дня. Что в настройке
 * стоит именно умолчание, сторожат `SettingsChecks` и `ParamsChecks`, а что оно доходит до страницы —
 * `UserAdminChecks` и `DayEditChecks`.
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

    /** Норма, которой проверяется запись: целое число рублей (решение 122), 450. */
    private const NORM = 450.0;

    /**
     * Предел, с которым проверяется правило: то же умолчание, что у настройки «Предел денег в поле»
     * (решение 122). Числом, а не из настроек: правилу нормы он приходит аргументом.
     */
    private const LIMIT = 10000;

    /** Норма для случая «такой группы нет»: заведомо не наша. */
    private const ORPHAN_NORM = 620.0;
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
        // Правило базы не требует: его беды — это беды самого правила.
        self::attempt($runner, 'Правило нормы оплаты', static function () use ($runner): void {
            self::rule($runner);
        });

        if ($pdo === null) {
            // Страница /_tests должна открываться и там, где копии нет: случаи на базе честно
            // помечаются пропущенными, а не делают вид, что прошли.
            $runner->group('Норма оплаты группы: случаи на базе');

            foreach (self::BASE_CASES as $case) {
                $runner->skip($case, 'нет соединения с базой: проверяется там, где доступна копия vh42745_1');
            }

            return;
        }

        try {
            self::base($runner, $pdo);
        } catch (Throwable $e) {
            $runner->group('Норма оплаты группы: случаи на базе');
            $runner->fail('Случаи на базе', 'не проверено: ' . $e->getMessage());
        }
    }

    // ─── Правило ────────────────────────────────────────────────────────────────

    /**
     * Правило нормы: что считается пустым полем, что числом, что годится в норму и что печатается
     * обратно в поле.
     *
     * Проверяется без базы и без вида: это решение, а не данные. Числа берутся такие, какие бывают
     * в жизни (450, 9999), и такие, какие бывают по описке («450 руб», «1 000», «450,50»).
     */
    private static function rule(CheckRunner $runner): void
    {
        $runner->group('Норма оплаты группы: правило нормы');

        $runner->assertTrue(GroupNorm::isEmpty(''), 'Пустое поле — это «нормы нет», а не ошибка');
        $runner->assertTrue(GroupNorm::isEmpty('   '), 'И одни пробелы — тоже пустое поле');
        $runner->assertTrue(!GroupNorm::isEmpty('450'), 'А число пустым полем не считается');

        $runner->assertSame(450, GroupNorm::number('450'), 'Целое число читается числом');
        $runner->assertSame(450, GroupNorm::number(' 450 '), 'Пробелы по краям не мешают');
        $runner->assertNull(
            GroupNorm::number('450,50'),
            'С решения 122 дробь — ошибка, а не норма: правило «450,50 — та же норма, что 450» отменено'
        );
        $runner->assertNull(GroupNorm::number('450.5'), 'И точка дробь не спасает: норма — целое число рублей');
        $runner->assertNull(GroupNorm::number(''), 'Пустое поле числом не считается');
        $runner->assertNull(GroupNorm::number('-450'), 'Отрицательной ставки за час не бывает');
        $runner->assertNull(GroupNorm::number('450 руб'), '«450 руб» — не число: знак рубля стоит рядом с полем');
        $runner->assertNull(GroupNorm::number('1 000'), 'И «1 000» с пробелом внутри — не число');
        $runner->assertNull(
            GroupNorm::number('12,345'),
            'Трёх знаков после запятой не бывает: у ставки знаков после запятой нет вовсе'
        );

        $runner->assertTrue(GroupNorm::allowed(450, self::LIMIT), 'Обычная норма годится');
        $runner->assertTrue(
            GroupNorm::allowed(self::LIMIT - 1, self::LIMIT),
            'И число на единицу меньше предела годится: проверка — «строго меньше» (решение 122)'
        );
        $runner->assertTrue(
            !GroupNorm::allowed(self::LIMIT, self::LIMIT),
            'А сам предел нормой не является: он «где начинается описка», а не «сколько бывает»'
        );
        $runner->assertTrue(
            !GroupNorm::allowed(0, self::LIMIT),
            'Ноль нормой не принимается: «не платят» и «нормы нет» — одно состояние группы'
        );
        $runner->assertTrue(!GroupNorm::allowed(null, self::LIMIT), 'Пустое значение нормой тоже не является: это «нормы нет»');
        $runner->assertTrue(!GroupNorm::allowed(self::LIMIT + 1, self::LIMIT), 'Больше предела — описка, а не норма');
        $runner->assertTrue(!GroupNorm::allowed(-450, self::LIMIT), 'Отрицательная норма не годится');

        $runner->assertSame('', GroupNorm::machine(null), 'Нормы нет — поле пустое');
        $runner->assertSame('450', GroupNorm::machine(450.0), 'Целая норма печатается без дробной части');
        $runner->assertSame(
            '450.5',
            GroupNorm::machine(450.5),
            'А записанная до решения 122 дробная норма печатается как есть: сгладить её округлением — соврать'
        );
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
            $runner->group('Норма оплаты группы: случаи на базе');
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
            $runner->group('Норма оплаты группы: случаи на базе');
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
        $runner->group('Норма оплаты группы: норма и запись');

        $row = self::row($runner, $groups);

        if ($row === null) {
            return;
        }

        $runner->assertNull(
            $row['НормаОплаты'],
            'Новая группа заводится без нормы: NULL, а не ноль (§9, решение 81)'
        );
        $runner->assertSame(
            '',
            GroupNorm::machine($row['НормаОплаты']),
            'И в поле такая норма печатается пустой строкой'
        );
    }

    /**
     * Норма записывается и читается обратно тем же числом — и в базе она лежит числом.
     */
    private static function written(CheckRunner $runner, GroupRepository $groups, PDO $pdo): void
    {
        $runner->group('Норма оплаты группы: норма и запись');

        $runner->assertTrue($groups->saveNorm(self::GROUP, self::NORM), 'Норма записывается');

        $row = self::row($runner, $groups);

        if ($row === null) {
            return;
        }

        $runner->assertSame(self::NORM, $row['НормаОплаты'], 'Норма читается обратно тем же числом: 450');
        $runner->assertSame(self::NORM, self::inBase($pdo), 'И в базе она лежит числом, а не строкой');
        $runner->assertSame(
            '450',
            GroupNorm::machine($row['НормаОплаты']),
            'В поле норма печатается без дробной части: она целая (решение 122)'
        );
    }

    /**
     * Запись нормы не тронула ничего, кроме нормы: ни имён выдуманной группы, ни норм чужих.
     */
    private static function untouched(CheckRunner $runner, GroupRepository $groups, string $foreign): void
    {
        $runner->group('Норма оплаты группы: норма и запись');

        $row = self::row($runner, $groups);

        if ($row === null) {
            return;
        }

        $runner->assertSame(self::GROUP, $row['Инструмент'], 'Русское имя группы не тронуто');
        $runner->assertSame(self::LATIN, $row['Instrument'], 'Латиница не тронута: норму пишут отдельным действием');
        $runner->assertSame(self::IRM, $row['Ирм'], 'И «Ирм» не тронут');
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
        $runner->group('Норма оплаты группы: норма и запись');

        $runner->assertTrue($groups->saveNorm(self::GROUP, null), 'Норму можно снять: пустое поле — это «нормы нет»');
        $runner->assertNull(
            self::inBase($pdo),
            'Снятая норма — NULL, а не ноль: «нормы нет» и «за работу не платят» — разные вещи'
        );
        $row = self::row($runner, $groups);

        if ($row !== null) {
            $runner->assertNull($row['НормаОплаты'], 'И слой читает её так же: пусто');
        }
    }

    /**
     * Норму группы, которой нет, записать нечем: ответ — «группы нет», а не молчаливая удача.
     */
    private static function orphan(CheckRunner $runner, GroupRepository $groups): void
    {
        $runner->group('Норма оплаты группы: норма и запись');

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
     * Строка выдуманной группы; `null` значит «её не прочитать» — и тогда случай дальше не идёт.
     *
     * Отдельным помощником, а не `assertTrue($row !== null)`: проверка значения разбору типов
     * ничего не говорит, и после неё `$row` для него — та же возможная пустота, а `?? null`
     * на ключе, который в строке есть, — уже не осторожность, а шум. И он же прячет беду:
     * «не прочиталось» выглядело бы как обычное значение, и случай зеленел бы на пустоте.
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    private static function row(CheckRunner $runner, GroupRepository $groups): ?array
    {
        $row = $groups->byRussian(self::GROUP);

        if ($row === null) {
            $runner->fail('Норма группы', 'выдуманная группа не читается обратно: случай не выполнен');

            return null;
        }

        return $row;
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
