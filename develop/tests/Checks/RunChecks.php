<?php
declare(strict_types=1);

namespace App\Tests\Checks;

use App\Tests\Support\CheckRunner;

/**
 * Правила самого прогона: сказанное PHP — находка (решение 137).
 *
 * Правило это сторожит себя с трёх сторон. Первая — механика в прогонщике: перехват сообщений,
 * разряды, о которых прогон судит, и место находки. Вторая — обе точки входа (`tests/run.php`
 * и `TestsController`): счёт заводится до первого случая, иначе сообщение из самого этого случая
 * уйдёт в лог, а отчёт о нём промолчит. Третья — живой образец: своему прогонщику говорится
 * забытое место, и видно, что оно стало непройденным случаем с текстом беды и местом, а не
 * строкой отчёта.
 *
 * Поводом было 25.12.2026 (§12): прогон напечатал восемь пар предупреждений PHP
 * (`Undefined variable $statsLink`, `Trying to access array offset on value of type null`)
 * на строке 110 `views/day/show.php` и остался зелёным — «Пройдено: 1869, не пройдено: 0».
 * Печать сообщения и сверка — разные вещи, и в числах прогона первой не видно. С того дня
 * предупреждение само становится находкой, а этот случай сторожит, чтобы правило не отменилось
 * молча: «заводить их стоит вместе со следующим заходом в каркас, а не задним числом — случай,
 * написанный под уже выложенную правку, её не проверяет».
 *
 * Ни базы, ни настроек случаю не нужно: он читает файлы текстом, как `MenuChecks` читает
 * `index.php`, — подключить точку входа значит запустить прогон внутри прогона. Порог «сколько
 * мест закрывают счёт» взят с запасом нарочно (см. `closePhp()` в прогонщике): мест со временем
 * станет больше, и краснеть от этого случай не должен. Смысл у порога один — что разбор нашёл
 * живой файл, а не пустоту.
 */
final class RunChecks
{
    /**
     * Точки входа прогона: консоль и страница. Ключ — как о ней говорят в отчёте, значение —
     * файл от корня приложения.
     */
    private const ENTRY_POINTS = [
        'консоль `tests/run.php`' => 'tests/run.php',
        'страница `/_tests`' => 'src/Http/Controller/TestsController.php',
    ];

    /**
     * Разряды, о которых прогон должен судить: предупреждение, замечание и устаревшее,
     * у каждого — своя и «пользовательская» половина.
     */
    private const JUDGED = [
        E_WARNING,
        E_NOTICE,
        E_DEPRECATED,
        E_USER_WARNING,
        E_USER_NOTICE,
        E_USER_DEPRECATED,
    ];

    public static function run(CheckRunner $runner): void
    {
        $runner->group('Прогон: сказанное PHP становится находкой');

        self::mechanics($runner);
        self::entryPoints($runner);
        self::places($runner);
        self::sample($runner);
    }

    /**
     * Механика: кто перехватывает, о чём судит и чем прогонщик при этом остаётся.
     */
    private static function mechanics(CheckRunner $runner): void
    {
        $source = self::read('tests/Support/CheckRunner.php');

        $runner->assertTrue(
            str_contains($source, 'set_error_handler(') && str_contains($source, 'error_reporting(E_ALL)'),
            'сообщения PHP перехватывает прогонщик, а разряд берётся не из настроек хостинга'
        );
        $runner->assertTrue(
            str_contains($source, '(error_reporting() & $severity) === 0'),
            'сказанное под `@` находкой не становится: это довод случая, а не забытое место'
        );

        // Прогонщик собирает, а не печатает (его докблок): напечатанное сообщение снова сделало бы
        // прогон зелёным при находке — ровно та беда 25.12.2026, из которой это правило и вышло.
        $runner->assertSame(
            0,
            preg_match('/\b(?:echo|print|print_r|var_dump|fwrite)\b/', $source),
            'прогонщик находки не печатает, а отдаёт: о них говорит отчёт'
        );

        foreach (self::JUDGED as $severity) {
            $runner->assertTrue(
                CheckRunner::phpWord($severity) !== '',
                'о разряде ' . $severity . ' прогон судит, и слова о нём есть: ' . CheckRunner::phpWord($severity)
            );
        }

        // Смертельные разряды прогон не перехватывает: работу останавливает PHP, и вести их
        // отчёту нечем — после них отчёта уже не будет.
        $runner->assertSame(
            '',
            CheckRunner::phpWord(E_USER_ERROR),
            'смертельный разряд ведёт сам PHP, а не отчёт'
        );

        $runner->assertTrue(
            substr_count($source, '$this->closePhp();') >= 3,
            'счёт закрывается всюду, где собирается отчёт: и в разделах, и в итогах'
        );
    }

    /**
     * Обе точки входа заводят счёт до первого случая: правило стоит на том, что счёт заведён
     * раньше работы, а не после неё.
     */
    private static function entryPoints(CheckRunner $runner): void
    {
        foreach (self::ENTRY_POINTS as $where => $file) {
            $source = self::read($file);
            $watch = strpos($source, '->watchPhp()');
            $first = strpos($source, '::run($runner');

            $runner->assertTrue($watch !== false, 'счёт сообщений PHP заведён: ' . $where);
            $runner->assertTrue(
                is_int($watch) && is_int($first) && $watch < $first,
                'и заведён он до первого случая: ' . $where
            );
        }
    }

    /**
     * Место находки: путь от корня приложения — так его видно в записке (§12) и рядом с той
     * строкой, о которой PHP говорит.
     */
    private static function places(CheckRunner $runner): void
    {
        $root = dirname(__DIR__, 2);

        $runner->assertSame(
            'views/day/show.php:110',
            CheckRunner::phpPlace($root . '/views/day/show.php', 110),
            'своё место названо путём от корня приложения'
        );
        $runner->assertSame(
            '/usr/share/php/чужое.php:7',
            CheckRunner::phpPlace('/usr/share/php/чужое.php', 7),
            'чужое остаётся полным путём: угадывать в нём корень нечего'
        );
        $runner->assertSame(
            'строка 12',
            CheckRunner::phpPlace('', 12),
            'безымянное место названо строкой, а не пустотой'
        );
    }

    /**
     * Живой образец: прогонщик заводится свой — сначала молчащий, потом сказавший беду.
     *
     * Заведённый перехват снимается сразу, как только образец своё сказал: `restore_error_handler()`
     * снимает **один** перехватчик, а перехват настоящего прогона стоит под ним. Оставленный
     * наверху, он забрал бы себе всё сказанное дальше — и правило замолчало бы как раз там, где
     * оно и нужно.
     */
    private static function sample(CheckRunner $runner): void
    {
        $quiet = new CheckRunner();
        $quiet->watchPhp();
        $silent = $quiet->results();

        // Молчащий образец своё сказал — и снимается сразу, не дожидаясь второго.
        restore_error_handler();

        $runner->assertSame(1, count($silent), 'прогон без сообщений PHP добавляет одну строку отчёта');
        $runner->assertSame(CheckRunner::PHP_GROUP, $silent[0]['group'], 'строка эта — в разделе предупреждений');
        $runner->assertSame('Предупреждений PHP нет', $silent[0]['name'], 'и говорит она, что предупреждений нет');
        $runner->assertTrue($silent[0]['ok'], 'зелёная она, а не красная');

        $sample = new CheckRunner();
        $sample->watchPhp();
        $sample->group('Образец');

        trigger_error('Образец беды', E_USER_WARNING);

        restore_error_handler();
        $found = $sample->results();

        $runner->assertSame(1, count($found), 'сказанное PHP — находка, а не строка, о которой молчат');
        $runner->assertSame(CheckRunner::PHP_GROUP, $found[0]['group'], 'находка уходит в раздел предупреждений');
        $runner->assertSame('', $found[0]['expected'], 'это не сверка: ожидаемого в находке нет');
        $runner->assertSame('Образец беды', $found[0]['actual'], 'в находке стоит само сообщение PHP');
        $runner->assertTrue(
            str_starts_with($found[0]['name'], 'Предупреждение PHP: ')
            && str_contains($found[0]['name'], 'tests/Checks/RunChecks.php:'),
            'названа она словами о беде и местом от корня приложения: ' . $found[0]['name']
        );
        $runner->assertTrue(!$found[0]['ok'], 'находка — непройденный случай');
        $runner->assertSame(1, $sample->summary()['failed'], 'и в итогах прогона она стоит непройденной');
    }

    /**
     * Файл от корня приложения текстом: подключить точку входа — значит запустить прогон внутри
     * прогона, а случаю довольно прочитать написанное.
     */
    private static function read(string $relative): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relative;

        // Ненайденный файл — это пустота, а пустота сверки не проходит: случай краснеет, а не
        // пропускается. Так и надо: файл, у которого сменилось имя, — уже беда прогона.
        return is_file($path) ? (string) file_get_contents($path) : '';
    }
}
