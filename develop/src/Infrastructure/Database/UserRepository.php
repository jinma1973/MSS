<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use App\Domain\Auth\Rights;
use App\Domain\Auth\User;
use App\Support\Security\PasswordHash;
use PDO;
use PDOException;

/**
 * Вход: кто это и что ему можно (architecture.md §10, решения 57–66).
 *
 * Одно поле «Пароль» — значит, пароль человека и опознаёт: строку ищут по ключу поиска
 * `ПарольПоиск` = `hash_hmac('sha256', пароль, секрет)` — один запрос, без bcrypt (решение 57).
 * Нет секрета или он сменился — ключа у строк нет либо он устарел, и тогда идёт перебор строк
 * с `password_verify` (решение 58): сорок строк стоят около двух секунд, столько же, сколько v2
 * спал нарочно. Секрет в класс не попадает — он приходит готовым из точки входа, где читается
 * `local.php`; здесь он только используется.
 *
 * Ключа у строки нет не только тогда, когда нет секрета: строки, которые ещё не входили после
 * перехода на bcrypt, хранят старый `md5`. Такие строки находятся запросом по старому хэшу —
 * тоже без bcrypt (решение 66), и это не украшение: без такого запроса половина пары «два
 * музыканта с одним паролем» осталась бы невидимой, и второй вошёл бы под именем первого —
 * молча, а отметка редактора дня обязана называть человека верно (решение 59).
 *
 * Ничего о страницах и заголовках класс не знает: адрес и строку браузера ему приносят готовыми,
 * как `DayWriter` — отметку о редакторе. Читать `$_SERVER` здесь значило бы завести второй
 * источник этих значений в коде.
 *
 * Что класс не делает: не считает задержку при неверном пароле, не заводит сессию и не решает,
 * что показать человеку. Это дело того, кто спрашивает.
 */
final class UserRepository
{
    /**
     * Столбцы строки музыканта — одни и те же во всех запросах класса.
     *
     * Права здесь все семь: четыре обычных и три «чужих» (решение 84). Список у входа и у прав
     * один — второго такого списка в классе не заводится, — и отсюда порядок выкладки: правка схемы
     * (блок 7, §9) применяется **до** этого файла, иначе чтение строки упадёт на незнакомой колонке.
     */
    private const COLUMNS = 'Фамилия, Имя, Инструмент, Пароль, ПарольПоиск, Просмотр, Изменение,'
        . ' Администрирование, Техобслуживание, ПросмотрЧужой, ИзменениеЧужой, АдминистрированиеЧужой';

    /**
     * Журнал входов: все восемь колонок `Authentication` явным списком — при строгом режиме
     * каждое значение задаётся явно (architecture/09).
     */
    private const JOURNAL_COLUMNS = 'Фамилия, Имя, Инструмент, IP, Timestamp, Hash, Дата, UserAgent';

    /**
     * Колонки журнала, длину которых спрашиваем у базы: они строковые. `Timestamp` и `Hash`
     * в списке тоже: у числовой колонки длины не будет и значение пишется как есть, а если
     * `Timestamp` оказался строкой, значение влезет в неё, а не оборвётся.
     */
    private const JOURNAL_TEXT = ['Фамилия', 'Имя', 'Инструмент', 'IP', 'UserAgent', 'Timestamp', 'Hash'];

    /** Нарушение уникальности: такой ключ поиска уже занят (решение 64). */
    private const DUPLICATE = '23000';

    /**
     * @param string $secret секрет ключа поиска из `local.php`; пустая строка — «секрета нет»
     * @param int    $cost   стоимость bcrypt из настроек
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $secret = '',
        private readonly int $cost = 10,
    ) {
    }

    /**
     * Кто это: строки, чей пароль подошёл. Обычно одна — их может быть и две, и ноль.
     *
     * Больше одной строки — это не «выберем первую»: кто именно вошёл, неизвестно, а угадывать
     * здесь нельзя (решение 59). Что с этим делать, решает тот, кто спрашивает.
     *
     * @return list<User>
     */
    public function byPassword(string $password): array
    {
        if ($password === '') {
            return [];
        }

        $rows = $this->verify($this->candidates($password), $password);

        if ($rows === []) {
            // Ключа нет или он устарел: перебор строк. Здесь и стоит bcrypt (решение 58).
            $rows = $this->verify($this->all(), $password);
        }

        $users = [];
        foreach ($rows as $row) {
            $users[] = self::user($row);
        }

        return $users;
    }

    /**
     * Человек по трём колонкам — первичному ключу таблицы. Пароли здесь ни при чём: так ищет
     * консольная выдача пароля, которой назвали фамилию, имя и инструмент (решение 63).
     */
    public function byName(string $surname, string $name, string $instrument): ?User
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM Музыканты'
            . ' WHERE Фамилия = ? AND Имя = ? AND Инструмент = ? LIMIT 1'
        );
        $statement->execute([$surname, $name, $instrument]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return $row === false ? null : self::user($row);
    }

    /**
     * Люди, которым войти нечем: пароль пустой (решение 60). Это первый из двух случаев, когда
     * пароль надо выдать — в v2 таких шестнадцать.
     *
     * @return list<User>
     */
    public function withoutPassword(): array
    {
        $users = [];
        foreach ($this->select("WHERE Пароль IS NULL OR Пароль = ''", []) as $row) {
            $users[] = self::user($row);
        }

        return $users;
    }

    /**
     * Записать пароль в новом виде: bcrypt и ключ поиска. Возвращает false, если такой пароль уже
     * есть у другого музыканта, — это отказ во входе, а не беда базы (решения 64–65).
     *
     * Зовётся после удачного входа и ничего не делает, если строка уже в новом виде: вход не должен
     * переписывать базу на каждом заходе. Ключ пишется как `NULL`, когда секрета нет: пустые строки
     * уникальный ключ считает одинаковыми, и второй человек без секрета не записался бы вовсе.
     *
     * Второй зовущий — консольная выдача пароля (`tools/password.php`): запись та же самая, а false
     * там значит другое — «такой пароль занят, возьмите другой», — и пароль выдаётся другой (решение 64).
     */
    public function refresh(User $user, string $password): bool
    {
        $row = $this->row($user);

        if ($row === null) {
            // Строки уже нет — писать нечего; беду заметит тот, кто попробует записать журнал.
            return true;
        }

        $stored = (string) ($row['Пароль'] ?? '');
        $key = PasswordHash::lookupKey($password, $this->secret);

        if (!PasswordHash::needsRehash($stored, $this->cost) && (string) ($row['ПарольПоиск'] ?? '') === $key) {
            return true;
        }

        if ($key !== '' && $this->keyTaken($key, $user)) {
            return false;
        }

        try {
            $this->pdo->prepare(
                'UPDATE Музыканты SET Пароль = ?, ПарольПоиск = ?'
                . ' WHERE Фамилия = ? AND Имя = ? AND Инструмент = ?'
            )->execute([
                PasswordHash::hash($password, $this->cost),
                $key === '' ? null : $key,
                $user->surname(),
                $user->name(),
                $user->group(),
            ]);
        } catch (PDOException $e) {
            // Схема может быть применена не до конца: тогда о занятом ключе скажет база, и это
            // тот же отказ, что и выше, — а не страница 500 посреди входа (решение 65).
            if ((string) $e->getCode() === self::DUPLICATE) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Строка в журнал входов: один вход — одна строка (решение 62).
     *
     * `Hash` — первичный ключ журнала, и он же `md5` номера сессии: номер сессии в базе не лежит,
     * а по хэшу видно, какая сессия какому входу отвечает. Номер тот же дважды не выдаётся, но
     * если строка с таким ключом уже есть, вход не должен падать страницей 500 — тогда строка
     * обновляется, как это делал v2.
     *
     * `Timestamp` пишется той же строкой, что писал v2 — `microtime()`: колонка `varchar(30)`, и строка
     * в двадцать семь знаков в неё влезает с запасом. Числа здесь не нужны: время в журнале читают
     * по `Дата`, а эту колонку трога только для того, чтобы старый вход продолжал видеть свой журнал
     * таким, каким он его и оставлял.
     */
    public function logLogin(User $user, string $address, string $browser, string $sessionHash): void
    {
        $limits = $this->journalLimits();

        $this->pdo->prepare(
            'INSERT INTO Authentication (' . self::JOURNAL_COLUMNS . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE IP = VALUES(IP), Timestamp = VALUES(Timestamp),'
            . ' Дата = VALUES(Дата), UserAgent = VALUES(UserAgent)'
        )->execute([
            self::fit($user->surname(), $limits['Фамилия'] ?? null),
            self::fit($user->name(), $limits['Имя'] ?? null),
            self::fit($user->group(), $limits['Инструмент'] ?? null),
            self::fit($address, $limits['IP'] ?? null),
            self::fit((string) microtime(), $limits['Timestamp'] ?? null),
            self::fit($sessionHash, $limits['Hash'] ?? null),
            date('Y-m-d H:i:s'),
            self::fit($browser, $limits['UserAgent'] ?? null),
        ]);
    }

    /**
     * Дешёвый поиск: по ключу и по старому хэшу. Ни одного `password_verify` — иначе «быстрый»
     * путь стоил бы тех же двух секунд, что и перебор.
     *
     * Одну строку могут найти оба запроса, поэтому строки складываются по человеку, а не списком:
     * иначе одна и та же строка выглядела бы как два совпадения и вход отказывал бы на ровном месте.
     *
     * @return list<array<string, mixed>>
     */
    private function candidates(string $password): array
    {
        $rows = [];

        $key = PasswordHash::lookupKey($password, $this->secret);
        if ($key !== '') {
            foreach ($this->select('WHERE ПарольПоиск = ?', [$key]) as $row) {
                $rows[self::identity($row)] = $row;
            }
        }

        $hashes = PasswordHash::oldCandidates($password);
        $marks = implode(', ', array_fill(0, count($hashes), '?'));

        foreach ($this->select('WHERE Пароль IN (' . $marks . ')', $hashes) as $row) {
            $rows[self::identity($row)] = $row;
        }

        return array_values($rows);
    }

    /**
     * Все строки, у которых пароль вообще есть. Пустая строка и `NULL` — это «пароля нет»
     * (решение 60): такие строки не пускают никого, и проверять их незачем.
     *
     * @return list<array<string, mixed>>
     */
    private function all(): array
    {
        return $this->select("WHERE Пароль IS NOT NULL AND Пароль <> ''", []);
    }

    /**
     * Оставить те строки, чей пароль действительно подошёл.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function verify(array $rows, string $password): array
    {
        $found = [];

        foreach ($rows as $row) {
            if (PasswordHash::matches((string) ($row['Пароль'] ?? ''), $password)) {
                $found[] = $row;
            }
        }

        return $found;
    }

    /**
     * @param list<mixed> $params
     *
     * @return list<array<string, mixed>>
     */
    private function select(string $where, array $params): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM Музыканты ' . $where . ' ORDER BY Фамилия, Имя'
        );
        $statement->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }

    /**
     * Свежая строка человека: по ней видно, в каком виде лежит пароль сейчас.
     *
     * @return array<string, mixed>|null
     */
    private function row(User $user): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT Пароль, ПарольПоиск FROM Музыканты'
            . ' WHERE Фамилия = ? AND Имя = ? AND Инструмент = ? LIMIT 1'
        );
        $statement->execute([$user->surname(), $user->name(), $user->group()]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Занят ли ключ кем-то другим: по ключу человека и опознают, поэтому два человека с одним
     * паролем — это не «повезло», а отказ (решение 64).
     */
    private function keyTaken(string $key, User $user): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM Музыканты WHERE ПарольПоиск = ?'
            . ' AND NOT (Фамилия = ? AND Имя = ? AND Инструмент = ?)'
        );
        $statement->execute([$key, $user->surname(), $user->name(), $user->group()]);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * Длины колонок журнала — спрошенные у самой базы, а не записанные в коде: колонки старые,
     * их ширину выбирали не мы, и числа в коде рано или поздно разошлись бы с настоящими. Тот же
     * приём, что в `DayWriter` для отметки о редакторе, — но список колонок свой: там `Дни`
     * и архив, здесь журнал входов.
     *
     * @return array<string, int> имя колонки → длина
     */
    private function journalLimits(): array
    {
        $columns = self::JOURNAL_TEXT;

        $statement = $this->pdo->prepare(
            'SELECT COLUMN_NAME AS Колонка, CHARACTER_MAXIMUM_LENGTH AS Предел'
            . ' FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            . ' AND COLUMN_NAME IN (' . implode(', ', array_fill(0, count($columns), '?')) . ')'
        );
        $statement->execute(array_merge(['Authentication'], $columns));

        $limits = [];
        foreach ($statement->fetchAll() as $row) {
            $limit = $row['Предел'] ?? null;
            if ($limit !== null) {
                $limits[(string) $row['Колонка']] = (int) $limit;
            }
        }

        return $limits;
    }

    /**
     * Значение по ширине колонки: длину выбирали не мы, а вход не должен падать из-за строки
     * браузера. `NULL` в пределе значит «длина неизвестна» — тогда значение пишется как есть.
     */
    private static function fit(string $value, ?int $limit): string
    {
        return $limit === null || mb_strlen($value) <= $limit
            ? $value
            : mb_substr($value, 0, $limit);
    }

    /**
     * Кто это по строке базы: фамилия, имя, инструмент (он же своя группа) и права.
     *
     * @param array<string, mixed> $row
     */
    private static function user(array $row): User
    {
        return new User(
            (string) ($row['Фамилия'] ?? ''),
            (string) ($row['Имя'] ?? ''),
            (string) ($row['Инструмент'] ?? ''),
            Rights::fromRow($row)
        );
    }

    /**
     * Ключ строки для складывания: человек — это его три колонки, первичный ключ `Музыканты`.
     *
     * @param array<string, mixed> $row
     */
    private static function identity(array $row): string
    {
        return implode(
            "\x1f",
            [(string) ($row['Фамилия'] ?? ''), (string) ($row['Имя'] ?? ''), (string) ($row['Инструмент'] ?? '')]
        );
    }
}
