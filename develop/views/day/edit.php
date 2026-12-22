<?php
use App\Domain\Points\PointsFormula;
use App\Support\View\Format;

/**
 * Форма правки дня: записка, §4, §7 и §10.
 *
 * Порядок тот же, что на экране дня: заголовок, а под ним строки таблицы. Разница одна: вместо
 * чисел стоят поля ввода, и оплата в них сырая — та, что человек ввёл. Числа подставляются явно
 * (selected), а не «первым в списке»: значение из базы может быть не по правилу, и тогда оно
 * всё равно показано — форма показывает то, что в базе, а не то, что хотелось бы.
 *
 * Форма отправляет запрос на адрес **дня**, а не страницы правки: правка — это чтение, а запись
 * дня — отдельное действие над днём (§5). Имя поля начинается с номера строки (`r0_Часы`), как
 * в v2: номер нужен только затем, чтобы поля одной строки опознавались как одна строка, и человеку
 * он не показывается. Состав формы серверу не указ — каждую строку он сверяет со списком
 * музыкантов группы (DaySave), а куда её писать, решает список группы, а не запрос.
 *
 * Слова о находках стоят над таблицей и все сразу: человеку нужен весь список, а не по одной
 * находке за нажатие. Строки при этом остаются с тем, что он написал: потерять набранное
 * из-за одной опечатки нельзя.
 *
 * Таблица размечена так, как её ждёт `assets/day-edit.js`: имя `tbl`, у каждого поля — `data-field`
 * латиницей, слова нижней строки — в `data-word-*`, слово статуса «ОК» — в `data-ok-status`.
 * Латиница не для красоты: скрипт ASCII-только (architecture/01), и русское слово внутри селектора
 * не совпало бы с разметкой — сервер не сообщает кодировку `.js`, телефон угадывает windows-1251,
 * и скрипт молча ничего бы не сделал. Скрипт дорисовывает то, чего в разметке нет: клетку
 * с галочкой и нижнюю строку с общими часами, минутами и оплатой. Без скрипта форма остаётся
 * рабочей: это обычная таблица полей, и человек, у которого скрипт не работает, видит форму,
 * а не пустое место.
 *
 * Слова в списках часов и минут — v2: «22 часа», «ровно», «5 минут» (их печатает Format). Заголовок
 * часов и минут — одна клетка «Время работы» на два столбца, как в v2, и знак рубля стоит справа
 * от значения оплаты в той же клетке (тоже v2). Держит его запрет переноса — правило `.money`
 * в оформлении, — а не неразрывный пробел: перенос разрешён на границе поля, до пробела, и пробел
 * тут не помогал (решение 116). Заголовок страницы — словами v2: тот же, что
 * на экране дня, и рядом ссылка «отменить» (собирает его DayController).
 *
 * @var string $title
 * @var string $dayUrl
 * @var string|null $warning
 * @var list<array<string, mixed>> $rows
 * @var list<string> $statuses
 * @var string $norm
 * @var string $comment
 * @var string $csrf
 * @var list<string>|null $errors
 */
?>
<p><span class="h"><?= e($title) ?></span> &mdash; <a href="<?= e($dayUrl) ?>">отменить</a></p>
<?php if ($warning !== null): ?>
<?php // Слово о дне вне окна — предупреждение, а не запрет: править всё равно можно ?>
<p class="error"><?= e($warning) ?></p>
<?php endif; ?>
<?php if (($errors ?? []) !== []): ?>
<?php // Одного «не сохранилось» мало: слова о находках и есть то, за чем человек вернулся в форму ?>
<p class="error">День не сохранён: в форме есть ошибки.</p>
<?php foreach ($errors ?? [] as $error): ?>
<p class="error"><?= e($error) ?></p>
<?php endforeach; ?>
<?php endif; ?>
<p><a href="<?= e($dayUrl) ?>">Вернуться к дню</a></p>
<form method="post" action="<?= e($dayUrl) ?>">
<?php // Токен против подделки запроса: без него запись отвергается, и это проверка, а не украшение ?>
<input name="_csrf" type="hidden" value="<?= e($csrf) ?>">
<?php // Рамка прокрутки — как у таблицы дня (решение 111): на телефоне таблица уезжает вбок сама ?>
<div class="table_scroll">
<?php // Слово статуса «ОК» уезжает в разметку затем, чтобы скрипт сравнивал словами, а не номерами ?>
<?php // строк: порядок статусов задаёт таблица «Статусы», и скрипту знать его незачем ?>
<table id="tbl" class="musicians" data-ok-status="<?= e(PointsFormula::WORKING_STATUS) ?>" data-word-select="Выделить: " data-word-all="Всех" data-word-none="Никого" data-word-invert="Инверсия" data-word-hours="часы" data-word-minutes="минуты" data-word-ruble="₽">
<thead>
<tr>
<td>Фамилия</td>
<td>Имя</td>
<td>Статус</td>
<td colspan="2">Время работы</td>
<td>Оплата</td>
</tr>
</thead>
<tbody>
<?php foreach ($rows as $index => $row): ?>
<?php // Номер строки — её место в форме, а не счётчик людей: он уезжает в имя поля ?>
<tr data-day-row<?= $row['Класс'] === '' ? '' : ' class="' . e($row['Класс']) . '"' ?>>
<td><?= e($row['Фамилия']) ?><input name="r<?= (int) $index ?>_Фамилия" type="hidden" value="<?= e($row['Фамилия']) ?>"></td>
<td><?= e($row['Имя']) ?><input name="r<?= (int) $index ?>_Имя" type="hidden" value="<?= e($row['Имя']) ?>"></td>
<td><select name="r<?= (int) $index ?>_Статус" data-field="status"><?php foreach ($statuses as $status): ?><option value="<?= e($status) ?>"<?= $status === $row['Статус'] ? ' selected' : '' ?>><?= e($status) ?></option><?php endforeach; ?></select></td>
<td><select name="r<?= (int) $index ?>_Часы" data-field="hours"><?php foreach ($row['ЧасыВарианты'] as $hours): ?><option value="<?= (int) $hours ?>"<?= $hours === $row['Часы'] ? ' selected' : '' ?>><?= e(Format::hoursWord((int) $hours)) ?></option><?php endforeach; ?></select></td>
<td><select name="r<?= (int) $index ?>_Минуты" data-field="minutes"><?php foreach ($row['МинутыВарианты'] as $minutes): ?><option value="<?= (int) $minutes ?>"<?= $minutes === $row['Минуты'] ? ' selected' : '' ?>><?= e(Format::minutesWord((int) $minutes)) ?></option><?php endforeach; ?></select></td>
<?php // Клетка запрещает перенос: знак рубля остаётся справа от значения (решение 116) ?>
<td class="money"><input name="r<?= (int) $index ?>_Оплата" type="number" min="0" max="99999" step="1" data-field="payment" value="<?= e($row['Оплата']) ?>">₽</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php // Размеры полей нормы и комментария — v2 (edit_day.php): у нормы их нет, у комментария 5 строк по 80 знаков ?>
<?php // Поле и размерность — одно целое: перенос между ними запрещён правилом .money (решение 116) ?>
<?php // Неразрывный пробел здесь не помогает: перенос разрешён на границе поля, до пробела, а не по нему ?>
<p>Норма оплаты: <span class="money"><input name="norm" type="number" min="0" max="99999" step="any" value="<?= e($norm) ?>"> ₽/час</span></p>
<p>Комментарий:</p>
<p><textarea name="comment" rows="5" cols="80"><?= e($comment) ?></textarea></p>
<?php // Кнопка — слова v2 (edit_day.php) буквально: ими же отвечает и запись дня ?>
<p><button type="submit">Сохранить в базе данных</button></p>
</form>
<script src="<?= e(asset('day-edit.js')) ?>" defer></script>
