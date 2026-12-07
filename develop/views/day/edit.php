<?php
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
<p><span class="h"><?= e($title) ?></span></p>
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
<table class="musicians">
<thead>
<tr>
<td>Фамилия</td>
<td>Имя</td>
<td>Статус</td>
<td>Часы</td>
<td>Минуты</td>
<td>Оплата</td>
</tr>
</thead>
<tbody>
<?php foreach ($rows as $index => $row): ?>
<?php // Номер строки — её место в форме, а не счётчик людей: он уезжает в имя поля ?>
<tr data-day-row<?= $row['Класс'] === '' ? '' : ' class="' . e($row['Класс']) . '"' ?>>
<td><?= e($row['Фамилия']) ?><input name="r<?= (int) $index ?>_Фамилия" type="hidden" value="<?= e($row['Фамилия']) ?>"></td>
<td><?= e($row['Имя']) ?><input name="r<?= (int) $index ?>_Имя" type="hidden" value="<?= e($row['Имя']) ?>"></td>
<td><select name="r<?= (int) $index ?>_Статус" data-field="Статус"><?php foreach ($statuses as $status): ?><option value="<?= e($status) ?>"<?= $status === $row['Статус'] ? ' selected' : '' ?>><?= e($status) ?></option><?php endforeach; ?></select></td>
<td><select name="r<?= (int) $index ?>_Часы" data-field="Часы"><?php foreach ($row['ЧасыВарианты'] as $hours): ?><option value="<?= (int) $hours ?>"<?= $hours === $row['Часы'] ? ' selected' : '' ?>><?= (int) $hours ?></option><?php endforeach; ?></select></td>
<td><select name="r<?= (int) $index ?>_Минуты" data-field="Минуты"><?php foreach ($row['МинутыВарианты'] as $minutes): ?><option value="<?= (int) $minutes ?>"<?= $minutes === $row['Минуты'] ? ' selected' : '' ?>><?= (int) $minutes ?></option><?php endforeach; ?></select></td>
<td><input name="r<?= (int) $index ?>_Оплата" type="number" min="0" max="99999" step="1" data-field="Оплата" value="<?= e($row['Оплата']) ?>"></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<p>Норма оплаты: <input name="norm" type="number" min="0" max="99999" step="any" value="<?= e($norm) ?>"> ₽/час</p>
<p>Комментарий:<br><textarea name="comment" rows="3" cols="60"><?= e($comment) ?></textarea></p>
<?php // Кнопка — слова v2 (edit_day.php) буквально: ими же отвечает и запись дня ?>
<p><button type="submit">Сохранить в базе данных</button></p>
</form>
<script src="<?= e(asset('day-edit.js')) ?>" defer></script>
