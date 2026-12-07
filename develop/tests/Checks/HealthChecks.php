<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Http\Controller\HealthController;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\StatsRepository;
use App\Support\Date\DateText;
use App\Tests\Support\CheckRunner;
use PDO;
use Throwable;

/**
 * Проверки главной страницы: список групп со ссылками на сумму и статистику за весь учётный период.
 *
 * Что здесь можно проверить осмысленно. Разметка на главной — диагностическая и живёт до первого
 * настоящего экрана, поэтому проверяется не она, а правило, которое за ней стоит: **ссылку,
 * напечатанную главной, открывает тот же слой, что и адрес страницы**. Поэтому ссылка не
 * сравнивается с заранее собранной строкой (это была бы вторая копия правила в проверке), а
 * разбирается обратно: латиница отделяется от адреса и уходит в `GroupRepository::byLatin`.
 * Сойдётся — значит, ссылка ведёт к той же группе, что подписана; не сойдётся — на главной
 * напечатан адрес чужой группы, и это видно без базы и без браузера.
 *
 * Отдельно проверяется то, чего в адресе быть не должно:
 *
 *   - параметров у суммы: отсутствующие даты и означают весь учётный период группы (PeriodRange),
 *     а не «какой-нибудь период», и ссылка с `from`/`to` означала бы уже другое;
 *   - уровня статистики, кроме третьего: «весь учётный период» — это уровень годов, и ссылка
 *     на месяцы показывала бы не то, за что её выдают;
 *   - пробелов и кириллицы в самом адресе: имя группы кодируется, иначе адрес поехал бы
 *     по строкам при копировании.
 *
 * Без базы проверки помечаются пропущенными: страница /_tests должна открываться и там, где
 * копии нет. Часть случаев при этом всё равно выполняется — на выдуманных группах.
 */
final class HealthChecks
{
    /**
     * Дата в адресе статистики.
     *
     * Она постоянная, а не «сегодня»: третий уровень дату в расчёт не берёт, и проверка не должна
     * менять ожидание от дня прогона. Настоящая дата на странице — сегодняшняя, но проверяется
     * здесь не она, а то, что дата вообще есть и читается как дата.
     */
    private const TODAY = '2026-12-03';

    public static function run(CheckRunner $runner, ?PDO $pdo): void
    {
        $runner->group('Главная: список групп и ссылки на сумму и статистику');

        self::invented($runner);

        if ($pdo === null) {
            $runner->skip(
                'Главная: ссылки на живых группах',
                'нет соединения с базой: проверяется там, где доступна копия vh42745_1'
            );

            return;
        }

        try {
            self::live($runner, $pdo);
        } catch (Throwable $e) {
            $runner->fail('Главная: ссылки на живых группах', 'запрос не выполнен: ' . $e->getMessage());
        }
    }

    /**
     * Случаи на выдуманных группах — они выполняются и без базы.
     *
     * Имена взяты такими, какими они бывают в базе: кириллица и пробел в латинице. Оба имени
     * кодируются, поэтому проверяется не вид строки, а то, что она читается обратно.
     */
    private static function invented(CheckRunner $runner): void
    {
        $runner->assertSame([], HealthController::groupLinks([], self::TODAY), 'пустой список групп: пустая таблица');

        $simple = [
            'Инструмент' => 'Скрипка',
            'Instrument' => 'Скрипка',
            'Ирм' => 'скрипок',
            'НормаОплаты' => null,
        ];
        $links = HealthController::groupLinks([$simple], self::TODAY);

        $runner->assertSame(1, count($links), 'одна группа — одна строка списка');
        $runner->assertSame('скрипок', $links[0]['Название'], 'подпись группы — «Ирм», как в v2 («Группа скрипок»)');
        $runner->assertSame('Скрипка', rawurldecode(self::tail($links[0]['Сумма'], url('/sum/'))), 'адрес суммы ведёт на ту же группу');
        $runner->assertSame('', self::split(self::tail($links[0]['Сумма'], url('/sum/')), '?')[1], 'в адресе суммы нет параметров: весь учётный период группы');
        $runner->assertTrue(!str_contains($links[0]['Сумма'], 'Скрипка'), 'кириллица в адресе закодирована: «' . $links[0]['Сумма'] . '»');

        // Статистика: латиница, дата и уровень — по частям адреса, а не строкой целиком.
        [$path, $query] = self::split(self::tail($links[0]['Статистика'], url('/statistics/')), '?');
        [$latin, $date] = self::split($path, '/');

        $runner->assertSame('Скрипка', rawurldecode($latin), 'адрес статистики ведёт на ту же группу');
        $runner->assertSame(self::TODAY, $date, 'в адресе статистики стоит переданная дата');
        $runner->assertSame(
            'level=' . StatsRepository::LEVEL_YEARS,
            $query,
            'статистика открывается третьим уровнем — «весь учётный период»'
        );

        // Латиница с пробелом: адрес обязан остаться одним куском.
        $spaced = [
            'Инструмент' => 'Духовые и ударные',
            'Instrument' => 'Духовые и ударные',
            'Ирм' => 'духовых и ударных',
            'НормаОплаты' => 100.0,
        ];
        $spacedLinks = HealthController::groupLinks([$spaced], self::TODAY);

        $runner->assertTrue(
            !str_contains($spacedLinks[0]['Сумма'], ' '),
            'пробел в имени группы закодирован: «' . $spacedLinks[0]['Сумма'] . '»'
        );
        $runner->assertSame(
            'Духовые и ударные',
            rawurldecode(self::tail($spacedLinks[0]['Сумма'], url('/sum/'))),
            'имя с пробелом читается из адреса обратно'
        );
        $runner->assertSame(
            'Духовые и ударные',
            rawurldecode(self::split(self::split(self::tail($spacedLinks[0]['Статистика'], url('/statistics/')), '?')[0], '/')[0]),
            'имя с пробелом читается из адреса статистики обратно'
        );
    }

    /**
     * Случаи на живых группах копии: каждая ссылка разбирается обратно и уходит в тот же слой,
     * которым её открывает страница.
     */
    private static function live(CheckRunner $runner, PDO $pdo): void
    {
        $repository = new GroupRepository($pdo);
        $groups = $repository->all();

        if ($groups === []) {
            $runner->skip('Главная: ссылки на живых группах', 'в таблице Группы нет строк — сверять нечего');

            return;
        }

        $links = HealthController::groupLinks($groups, self::TODAY);

        $runner->assertSame(count($groups), count($links), 'на главной — все группы, ни одна не потеряна');
        $runner->assertSame(
            implode(' | ', array_column($groups, 'Ирм')),
            implode(' | ', array_column($links, 'Название')),
            'порядок и подписи групп — те же, что отдаёт слой'
        );
        // Адреса не повторяются: две одинаковые ссылки означали бы, что вторая группа недостижима.
        $runner->assertSame(
            count($links),
            count(array_unique(array_column($links, 'Сумма'))),
            'ссылки на сумму у групп не повторяются'
        );

        foreach ($groups as $index => $group) {
            $ru = $group['Инструмент'];
            $link = $links[$index] ?? null;

            if ($link === null) {
                $runner->fail(
                    'ссылка группы «' . $ru . '»',
                    'в списке ссылок меньше строк, чем групп: группа без ссылки недостижима'
                );

                continue;
            }

            $sumTail = self::tail($link['Сумма'], url('/sum/'));
            $byLatin = $repository->byLatin(rawurldecode(self::split($sumTail, '?')[0]));

            $runner->assertSame(
                $ru,
                $byLatin === null ? null : $byLatin['Инструмент'],
                'ссылка на сумму открывает ту же группу: «' . $ru . '»'
            );
            $runner->assertSame(
                '',
                self::split($sumTail, '?')[1],
                'в адресе суммы нет параметров: весь учётный период группы «' . $ru . '»'
            );
            $runner->assertTrue(
                !str_contains($link['Сумма'], ' '),
                'адрес суммы без пробелов: «' . $ru . '»'
            );

            [$path, $query] = self::split(self::tail($link['Статистика'], url('/statistics/')), '?');
            [$latin, $date] = self::split($path, '/');
            $statsGroup = $repository->byLatin(rawurldecode($latin));

            $runner->assertSame(
                $ru,
                $statsGroup === null ? null : $statsGroup['Инструмент'],
                'ссылка на статистику открывает ту же группу: «' . $ru . '»'
            );
            $runner->assertTrue(
                DateText::isDate($date),
                'дата в адресе статистики — дата: «' . $date . '» у группы «' . $ru . '»'
            );
            $runner->assertSame(
                'level=' . StatsRepository::LEVEL_YEARS,
                $query,
                'статистика группы «' . $ru . '» — третьим уровнем, «весь учётный период»'
            );
        }
    }

    /**
     * Хвост адреса после общего начала: то, что осталось от ссылки, которую печатает главная.
     *
     * Общее начало берётся помощником `url()`, а не строкой: базовый путь у страницы и у прогона
     * один и тот же, но задаётся он в одном месте, и второй копии ему не нужно.
     */
    private static function tail(string $address, string $prefix): string
    {
        return str_starts_with($address, $prefix) ? substr($address, strlen($prefix)) : '';
    }

    /**
     * Две части строки, разделённые первым вхождением разделителя; разделителя нет — вторая часть
     * пустая.
     *
     * Так разбираются адреса ссылок: «/» отделяет латиницу от даты, «?» — путь от параметров.
     * Возвращаются обе части всегда: проверка не должна падать на чужом адресе — она должна
     * показать, чем он не тот.
     *
     * @return array{string, string}
     */
    private static function split(string $value, string $separator): array
    {
        $at = strpos($value, $separator);

        return $at === false
            ? [$value, '']
            : [substr($value, 0, $at), substr($value, $at + strlen($separator))];
    }
}
