<?php
declare(strict_types=1);

namespace App\Infrastructure\Database;

use PDO;
use PDOException;

/**
 * Группы: три имени одной группы, норма оплаты по умолчанию и всё, что с группой делают
 * (записка, §2; architecture.md §5 и §16).
 *
 * Имена полей — те же, что в таблице «Группы», и это намеренно: у группы их три, и придумывать
 * им четвёртое название в коде значит завести второй словарь, в котором легко перепутать русское
 * имя с латиницей. Разница между ними (architecture.md §9):
 *
 *   Инструмент  — русское имя; по нему связаны дни, занятость и музыканты (первичный ключ);
 *   Instrument  — латиница; попадает в адрес страницы, /day/{Instrument}/{date};
 *   Ирм         — родительный падеж множественного числа («скрипок») — для заголовков;
 *   НормаОплаты — норма оплаты группы; NULL и 0 — разные вещи (sql-layer §1, п. 5).
 *
 * Значения приводятся к строке и к float сразу: PDO отдаёт DECIMAL строкой, а строка в арифметике
 * ведёт себя как число только до первой ошибки. NULL нормы остаётся NULL — это не ноль.
 *
 * Поиск идёт по правилам сравнения самой базы (utf8_general_ci): регистр не важен, как и в v2
 * (Instrument::create_from_en искал запросом по Instrument). Адрес с заглавной буквой работал,
 * и ломать это незачем.
 *
 * «Такой группы нет» — здесь не исключение, а null: что сказать человеку, решает контроллер.
 * В v2 на этом месте было исключение InvalidInstrumentEnNameException.
 *
 * Порядок строк задан явно (sql-layer §1, п. 9): по русскому имени. Оно первичный ключ, поэтому
 * порядок устойчив, а экран списка групп при необходимости пересортирует его сам.
 *
 * Запись — вторая сторона класса, и она устроена так же, как у музыкантов (sql-layer/10): отказ,
 * который человеку можно объяснить, возвращается словом `false`, а беда базы — исключением. Ни один
 * запрос здесь не спрашивает «а можно ли» заранее там, где ответ даёт сама база: спрашивают у неё
 * ключом, в тот момент, когда ответ уже не может устареть.
 */
final class GroupRepository
{
    /** Столбцы таблицы «Группы» — одни и те же во всех запросах класса. */
    private const COLUMNS = 'Инструмент, Instrument, Ирм, НормаОплаты';

    /**
     * Нарушение ключа — уникального или внешнего. Разбирает это вызывающий: у заведения, сохранения
     * и удаления отказы разные, а «база не дала» — одно и то же.
     */
    private const RESTRICTED = '23000';

    /**
     * Таблицы, в которых русское имя группы записано без внешнего ключа, — их и приходится
     * переносить вручную при переименовании.
     *
     * `Музыканты` здесь нет намеренно: у неё ключ на «Группы» объявлен `ON UPDATE CASCADE` (§9),
     * и переименование уводит её строки само, а за ними — `Занятость` и `Корректировка`: у них
     * ключ на карточку музыканта, тот же самый, и он тоже объявлен каскадом.
     *
     * У перечисленных пяти ключа нет вовсе, поэтому без этой уборки дни, архив и строки входа
     * остались бы при старом имени — то есть у группы, которой уже нет. `Дни` тут главное:
     * в них вся работа группы, и потерять их переименованием нельзя (architecture.md §13, п. 33).
     *
     * Читающих больше, чем пишущих, и это тоже намеренно: `Журнал` и архивы **помнят, как было** —
     * в них есть колонки редактора (`ИнструментРедактора`), и переписывать их значило бы
     * переписывать историю (sql-layer/09, §13, п. 27).
     *
     * Список открыт наружу нарочно: по нему же сверяется проверка — у каждой из этих таблиц
     * в базе есть колонка «Инструмент». Таблица без неё упала бы на живой правке, а должна падать
     * на прогоне, где это видно до выкладки (tests/Checks/GroupAdminChecks.php).
     */
    public const CARRIED = ['Дни', 'АрхивДней', 'АрхивЗанятости', 'ДниКорректировок', 'Authentication'];

    /** Что считается «записью за группой»: по этим двум числам экран и решает про удаление. */
    private const COUNTED = ['Музыканты', 'Дни'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Все группы.
     *
     * @return list<array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}>
     */
    public function all(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM Группы ORDER BY Инструмент'
        );
        $statement->execute();

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        $groups = [];
        foreach ($rows as $row) {
            $groups[] = self::group($row);
        }

        return $groups;
    }

    /**
     * Группа по латинице — то, что стоит в адресе страницы.
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    public function byLatin(string $latin): ?array
    {
        return $this->one(
            'SELECT ' . self::COLUMNS . ' FROM Группы WHERE Instrument = ? LIMIT 1',
            $latin
        );
    }

    /**
     * Группа по русскому имени — по нему связаны дни и занятость.
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    public function byRussian(string $russian): ?array
    {
        return $this->one(
            'SELECT ' . self::COLUMNS . ' FROM Группы WHERE Инструмент = ? LIMIT 1',
            $russian
        );
    }

    /**
     * Сколько записей стоит за группами: музыканты и дни, по русскому имени группы.
     *
     * Нужны они экрану по двум причинам, и обе не косметические: группу убирают только пустую,
     * а «пустая» — это «нет ни людей, ни дней»; и предупредить о переименовании человека
     * предупреждают числами, а не словом «много».
     *
     * Каждая таблица читается одним запросом на всю таблицу (§2), а не запросом на строку списка.
     * Группы без записей в ответе тоже есть — с нулями: строка списка и её числа должны быть
     * в одном месте.
     *
     * @return array<string, array{Музыканты: int, Дни: int}>
     */
    public function counts(): array
    {
        $counts = [];

        foreach ($this->all() as $group) {
            $counts[$group['Инструмент']] = ['Музыканты' => 0, 'Дни' => 0];
        }

        foreach (self::COUNTED as $table) {
            $statement = $this->pdo->prepare(
                'SELECT Инструмент, COUNT(*) AS Всего FROM `' . $table . '` GROUP BY Инструмент'
            );
            $statement->execute();

            /** @var array<int, array<string, mixed>> $rows */
            $rows = $statement->fetchAll();

            foreach ($rows as $row) {
                $name = (string) $row['Инструмент'];

                // Строки с именем, которого нет в «Группах», пропускаются: показать их негде,
                // а их наличие — беда данных, а не экрана. В «Дни» такие строки остаются после
                // удаления группы в v2, и удаление у нас их не создаёт (§9).
                if (isset($counts[$name])) {
                    $counts[$name][$table] = (int) $row['Всего'];
                }
            }
        }

        return $counts;
    }

    /**
     * Завести группу. Возвращает false, если такое русское имя или такая латиница уже заняты.
     *
     * Заводятся три имени, и ничего больше: `НормаОплаты` пишется `NULL` — «нормы нет». Это не
     * забывчивость: норма — деньги группы, и ставит её администратор группы на экране
     * «Настройки → Группа» (§16). Выдуманный ноль здесь значил бы «за работу не платят»
     * и молча испортил бы расчёт (sql-layer §1, п. 5: 0 и NULL — разные вещи).
     */
    public function add(string $russian, string $latin, string $irm): bool
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO Группы (' . self::COLUMNS . ') VALUES (?, ?, ?, NULL)'
        );

        try {
            $statement->execute([$russian, $latin, $irm]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === self::RESTRICTED) {
                // Ключ группы — её русское имя; латиница под уникальным ключом. «Нарушен ключ»
                // здесь может значить только «имя занято».
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Сохранить группу: три имени, и всё.
     *
     * Старое имя приходит отдельно от новых, как и у музыканта: русского имени правят тоже,
     * а ищут группу по нему. Переименование — не отдельное действие: группа сохраняется целиком.
     * Латиница и «Ирм» в старом имени не нужны: ключ у группы один — русское имя.
     *
     * Русское имя — первичный ключ, и переименование его **уносит за собой записи группы**:
     * `Музыканты` уезжает каскадом (§9), а `Дни`, архивы, строки входа и корректировки переносятся
     * здесь же (`CARRIED`). Одной правкой: всё это идёт в одной сделке, поэтому «половина записей
     * уехала» невозможно — либо группа переехала целиком, либо осталась как была.
     *
     * Латиница и «Ирм» — просто поля: адрес страницы после сохранения меняется, а страницы,
     * открытые по старому адресу, свою группу не находят и отвечают 404 со списком групп, как
     * и раньше для незнакомого адреса.
     *
     * Возвращает false, если группы с таким старым именем уже нет или если новое имя занято —
     * и то и другое значит «страница устарела» либо «имя не отдали». Разница в словах — дело
     * контроллера: он читает имена перед записью и говорит точнее.
     *
     * @param string $was русское имя, по которому группу нашли (оно же её ключ)
     * @param array{Инструмент: string, Instrument: string, Ирм: string} $now имена, какими их сохраняют
     */
    public function save(string $was, array $now): bool
    {
        $wasGroup = $this->byRussian($was);

        if ($wasGroup === null) {
            return false;
        }

        if ($now['Инструмент'] !== $was && $this->byRussian($now['Инструмент']) !== null) {
            return false;
        }

        if ($now['Instrument'] !== $wasGroup['Instrument'] && $this->byLatin($now['Instrument']) !== null) {
            return false;
        }

        $this->pdo->beginTransaction();

        try {
            $statement = $this->pdo->prepare(
                'UPDATE Группы SET Инструмент = ?, Instrument = ?, Ирм = ? WHERE Инструмент = ?'
            );
            $statement->execute([$now['Инструмент'], $now['Instrument'], $now['Ирм'], $was]);

            if ($now['Инструмент'] !== $was) {
                self::carry($this->pdo, $was, $now['Инструмент']);
            }

            $this->pdo->commit();
        } catch (PDOException $e) {
            $this->pdo->rollBack();

            if ((string) $e->getCode() === self::RESTRICTED) {
                // Имя занято — в «Группах» или в днях, оставшихся от удалённой группы: у «Дни»
                // ключ (Дата, Инструмент), и переезд на занятое имя отвергается базой.
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Убрать группу. Возвращает false, если за ней есть записи.
     *
     * Убирают только пустую группу — заведённую по ошибке и никому не нужную. За группой стоят
     * люди (`Музыканты(Инструмент) → Группы`, `ON DELETE RESTRICT`, §9) и дни работы: людей не даёт
     * удалить база, а дни — проверка ниже. Дни здесь важнее людей: внешнего ключа у них нет вовсе,
     * и без этой проверки удаление прошло бы, оставив дни без группы — их бы больше никто не
     * показал, и никто бы не узнал, что они пропали.
     *
     * Отдельного вопроса «а есть ли у группы записи» для людей здесь нет: спрашивает база, и
     * спрашивает в тот момент, когда ответ уже не может устареть.
     */
    public function remove(string $russian): bool
    {
        if ($this->count('Дни', $russian) > 0) {
            return false;
        }

        $statement = $this->pdo->prepare('DELETE FROM Группы WHERE Инструмент = ?');

        try {
            $statement->execute([$russian]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === self::RESTRICTED) {
                return false;
            }

            throw $e;
        }

        return $statement->rowCount() > 0;
    }

    /**
     * Перенести имя группы во все таблицы, где оно записано без внешнего ключа.
     *
     * Транзакцию открывает вызывающий: перенос — часть сохранения группы, а не отдельное действие.
     */
    private static function carry(PDO $pdo, string $from, string $to): void
    {
        foreach (self::CARRIED as $table) {
            $statement = $pdo->prepare('UPDATE `' . $table . '` SET Инструмент = ? WHERE Инструмент = ?');
            $statement->execute([$to, $from]);
        }
    }

    /**
     * Сколько строк этой группы в таблице.
     */
    private function count(string $table, string $russian): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM `' . $table . '` WHERE Инструмент = ?'
        );
        $statement->execute([$russian]);

        return (int) $statement->fetchColumn();
    }

    /**
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}|null
     */
    private function one(string $sql, string $name): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$name]);

        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch();

        return $row === false ? null : self::group($row);
    }

    /**
     * Строка базы в том виде, в каком её отдаёт слой: строки — строками, норма — числом или NULL.
     *
     * @param array<string, mixed> $row
     *
     * @return array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}
     */
    private static function group(array $row): array
    {
        $norm = $row['НормаОплаты'] ?? null;

        return [
            'Инструмент' => (string) ($row['Инструмент'] ?? ''),
            'Instrument' => (string) ($row['Instrument'] ?? ''),
            'Ирм' => (string) ($row['Ирм'] ?? ''),
            'НормаОплаты' => $norm === null ? null : (float) $norm,
        ];
    }
}
