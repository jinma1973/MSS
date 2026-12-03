<?php
declare(strict_types=1);

namespace App\Domain\Sum;

use App\Support\Date\DateText;

/**
 * Период суммы: две даты из адреса и то, что подставляется вместо отсутствующих (записка, §6).
 *
 * Правила v2 (show_sum.php) перенесены как были:
 *
 *   - чего в адресе нет — берётся из границ учёта группы (v2: Workspace::get_base_first_date()
 *     и get_base_last_date(), а это MIN и MAX по таблице «Дни» с оговоркой «по этой группе»);
 *   - у группы без дней границ нет, и подставляется сегодняшняя дата — так же делала v2;
 *   - порядок дат не переставляем: «с 10 декабря по 1 декабря» — это ошибка в адресе, а не
 *     просьба показать период в другую сторону. В v2 такая пара доходила до запроса;
 *   - пустая строка — то же, что отсутствие: так приходит форма, у которой поле не заполнили
 *     (?from=&to=). В v2 пустая дата была ошибкой разбора, и очищенная форма ломала экран.
 *
 * Отличие от v2 — в том, что здесь нет переадресации. В v2 отсутствующая дата подставлялась
 * ответом 302, то есть адрес в строке браузера менялся на другой и страница грузилась второй раз.
 * Здесь период разбирается на месте: тот же результат одним ответом.
 *
 * Чего в адресе не понять — то не подставляется молча: у периода появляется `problem`, экран
 * печатает о нём слова и таблицу не строит. Подставить вместо «2026-13-45» сегодняшнее число
 * значило бы ответить не на тот вопрос, который задал человек; ровно так же ведёт себя экран дня
 * с нечитаемой датой. Непонятой дате остаётся NULL (а не значение по умолчанию) — тогда поле
 * формы остаётся пустым, и видно, какую именно дату не поняли.
 */
final class PeriodRange
{
    /** Начало периода не понять. */
    public const PROBLEM_FROM = 'from';

    /** Конец периода не понять. */
    public const PROBLEM_TO = 'to';

    /** Конец раньше начала. */
    public const PROBLEM_ORDER = 'order';

    private function __construct(
        public readonly ?string $from,
        public readonly ?string $to,
        public readonly ?string $problem
    ) {
    }

    /**
     * Период из двух значений адреса.
     *
     * @param string|null $from      начало из адреса, NULL — если его там нет
     * @param string|null $to        конец из адреса, NULL — если его там нет
     * @param string|null $firstDate первая дата группы, NULL — если у группы нет дней
     * @param string|null $lastDate  последняя дата группы, NULL — если у группы нет дней
     * @param string      $today     сегодняшняя дата, ГГГГ-ММ-ДД: ею закрывается пустая группа
     */
    public static function of(
        ?string $from,
        ?string $to,
        ?string $firstDate,
        ?string $lastDate,
        string $today
    ): self {
        $problem = null;

        if (self::absent($from)) {
            $from = $firstDate ?? $today;
        } elseif (!DateText::isDate($from)) {
            $from = null;
            $problem = self::PROBLEM_FROM;
        }

        if (self::absent($to)) {
            $to = $lastDate ?? $today;
        } elseif (!DateText::isDate($to)) {
            $to = null;
            $problem ??= self::PROBLEM_TO;
        }

        // Порядок проверяется только у понятых дат: у непонятой сравнивать нечего.
        if ($problem === null && $from !== null && $to !== null && $from > $to) {
            $problem = self::PROBLEM_ORDER;
        }

        return new self($from, $to, $problem);
    }

    /** Период можно показывать: обе даты поняты и стоят по порядку. */
    public function isUsable(): bool
    {
        return $this->problem === null;
    }

    private static function absent(?string $value): bool
    {
        return $value === null || $value === '';
    }
}
