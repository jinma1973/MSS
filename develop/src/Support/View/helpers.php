<?php
declare(strict_types=1);

/**
 * Помощники шаблонов.
 *
 * Живут в глобальном пространстве имён намеренно: в шаблоне нужно короткое e(),
 * а не полное имя функции. Загружаются один раз из точки входа.
 */

if (!function_exists('e')) {
    /**
     * Экранирование для HTML. Кириллица сохраняется, кавычки экранируются.
     */
    function e(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('url')) {
    /**
     * Адрес внутри приложения с учётом базового пути.
     */
    function url(string $path = '/'): string
    {
        $base = defined('APP_BASE') ? (string) APP_BASE : '';

        return $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('asset')) {
    /**
     * Адрес файла из assets/ с меткой времени: сбрасывает кэш при правке.
     */
    function asset(string $path): string
    {
        $base = defined('APP_BASE') ? (string) APP_BASE : '';
        $path = ltrim($path, '/');
        $file = defined('APP_ROOT') ? (string) APP_ROOT . '/assets/' . $path : '';
        $version = ($file !== '' && is_file($file)) ? (string) filemtime($file) : '';

        return $base . '/assets/' . $path . ($version !== '' ? '?v=' . $version : '');
    }
}
