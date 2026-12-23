<?php
declare(strict_types=1);

namespace App\Domain\Day;

use App\Domain\Points\PointsFormula;

/**
 * Сохранение дня, шаг первый: разбор формы и проверки — без базы и без вёрстки (записка, §10).
 *
 * Здесь записано, что форма обязана прислать и что из этого считается правильным. Контроллер
 * только зовёт `read()` и смотрит на результат: правил в нём нет, чтобы они не разъехались
 * с тем, что проверяют случаи в прогоне.
 *
 * **Состав формы — как в v2, номера строк в именах полей:** `r0_Фамилия`, `r0_Имя`, `r0_Статус`,
 * `r0_Часы`, `r0_Минуты`, `r0_Оплата`, плюс поля дня `norm` и `comment`. Нумерация строк начинается
 * с нуля и идёт подряд — так же, как в v2: номер строки нужен только затем, чтобы поля одной
 * строки опознавались как одна строка, и человеку он не показывается. **Состав формы серверу
 * не указ** — каждая строка сверяется со списком музыкантов группы, а не принимается на слово.
 * Присланное (Фамилия, Имя) нужно лишь затем, чтобы строка опознавалась человеком и чтобы её
 * можно было вернуть в форму; куда её писать, решает список группы, а не запрос.
 *
 * **Что изменилось против v2** (там был разбор имени поля образцом, а проверок почти не было):
 *
 *   - часы, минуты и оплата проверяются, а не приводятся `(int)`: в v2 в базу попадало любое
 *     присланное число, включая «24 ч 30 мин» и отрицательную оплату;
 *   - время считается правилом из DayInput — единственным местом, где записано «в сутках 24 часа,
 *     минуты шагом из настройки». В v2 тех же правил было три и разных;
 *   - статус обязан быть из списка статусов группы: `Статус` — это тип `set(...)`, и чужое слово
 *     в него всё равно не влезет;
 *   - пустое поле нормы — это NULL («день не оплачивался»), а не ноль: в v2 пустая строка уезжала
 *     в базу как есть, и день с оплатой получал норму 0 (записка, §10 п. 3 и 12);
 *   - ни одна находка не пропускается молча: всё, что не по правилу, становится словом в списке
 *     ошибок, а при непустом списке запись не начинается вовсе — «половины дня» не бывает;
 *   - деньги — целые числа, и у оплаты, и у нормы дня (решение 122). Дробь в поле оплаты
 *     не принималась и раньше, а у нормы дня она была допустима («1000,50» понималось как 1000,5);
 *     теперь это ошибка, и слово о ней называет целое число;
 *   - предел денег у обоих полей — один и тот же и приходит аргументом: это настройка
 *     «Предел денег в поле» (§16, решение 122), а не константа этого класса. В v2 и до решения
 *     122 предел стоял зашитым, а проверка была разной: у нормы — «до», у оплаты — «до».
 *     Теперь у всех трёх полей (оплата, норма дня, норма группы) одно правило — **строго меньше**
 *     предела, — и слово об ошибке говорит «меньше 10000», а не «не больше» и не «до».
 *
 * Проверки идут в один проход, и это осознанно: файл читается сверху вниз как список того, что
 * может быть не так, а не как дерево решений. Строки проверяются все до единой, даже если
 * ошибки уже есть: человеку нужен весь список сразу, а не по одной за нажатие.
 *
 * Запись — следующий шаг и другой класс (DayWriter): соединения здесь нет и быть не должно,
 * иначе сборку нельзя было бы проверить без базы.
 */
final class DaySave
{
    /**
     * Сколько строк бывает в форме.
     *
     * Список музыкантов группы сюда попадает целиком, поэтому предел — «столько людей в группе
     * не бывает», а не настройка: подделанный запрос не должен заставлять сервер проверять
     * тысячу строк. Самый большой коллектив в базе — 56 человек.
     */
    public const MAX_ROWS = 60;

    /** Поля одной строки формы: как в v2, вместе с номером строки в имени поля. */
    private const ROW_FIELDS = ['Фамилия', 'Имя', 'Статус', 'Часы', 'Минуты', 'Оплата'];

    /** Поля дня: те же имена, что в v2 (`payment_norm` переименован в `norm`). */
    private const NORM_FIELD = 'norm';
    private const COMMENT_FIELD = 'comment';

    /**
     * Разобрать то, что прислала форма, и сказать, можно ли это писать.
     *
     * Предел длины комментария приходит аргументом: он принадлежит колонке `Дни.Комментарий`
     * (§9 схемы), а не этому файлу, и второй его копии здесь не будет. Шаг минут — так же:
     * это настройка «Шаг минут при вводе» (§16), и читается она там, где есть настройки.
     * Предел денег — тоже настройка («Предел денег в поле», §16, решение 122), и тоже приходит
     * значением: этот класс не знает ни про настройки, ни про `config.php`, и потому проверяется
     * без базы. Одно и то же число служит и оплате строки, и норме дня.
     *
     * Норма дня — целое или пустое поле (решение 122): пустое значит «нормы нет» (NULL), ноль
     * пока разрешён, дробь — ошибка. День без оплаты нормы не получает вовсе, и это правило
     * остаётся здесь же, ниже.
     *
     * @param array<string, mixed> $post запрос как есть: лишние поля не мешают
     * @param list<string> $statuses список статусов группы (из таблицы `Статусы`)
     * @param list<array<string, mixed>> $musicians музыканты группы (Фамилия, Имя, Учёт)
     * @param int $commentLimit сколько знаков помещается в колонку комментария
     * @param int $minutesStep шаг минут из настройки «Шаг минут при вводе»
     * @param int $moneyLimit предел денег из настройки «Предел денег в поле»: суммы обязаны быть строго меньше него
     */
    public static function read(
        array $post,
        array $statuses,
        array $musicians,
        int $commentLimit,
        int $minutesStep,
        int $moneyLimit
    ): DayDraft {
        $errors = [];
        $fields = self::fields($post);
        $numbers = self::rowNumbers($fields);

        if ($numbers === []) {
            $errors[] = 'В форме нет ни одной строки: сохранять нечего.';
        }
        if (count($numbers) > self::MAX_ROWS) {
            $errors[] = 'В форме больше ' . self::MAX_ROWS . ' строк: столько музыкантов в группе не бывает.';
            $numbers = array_slice($numbers, 0, self::MAX_ROWS);
        }
        // Строки идут подряд, начиная с нуля: так их нумерует форма (и так же нумеровала v2).
        // Дыра в нумерации значит, что страница в браузере старше списка группы — часть людей
        // в форме уже не та, и писать по ней нельзя.
        if ($numbers !== [] && $numbers !== range(0, count($numbers) - 1)) {
            $errors[] = 'Строки формы идут не подряд: страница устарела, обновите её.';
        }

        $known = self::known($musicians);
        $seen = [];
        $rows = [];
        foreach ($numbers as $number) {
            $rows[] = self::row(
                $number,
                $fields[$number],
                $statuses,
                $minutesStep,
                $moneyLimit,
                $known,
                $seen,
                $errors
            );
        }

        $worked = false;
        $paid = false;
        foreach ($rows as $row) {
            if ($row['Статус'] === PointsFormula::WORKING_STATUS && $row['Время'] > 0) {
                $worked = true;
            }
            // Оплата считается по всем строкам, а не только по работавшим, — как в v2.
            if ($row['ОплатаЧисло'] > 0) {
                $paid = true;
            }
        }

        $normText = self::text($post, self::NORM_FIELD);
        $norm = self::whole($normText);
        if ($normText !== '' && ($norm === null || $norm < 0 || $norm >= $moneyLimit)) {
            $errors[] = 'Норма оплаты — целое число рублей от 0 и меньше ' . $moneyLimit . '.';
            $norm = null;
        }

        // Считаются знаки, а не байты: колонка в utf8, и русская буква занимает в ней один знак,
        // сколько бы байт ни занимала. Слишком длинный текст — ошибка проверки, а не отказ базы:
        // человеку важно увидеть слово у формы, сохранив написанное.
        $comment = self::text($post, self::COMMENT_FIELD);
        $length = mb_strlen($comment);
        if ($length > $commentLimit) {
            $errors[] = 'Комментарий длиннее, чем помещается: ' . $commentLimit
                . ' знаков, а в нём ' . $length . '.';
        }

        // Норма оплаты есть только у дня, в котором кто-то работал и кому-то заплатили
        // (записка, §10 п. 3 и 9). «Никто не работал» — это не ноль, а «нормы нет».
        if (!$worked || !$paid) {
            $norm = null;
        }

        return new DayDraft($rows, $normText, $norm, $comment, $errors, $worked, $paid);
    }

    /**
     * Разобранные поля строк: номер строки → имя поля → значение.
     *
     * Читаются только поля нашего образца (`r3_Часы`); всё остальное в запросе — чужие поля,
     * и трогать их нечего. Номера строк берутся отсюда же: строка существует ровно настолько,
     * насколько её прислали.
     *
     * @param array<string, mixed> $post
     * @return array<int, array<string, string>>
     */
    private static function fields(array $post): array
    {
        $pattern = '/^r([0-9]{1,2})_(' . implode('|', self::ROW_FIELDS) . ')$/u';
        $fields = [];

        foreach ($post as $field => $value) {
            if (!is_string($value)) {
                continue;   // массив там, где ждём строку: это не данные формы
            }
            if (preg_match($pattern, (string) $field, $matches) !== 1) {
                continue;
            }

            $fields[(int) $matches[1]][$matches[2]] = trim($value);
        }

        return $fields;
    }

    /**
     * Номера строк по возрастанию — по ним строки и собираются.
     *
     * Порядок берётся из номеров, а не из порядка полей в запросе: порядок полей браузер
     * не обещает, и «третье поле — третья строка» разъехалось бы с данными.
     *
     * @param array<int, array<string, string>> $fields
     * @return list<int>
     */
    private static function rowNumbers(array $fields): array
    {
        $numbers = array_keys($fields);
        sort($numbers);

        return $numbers;
    }

    /**
     * Кто есть в группе: «Фамилия\0Имя» → учёт из карточки.
     *
     * Имена берутся из списка музыкантов группы. Форма присылает их затем, чтобы строка
     * опознавалась человеком, но верить ей нельзя: присланное сверяется с этим списком.
     *
     * @param list<array<string, mixed>> $musicians
     * @return array<string, int>
     */
    private static function known(array $musicians): array
    {
        $known = [];
        foreach ($musicians as $musician) {
            $surname = trim((string) ($musician['Фамилия'] ?? ''));
            $name = trim((string) ($musician['Имя'] ?? ''));
            $known[$surname . "\0" . $name] = (int) ($musician['Учёт'] ?? 0);
        }

        return $known;
    }

    /**
     * Одна строка формы: как ввёл человек и что из этого понято.
     *
     * @param array<string, string> $fields поля этой строки (части может не хватать)
     * @param list<string> $statuses
     * @param int $minutesStep шаг минут из настройки
     * @param int $moneyLimit предел денег из настройки: оплата обязана быть строго меньше него
     * @param array<string, int> $known
     * @param array<string, true> $seen фамилии-имена, которые уже встретились в форме
     * @param list<string> $errors
     * @return array{Фамилия: string, Имя: string, Статус: string, Часы: int, Минуты: int, Время: int, Оплата: string, ОплатаЧисло: int, Учёт: int}
     */
    private static function row(
        int $number,
        array $fields,
        array $statuses,
        int $minutesStep,
        int $moneyLimit,
        array $known,
        array &$seen,
        array &$errors
    ): array {
        $missing = [];
        foreach (self::ROW_FIELDS as $field) {
            if (!array_key_exists($field, $fields)) {
                $missing[] = $field;
            }
        }
        if ($missing !== []) {
            // Строка называется так, как она названа в форме: у самой строки имени может
            // и не быть — оно как раз в числе тех полей, которых не хватает.
            $errors[] = 'Строка формы r' . $number . ': не хватает полей — ' . implode(', ', $missing) . '.';
        }

        $surname = $fields['Фамилия'] ?? '';
        $name = $fields['Имя'] ?? '';
        $who = trim($surname . ' ' . $name);
        if ($who === '') {
            $who = 'строка формы r' . $number;
        }

        $key = $surname . "\0" . $name;
        if (!isset($known[$key])) {
            $errors[] = $who . ': такого музыканта в этой группе нет.';
        } elseif (isset($seen[$key])) {
            $errors[] = $who . ': строка повторяется.';
        }
        $seen[$key] = true;

        $status = $fields['Статус'] ?? '';
        if ($status === '') {
            $errors[] = $who . ': статус не выбран.';
        } elseif (!in_array($status, $statuses, true)) {
            $errors[] = $who . ': статус «' . $status . '» не из списка статусов группы.';
        }

        $hoursInput = self::whole($fields['Часы'] ?? '');
        $minutesInput = self::whole($fields['Минуты'] ?? '');
        $hours = $hoursInput ?? 0;
        $minutes = $minutesInput ?? 0;

        if ($hoursInput === null || !DayInput::isValidHours($hoursInput)) {
            $errors[] = $who . ': часы — целое число от 0 до ' . DayInput::MAX_HOURS . '.';
        }
        if ($minutesInput === null
            || $minutesInput < 0
            || $minutesInput >= 60
            || $minutesInput % $minutesStep !== 0) {
            $errors[] = $who . ': минуты — 0, ' . $minutesStep . ' … '
                . (60 - $minutesStep) . '.';
        } elseif (!DayInput::isValidMinutes($minutesInput, $hours, $minutesStep)) {
            $errors[] = $who . ': при ' . DayInput::MAX_HOURS . ' часах минут быть не может — только 0.';
        }

        // Время считается только из проверенного ввода: при ошибке в строке его нет вовсе,
        // и это видно по нулю. Значение по правилу даёт DayInput — второе место, где то же
        // правило записано словами, разъехалось бы с ним на первой же правке.
        $time = 0;
        if ($hoursInput !== null && DayInput::isValidHours($hoursInput)
            && $minutesInput !== null && $minutesInput >= 0 && $minutesInput < 60
            && $minutesInput % $minutesStep === 0
            && DayInput::isValidMinutes($minutesInput, $hoursInput, $minutesStep)) {
            $time = DayInput::time($hours, $minutes, $minutesStep);
        }

        $paymentText = $fields['Оплата'] ?? '';
        $amount = 0;
        if ($paymentText !== '') {
            $payment = self::whole($paymentText);
            if ($payment === null || $payment < 0 || $payment >= $moneyLimit) {
                $errors[] = $who . ': оплата — целое число рублей от 0 и меньше ' . $moneyLimit . '.';
            } else {
                $amount = $payment;
            }
        }

        return [
            'Фамилия' => $surname,
            'Имя' => $name,
            'Статус' => $status,
            'Часы' => $hours,
            'Минуты' => $minutes,
            'Время' => $time,
            'Оплата' => $paymentText,
            'ОплатаЧисло' => $amount,
            'Учёт' => $known[$key] ?? 0,
        ];
    }

    /**
     * Значение поля строкой: поля может не быть, а значение — быть не строкой.
     *
     * @param array<string, mixed> $post
     */
    private static function text(array $post, string $field): string
    {
        $value = $post[$field] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Целое из поля: null, если это не целое. Пробелы по краям уже сняты, «12.5» и «12 руб»
     * целым не считаются — молча отрезать дробную часть, как это делал `(int)` в v2, значит
     * записать не то, что человек написал.
     *
     * Норма дня читается этим же разбором (решение 122): она тоже целое. Запятая и точка числом
     * не считаются: у целых полей и ввода с дробью быть не должно.
     */
    private static function whole(string $text): ?int
    {
        if (preg_match('/^-?[0-9]{1,9}$/', $text) !== 1) {
            return null;
        }

        return (int) $text;
    }
}
