<?php
declare(strict_types=1);

namespace App\Domain\Auth;

use InvalidArgumentException;

/**
 * Четыре права доступа словами v2 и охват каждого (architecture.md §16).
 *
 * Слова те же, что в колонках `Музыканты` — `Просмотр`, `Изменение`, `Администрирование`,
 * `Техобслуживание`: `lib/classUser.php` читал их из строки музыканта, и больше права нигде не
 * хранились. Так и остаётся: новой колонки не нужно, а «своя группа» получается сама собой — строка
 * у человека своя в каждой группе, поэтому администратор альта может быть никем в виолончели.
 *
 * Охват разный: «Техобслуживание» — глобальное право и старшее, оно покрывает все группы; остальные
 * три работают только в своей. Это решение заказчика (§16), и оно определяет раскладку экранов.
 */
final class Rights
{
    public const VIEW = 'Просмотр';
    public const EDIT = 'Изменение';
    public const ADMIN = 'Администрирование';
    public const SERVICE = 'Техобслуживание';

    /** @var array<string, bool> */
    private readonly array $granted;

    public function __construct(bool $view, bool $edit, bool $admin, bool $service)
    {
        $this->granted = [
            self::VIEW => $view,
            self::EDIT => $edit,
            self::ADMIN => $admin,
            self::SERVICE => $service,
        ];
    }

    /**
     * Права из строки музыканта: колонки называются теми же словами, что и сами права.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            self::flag($row, self::VIEW),
            self::flag($row, self::EDIT),
            self::flag($row, self::ADMIN),
            self::flag($row, self::SERVICE),
        );
    }

    /**
     * Есть ли у человека это право.
     *
     * Неизвестное имя права — ошибка в коде, а не отказ в доступе: отказ выглядел бы как «прав нет»,
     * и опечатку в маршруте никто бы не заметил.
     */
    public function has(string $right): bool
    {
        if (!array_key_exists($right, $this->granted)) {
            throw new InvalidArgumentException('Неизвестное право: ' . $right);
        }

        return $this->granted[$right];
    }

    /**
     * Покрывает ли право эту группу: «Техобслуживание» — все, остальные — только свою.
     */
    public function covers(string $group, string $ownGroup): bool
    {
        if ($this->granted[self::SERVICE]) {
            return true;
        }

        return $group !== '' && $group === $ownGroup;
    }

    /**
     * Слова всех прав, которые у человека есть: для раскладки, которая их показывает.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];

        foreach ($this->granted as $right => $granted) {
            if ($granted) {
                $names[] = $right;
            }
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function flag(array $row, string $right): bool
    {
        return (bool)($row[$right] ?? false);
    }
}
