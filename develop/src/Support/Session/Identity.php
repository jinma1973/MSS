<?php
declare(strict_types=1);

namespace App\Support\Session;

/**
 * Вошедший в сессии: положить, взять, забыть (architecture.md §10, решение 67).
 *
 * Здесь лежит только личность — фамилия, имя и своя группа (русское имя инструмента, оно же
 * первичный ключ таблицы «Музыканты»). Прав здесь нет намеренно: право — это «что человеку сейчас
 * можно», и его меняет администратор, а сессия живёт до выхода. Если носить права с собой, снятое
 * право продолжало бы работать, и обещание экрана музыкантов — «снял, и сразу нельзя» — было бы
 * неправдой. Поэтому право спрашивается каждый раз в базе, и спрашивает его AuthGate.
 *
 * Рядом с личностью лежит Hash — это `md5` от номера сессии. То же значение уходит в журнал входов
 * (`Authentication.Hash`): по нему видно, какая сессия какому входу отвечает, а сам номер сессии
 * в базе не лежит (решение 62). Хэш считается уже от нового номера: смена номера — здесь, в `put()`,
 * а не у вызывающего. Забыть её нельзя, а вспомнить — легко, поэтому она и стоит здесь.
 *
 * Хранилище — обычный массив в `$_SESSION`. Значения проверяются на чтении: испорченное или
 * наполовину записанное место считается пустым, а не роняет страницу. Человека по этому месту
 * не угадывают — его ищет тот, кто читает строку музыканта.
 *
 * Класс ничего не знает ни о базе, ни о правах: он только помнит, кто вошёл. Так его и проверяют —
 * без соединения с базой.
 */
final class Identity
{
    /** Место в сессии; имя с подчёркиванием — чтобы не спутать с полями самой сессии. */
    private const KEY = '_identity';

    private function __construct(
        private readonly string $surname,
        private readonly string $name,
        private readonly string $instrument,
        private readonly string $hash,
        private readonly int $since,
    ) {
    }

    /**
     * Запомнить вошедшего.
     *
     * Номер сессии меняется здесь же: вход — это смена номера, иначе номер, подсмотренный до входа
     * (или доставшийся от чужой сессии), продолжал бы работать после него. Поэтому вызывать этот
     * метод нужно после `Session::start()` и до ответа человеку; сессия уже начата — условие входа.
     *
     * Возвращается сама личность — с готовым `Hash` для строки журнала: считать его вызывающему
     * нечем и незачем.
     */
    public static function put(string $surname, string $name, string $instrument): self
    {
        Session::regenerate();

        $identity = new self($surname, $name, $instrument, self::hashOfSession(), time());

        $_SESSION[self::KEY] = [
            'surname' => $identity->surname,
            'name' => $identity->name,
            'instrument' => $identity->instrument,
            'hash' => $identity->hash,
            'since' => $identity->since,
        ];

        return $identity;
    }

    /**
     * Кто вошёл, или `null`.
     *
     * Половина записи — это не вход: если в сессии оказалось не то, чего мы ждём, личность считается
     * незапомненной. Фамилия и имя обязательны, потому что ими человек и опознаётся; группа может
     * быть пустой строкой — тогда у человека просто нет своей группы, и права на чужую ему не выпадут
     * (`Rights::covers()` такое не пропускает).
     */
    public static function get(): ?self
    {
        $stored = $_SESSION[self::KEY] ?? null;

        if (!is_array($stored)) {
            return null;
        }

        $surname = $stored['surname'] ?? null;
        $name = $stored['name'] ?? null;
        $instrument = $stored['instrument'] ?? null;
        $hash = $stored['hash'] ?? null;
        $since = $stored['since'] ?? null;

        if (!is_string($surname) || !is_string($name) || !is_string($instrument) || !is_string($hash)) {
            return null;
        }
        if ($surname === '' || $name === '') {
            return null;
        }

        return new self($surname, $name, $instrument, $hash, is_int($since) ? $since : 0);
    }

    /**
     * Забыть вошедшего — выход.
     *
     * Номер сессии меняется и здесь: после выхода прежний номер не должен годиться ни для чего.
     * Остальное содержимое сессии не трогается — им пользуются отметка о подделке запроса и слово
     * о том, что человек вышел, и выкидывать их вместе с личностью незачем.
     */
    public static function forget(): void
    {
        unset($_SESSION[self::KEY]);

        Session::regenerate();
    }

    /**
     * `md5` от номера сессии — то, что уходит в журнал входов (`Authentication.Hash`).
     *
     * Сессия должна быть уже начата (`Session::start()`): без неё номера нет, и считать нечего.
     * Тридцать два знака укладываются в колонку `Hash varchar(32)`.
     */
    public static function hashOfSession(): string
    {
        return md5(session_id());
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
     * Своя группа: русское имя инструмента из строки музыканта. Не латиница — латиница живёт
     * в адресах, и переводит её тот, кто читает адрес (§5).
     */
    public function instrument(): string
    {
        return $this->instrument;
    }

    /**
     * Отметка сессии для журнала входов (решение 62).
     */
    public function hash(): string
    {
        return $this->hash;
    }

    /**
     * Когда человек вошёл — по часам сервера. Показывается словами, а не само по себе; срок
     * бездействия считает сессия, а не это число.
     */
    public function since(): int
    {
        return $this->since;
    }

    /**
     * Подпись человека: «Фамилия Имя» — так подписывается отметка о редакторе дня.
     */
    public function fullName(): string
    {
        return trim($this->surname . ' ' . $this->name);
    }

    /**
     * Тот ли это человек: сравнение по ключу таблицы, а не по подписи.
     */
    public function is(string $surname, string $name, string $instrument): bool
    {
        return $this->surname === $surname
            && $this->name === $name
            && $this->instrument === $instrument;
    }
}
