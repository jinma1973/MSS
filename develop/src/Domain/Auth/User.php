<?php
declare(strict_types=1);

namespace App\Domain\Auth;

/**
 * Кто вошёл: фамилия, имя, своя группа и права (architecture.md §10).
 *
 * Своя группа — это `Музыканты.Инструмент`: в базе он хранит **русское** имя группы, а адреса носят
 * латинское (`Группы`, §13 о трёх именах). Поэтому латинское имя в класс не попадает: его переводит
 * тот, кто читает адрес (§5), — иначе в классе завелось бы второе место, где группа названа по-разному.
 */
final class User
{
    public function __construct(
        private readonly string $surname,
        private readonly string $name,
        private readonly string $instrument,
        private readonly Rights $rights,
    ) {
    }

    public function surname(): string
    {
        return $this->surname;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * Подпись человека: «Фамилия Имя». Так подписывается отметка о редакторе дня.
     */
    public function fullName(): string
    {
        return trim($this->surname . ' ' . $this->name);
    }

    /**
     * Своя группа: русское имя инструмента из строки музыканта.
     */
    public function group(): string
    {
        return $this->instrument;
    }

    public function rights(): Rights
    {
        return $this->rights;
    }

    public function can(string $right): bool
    {
        return $this->rights->has($right);
    }
}
