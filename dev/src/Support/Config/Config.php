<?php
declare(strict_types=1);

namespace App\Support\Config;

use RuntimeException;

/**
 * Настройки приложения: config.php, поверх него local.php.
 *
 * local.php не обязателен, но именно в нём живут реквизиты БД, поэтому каталог
 * config всегда лежит вне веб-корня. Значения ищутся по точечному ключу: db.name.
 */
final class Config
{
    /**
     * @param array<string, mixed> $values
     */
    private function __construct(
        private readonly array $values,
        private readonly string $directory,
    ) {
    }

    /**
     * @param list<string> $candidates каталоги-кандидаты в порядке приоритета
     */
    public static function load(array $candidates): self
    {
        foreach ($candidates as $dir) {
            if (!is_file($dir . '/config.php')) {
                continue;
            }

            $values = self::requireArray($dir . '/config.php');
            $local = $dir . '/local.php';
            if (is_file($local)) {
                $values = array_replace_recursive($values, self::requireArray($local));
            }

            return new self($values, $dir);
        }

        throw new RuntimeException(
            'Не найден config.php. Проверены каталоги: ' . implode(', ', $candidates)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function requireArray(string $file): array
    {
        $value = require $file;
        if (!is_array($value)) {
            throw new RuntimeException('Файл настроек должен возвращать массив: ' . $file);
        }

        return $value;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function isDebug(): bool
    {
        return (bool) $this->get('app.debug', false);
    }
}
