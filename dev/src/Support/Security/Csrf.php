<?php
declare(strict_types=1);

namespace App\Support\Security;

/**
 * Защита форм от подделки запроса: один токен на сессию, сравнение постоянное.
 */
final class Csrf
{
    private const KEY = '_csrf';

    public static function token(): string
    {
        if (!isset($_SESSION[self::KEY]) || !is_string($_SESSION[self::KEY])) {
            $_SESSION[self::KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::KEY];
    }

    public static function check(mixed $token): bool
    {
        if (!is_string($token) || $token === '') {
            return false;
        }

        $expected = $_SESSION[self::KEY] ?? null;

        return is_string($expected) && hash_equals($expected, $token);
    }
}
