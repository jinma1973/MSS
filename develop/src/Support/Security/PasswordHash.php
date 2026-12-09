<?php
declare(strict_types=1);

namespace App\Support\Security;

/**
 * Пароли при входе: старый хэш v2, новый bcrypt и ключ поиска (architecture.md §10, решения 57–63).
 *
 * Старый хэш — `md5` пароля без преобразования кодировки (`lib/classSecurityManager.php`, строки 16
 * и 163): `utf8_encode` в том же файле стоял только в генераторе паролей. Пароли из генератора состоят
 * из одних ASCII, и оба варианта дают один и тот же хэш, но пароль, набранный руками, мог пройти
 * преобразование, поэтому проверяются оба варианта — стоят они ничего, а расхождение со старым входом
 * исключают полностью.
 *
 * Ключ поиска — `hash_hmac('sha256', пароль, секрет)`: по нему вход находит человека одним запросом,
 * не храня пароль открытым. Секрет живёт в `local.php` и в класс не попадает: класс получает его
 * готовым. Пустой секрет — это не ошибка, а состояние без ключа: тогда вход идёт перебором строк
 * (решение 58).
 */
final class PasswordHash
{
    /** Сколько знаков в выдаваемом пароле: столько же, сколько принимала форма v2. */
    public const LENGTH = 6;

    /** Сколько знаков у старого хэша: `md5`. */
    private const OLD_LENGTH = 32;

    /** Верхняя и нижняя границы стоимости bcrypt, которые принимает PHP. */
    private const MIN_COST = 4;
    private const MAX_COST = 31;

    /**
     * Знаки пароля — словами v2 (`lib/classSecurityManager.php`, строка 85): цифры и латиница
     * без большой `I` и маленькой `l`, чтобы выданный пароль нельзя было прочитать двумя способами.
     * Шестьдесят знаков — те же шестьдесят, что в v2.
     */
    private const SIGNS = '0123456789ABCDEFGHJKLMNOPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /**
     * Выдать новый пароль: шесть знаков словами v2.
     *
     * Источник случайности — `random_int`, а не `rand` из v2: набор знаков тот же, а предсказать
     * выдачу сложнее.
     */
    public static function issue(): string
    {
        $last = strlen(self::SIGNS) - 1;
        $password = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $password .= self::SIGNS[random_int(0, $last)];
        }

        return $password;
    }

    /**
     * Записать пароль в базу: bcrypt заданной стоимости.
     *
     * Ветки «не смог» здесь нет нарочно: с PHP 8.0 `password_hash` либо отдаёт строку, либо
     * бросает `ValueError` на неизвестный способ, а стоимость мы сами держим в допустимых
     * границах (`fitCost`). Проверка на `false` была бы мёртвой — и статический анализ это
     * подтвердил (07.12.2026).
     */
    public static function hash(string $password, int $cost): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => self::fitCost($cost)]);
    }

    /**
     * Ключ поиска для колонки `ПарольПоиск`; пустой секрет — ключа нет.
     *
     * Длина ключа — шестьдесят четыре знака шестнадцатеричного `sha256`, ровно по ширине колонки.
     */
    public static function lookupKey(string $password, string $secret): string
    {
        if ($secret === '') {
            return '';
        }

        return hash_hmac('sha256', $password, $secret);
    }

    /**
     * Подходит ли набранный пароль к строке из базы: и старый хэш, и bcrypt.
     *
     * Пустой набранный пароль и пустая строка в базе не совпадают ни с чем — так пустые пароли
     * шестнадцати музыкантов не пускают никого (решение 60).
     */
    public static function matches(string $stored, string $password): bool
    {
        if ($stored === '' || $password === '') {
            return false;
        }

        if (self::isOld($stored)) {
            return self::matchesOld($stored, $password);
        }

        return password_verify($password, $stored);
    }

    /**
     * Старый ли хэш в строке: тридцать два знака md5.
     */
    public static function isOld(string $stored): bool
    {
        return preg_match('/^[0-9a-f]{' . self::OLD_LENGTH . '}$/i', $stored) === 1;
    }

    /**
     * Стоит ли переписать строку: хэш старый или дешевле заданной стоимости.
     */
    public static function needsRehash(string $stored, int $cost): bool
    {
        if (self::isOld($stored)) {
            return true;
        }

        return password_needs_rehash($stored, PASSWORD_BCRYPT, ['cost' => self::fitCost($cost)]);
    }

    /**
     * Проверка против старого хэша: два варианта кодировки, сравнение постоянное.
     */
    private static function matchesOld(string $stored, string $password): bool
    {
        $stored = strtolower($stored);

        foreach (self::oldCandidates($password) as $candidate) {
            if (hash_equals($stored, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Оба варианта старого хэша — открыто, потому что ими ищет и сам вход: строки, у которых ключа
     * ещё нет, находятся запросом по старому хэшу, без bcrypt (решение 66).
     *
     * @return list<string>
     */
    public static function oldCandidates(string $password): array
    {
        return [
            md5($password),
            md5(mb_convert_encoding($password, 'UTF-8', 'ISO-8859-1')),
        ];
    }

    /**
     * Стоимость в границах, которые принимает PHP: значение приходит из настроек, а они правятся руками.
     */
    private static function fitCost(int $cost): int
    {
        return max(self::MIN_COST, min(self::MAX_COST, $cost));
    }
}
