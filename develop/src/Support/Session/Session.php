<?php
declare(strict_types=1);

namespace App\Support\Session;

/**
 * Нативная сессия PHP с явными параметрами.
 *
 * Настройки хостинга слабые: cookie_httponly и cookie_samesite не заданы,
 * cookie_secure=0, use_strict_mode=0, сборка мусора выключена, save_path общий
 * на всю подписку. Поэтому всё задаётся здесь, в коде, а не в php.ini.
 */
final class Session
{
    /**
     * @param array{name: string, idle: int, path?: string, secure?: bool} $options
     */
    public static function start(array $options): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $idle = max(60, (int) $options['idle']);

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.gc_maxlifetime', (string) $idle);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '5');

        session_name((string) $options['name']);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $options['path'] ?? '/',
            'domain' => '',
            'secure' => $options['secure'] ?? true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
        self::expireIdle($idle);
    }

    /**
     * Своя проверка бездействия: сборщик мусора чистит файлы, но не отличает
     * живую сессию от давно брошенной.
     */
    private static function expireIdle(int $idle): void
    {
        $now = time();
        $last = (int) ($_SESSION['_last'] ?? 0);

        if ($last > 0 && ($now - $last) > $idle) {
            $_SESSION = [];
            session_regenerate_id(true);
        }

        $_SESSION['_last'] = $now;
    }

    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }
}
