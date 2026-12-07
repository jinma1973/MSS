<?php
/**
 * Форма правки дня: записка, §4 и §7.
 *
 * Порядок тот же, что на экране дня: заголовок, а под ним строки таблицы. Разница одна: вместо
 * чисел стоят поля вода, и оплата в них сырая — та, что человек ввёл. Числа подставляются явно
 * (selected), а не «первым в списке»: значение из базы может быть не по правилу, и тогда оно
 * всё равно показано — форма показывает то, что в базе, а не то, что хотелось бы.
 *
 * Кнопки сохранения здесь нет: сохранение дня — шаг 6 плана. Форма нарочно без <form>, чтобы
 * нечаянный ввод (Enter в поле) не отправился в POST-маршрут, которого ещё нет.
 *
 * @var string $title
 * @var string $dayUrl
 * @var string|null $warning
 * @var list<array<string, mixed>> $rows
 * @var list<string> $statuses
 * @var string $norm
 * @var string $comment
 */
?>
<p><span class="h"><?= e($title) ?></span></p>
<?php if ($warning !== null): ?>
<?php // Слово о дне вне окна — предупреждение, а не запрет: править всё равно можно ?>
<p class="error"><?= e($warning) ?></p>
<?php endif; ?>
<p><a href="<?= e($dayUrl) ?>">Вернуться к дню</a></p>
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
<?php foreach ($rows as $row): ?>
<tr data-day-row<?= $row['Класс'] === '' ? '' : ' class="' . e($row['Класс']) . '"' ?>>
<td><?= e($row['Фамилия']) ?></td>
<td><?= e($row['Имя']) ?></td>
<td><select data-field="Статус"><?php foreach ($statuses as $status): ?><option value="<?= e($status) ?>"<?= $status === $row['Статус'] ? ' selected' : '' ?>><?= e($status) ?></option><?php endforeach; ?></select></td>
<td><select data-field="Часы"><?php foreach ($row['ЧасыВарианты'] as $hours): ?><option value="<?= (int) $hours ?>"<?= $hours === $row['Часы'] ? ' selected' : '' ?>><?= (int) $hours ?></option><?php endforeach; ?></select></td>
<td><select data-field="Минуты"><?php foreach ($row['МинутыВарианты'] as $minutes): ?><option value="<?= (int) $minutes ?>"<?= $minutes === $row['Минуты'] ? ' selected' : '' ?>><?= (int) $minutes ?></option><?php endforeach; ?></select></td>
<td><input type="number" min="0" max="99999" step="1" data-field="Оплата" value="<?= e($row['Оплата']) ?>"></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<p>Норма оплаты: <input type="number" min="0" step="any" data-field="НормаОплаты" value="<?= e($norm) ?>"> ₽/час</p>
<p>Комментарий:<br><textarea data-field="Комментарий" rows="3" cols="60"><?= e($comment) ?></textarea></p>
<?php // Форма без <form>: сохранение дня — шаг 6 плана, и до него кнопки нет ?>
<p class="note">Сохранение дня ещё не сделано: кнопка появится вместе с ним.</p>
<script src="<?= e(asset('day-edit.js')) ?>" defer></script>