<?php
declare(strict_types=1);

/**
 * Автозагрузчик PSR-4 без Composer.
 *
 * Приложению не нужны сторонние библиотеки, поэтому vendor/ в рабочей копии нет:
 * ни Composer, ни PHPUnit не требуются — ни на машине, ни на хостинге.
 *
 *   App\        -> src/
 *   App\Tests\  -> tests/
 */

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'App\\Tests\\' => __DIR__ . '/tests/',
        'App\\' => __DIR__ . '/src/',
    ];

    foreach ($prefixes as $prefix => $baseDir) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        $file = $baseDir . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require $file;
            return;
        }
    }
});
