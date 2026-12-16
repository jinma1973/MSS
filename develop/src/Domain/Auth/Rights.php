<?php
declare(strict_types=1);

namespace App\Domain\Auth;

use InvalidArgumentException;

/**
 * Права доступа словами v2 и охват каждого (architecture.md §16, решения 84 и 85).
 *
 * Слова те же, что в колонках `Музыканты` — `Просмотр`, `Изменение`, `Администрирование`,
 * `Техобслуживание`: `lib/classUser.php` читал их из строки музыканта, и больше права нигде не
 * хранились. Так и остаётся: новой таблицы прав не нужно, а «своя группа» получается сама собой —
 * строка у человека своя в каждой группе, поэтому администратор альта может быть никем в виолончели.
 *
 * Права на чужую группу — отдельные колонки, а не «свой флаг плюс признак чужой группы»
 * (решение 84). Их три, и они повторяют три первых слова с приставкой `Чужой`. Флаг **заменяет**
 * свой, а не добавляется к нему: строка с `Просмотр = 0` и `ПросмотрЧужой = 1` свою группу
 * не покажет, а чужую покажет. И ни одно право не подразумевает другого: «Изменение» не даёт
 * «Просмотра», «Администрирование» не даёт «Изменения».
 *
 * `Техобслуживание` — старшее право (решение 85, уточняет решение 74): оно одно отвечает и за
 * право маршрута, и за группу. Поэтому `covers()` первым делом смотрит на него, и вопрос «а есть ли
 * у человека это право» для держателя «Техобслуживания» уже не задаётся. Без этого первый
 * администратор системы не выдал бы себе ни одного права: выдавать их может только он, а без
 * выданного права маршрут бы его не пустил — и система осталась бы без хозяина.
 *
 * Право и охват спрашиваются **одним** вопросом — `covers(право, группа, своя группа)` (решение 83):
 * двух вопросов на маршрут не заводится, потому что их всегда задают вместе, а порознь они дают ровно
 * ту ошибку, ради которой всё это и делалось, — «право есть, а группы нет» и наоборот.
 */
final class Rights
{
    public const VIEW = 'Просмотр';
    public const EDIT = 'Изменение';
    public const ADMIN = 'Администрирование';
    public const SERVICE = 'Техобслуживание';

    /** Те же три права, но на чужую группу: выдаёт их только «Техобслуживание» (решения 84 и 86). */
    public const VIEW_OTHER = 'ПросмотрЧужой';
    public const EDIT_OTHER = 'ИзменениеЧужой';
    public const ADMIN_OTHER = 'АдминистрированиеЧужой';

    /**
     * Какое право отвечает за чужую группу, когда спрашивают про своё: пара «слово — слово
     * с приставкой». Другого способа узнать чужое право нет, и выводить его из строки нельзя:
     * опечатка в имени колонки прошла бы молча.
     */
    private const FOREIGN = [
        self::VIEW => self::VIEW_OTHER,
        self::EDIT => self::EDIT_OTHER,
        self::ADMIN => self::ADMIN_OTHER,
    ];

    /** @var array<string, bool> */
    private readonly array $granted;

    /**
     * Права по одному доводу на каждое — в том порядке, в каком они стоят в `Музыкантах`: сначала
     * четыре обычных, потом три «чужих». Порядок доводов и есть порядок `names()`, а он — порядок
     * строки на экране.
     */
    public function __construct(
        bool $view = false,
        bool $edit = false,
        bool $admin = false,
        bool $service = false,
        bool $viewOther = false,
        bool $editOther = false,
        bool $adminOther = false,
    ) {
        $this->granted = [
            self::VIEW => $view,
            self::EDIT => $edit,
            self::ADMIN => $admin,
            self::SERVICE => $service,
            self::VIEW_OTHER => $viewOther,
            self::EDIT_OTHER => $editOther,
            self::ADMIN_OTHER => $adminOther,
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
            self::flag($row, self::VIEW_OTHER),
            self::flag($row, self::EDIT_OTHER),
            self::flag($row, self::ADMIN_OTHER),
        );
    }

    /**
     * Есть ли у человека это право — само по себе, без вопроса о группе.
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
     * Открыто ли человеку это право на эту группу — один вопрос вместо двух (решение 83).
     *
     * Первый довод — право, которого требует маршрут, второй — группа страницы (русское имя),
     * третий — своя группа человека. Ответов три, и все они не «может быть»:
     *
     *   - держатель «Техобслуживания» — да, всегда: и право, и группа покрыты им одним (решение 85);
     *   - группа страницы пустая — нет: права на то, что не названо, не выдают;
     *   - группа страницы своя — право без приставки (`has()`), чужая — право с приставкой.
     *
     * Про маршрут, требующий «Техобслуживания» и назвавший группу в адресе, здесь сказано ошибкой:
     * права «ТехобслуживаниеЧужой» не бывает, потому что оно и так на все группы (решение 84).
     * Такое может придумать только маршрут, а маршруты у нас перечислены списком в §5.
     */
    public function covers(string $right, string $group, string $ownGroup): bool
    {
        if ($this->granted[self::SERVICE]) {
            return true;
        }

        if ($group === '') {
            return false;
        }

        return $group === $ownGroup ? $this->has($right) : $this->has(self::foreign($right));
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
     * Право на чужую группу по праву на свою: `Просмотр` → `ПросмотрЧужой`.
     *
     * Неизвестное слово и «Техобслуживание» здесь — ошибка в коде, а не отказ: оба значат, что
     * маршрут спросил то, чего у чужой группы быть не может.
     */
    private static function foreign(string $right): string
    {
        if (!isset(self::FOREIGN[$right])) {
            throw new InvalidArgumentException('У этого права нет «чужого»: ' . $right);
        }

        return self::FOREIGN[$right];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function flag(array $row, string $right): bool
    {
        return (bool)($row[$right] ?? false);
    }
}
