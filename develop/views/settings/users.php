<?php
/**
 * Экран «Музыканты группы»: /settings/users (architecture.md §5 и §16).
 *
 * Порядок тот же, что у формы правки дня: слово, потом строки. Строк здесь столько, сколько людей
 * в группе, и каждая строка правится сама по себе — поэтому **на каждого человека своя форма**:
 * кнопки одной строки не должны отправлять поля другой. Форма не может растянуться на ячейки
 * таблицы (`<form>` внутри `<tr>` — не разметка), поэтому поля ссылаются на неё именем
 * (`form="u0"`): так таблица остаётся таблицей, а у каждой строки — свои три кнопки и свои скрытые
 * поля с ключом человека.
 *
 * Чего на экране нет и почему:
 *
 *   - **галочек «Администрирование» и «Техобслуживание».** Эти права администратор группы не выдаёт
 *     (§16): иначе он передал бы группу кому угодно. Кто ими владеет — видно, но только для
 *     сведения: это не поле ввода, а слово «да» или «нет»;
 *   - **кнопки «убрать» у своей строки.** Себя из группы не убирают: право читается из базы на
 *     каждом запросе (решение 67), и вернуть его в группе будет некому — то же правило, что
 *     и запрет выдавать «Администрирование»;
 *   - **ключа поиска пароля.** Он не печатается нигде и никогда: для пароля из шести знаков он
 *     перебирается, и его место только в запросе (§10). Сам пароль показывается один раз — словом
 *     над таблицей, после выдачи.
 *
 * @var string $title
 * @var string $group
 * @var list<array{Фамилия: string, Имя: string, Отчество: string, Статус: string, Учёт: int,
 *                  Email: string, Телефон: string, Просмотр: int, Изменение: int,
 *                  Администрирование: int, Техобслуживание: int, ПарольЗадан: bool}> $rows
 * @var list<string> $statuses
 * @var string|null $flash слово о прошлом действии; после выдачи пароля в нём и сам пароль
 * @var list<string> $errors
 * @var array{Фамилия: string, Имя: string} $me
 * @var string $csrf
 */
?>
<p><span class="h"><?= e($title) ?></span></p>

<?php // Слово о сделанном — одно и на успех, и на отказ: отказ тоже сделанное, просто не то ?>
<?php if ($flash !== null): ?>
<p class="success"><?= e($flash) ?></p>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
<p class="error"><?= e($error) ?></p>
<?php endforeach; ?>

<p class="note">Здесь только музыканты вашей группы. Права «Администрирование» и «Техобслуживание»
этим экраном не выдаются: они передают группу и всю систему, и это дело «Техобслуживания».
Норма оплаты группы — на экране «Настройки → Группа», имена групп — «Настройки → Группы».</p>

<h2>Добавить человека</h2>

<form method="post" action="<?= e(url('/settings/users')) ?>">
<input name="_csrf" type="hidden" value="<?= e($csrf) ?>">
<p>Фамилия <input name="add_surname" type="text" size="20">
Имя <input name="add_name" type="text" size="15">
<button type="submit" name="action" value="add">Добавить в группу</button></p>
<p class="note">Новый человек получает право «Просмотр» и флаг «Учёт»: без первого он не увидит
ничего, со вторым — считается в среднем. «Изменение» выдают галочкой ниже.</p>
</form>

<?php if ($rows === []): ?>
<p class="note">В группе «<?= e($group) ?>» пока никого нет.</p>
<?php else: ?>
<table class="musicians">
<thead>
<tr class="head">
<td>Фамилия</td>
<td>Имя</td>
<td>Отчество</td>
<td>Статус</td>
<td>Почта</td>
<td>Телефон</td>
<td>Учёт</td>
<td>Просмотр</td>
<td>Изменение</td>
<td>Админ.</td>
<td>Техобсл.</td>
<td>Пароль</td>
<td>Что сделать</td>
</tr>
</thead>
<tbody>
<?php foreach ($rows as $index => $row): ?>
<?php
$form = 'u' . (int) $index;
$own = $row['Фамилия'] === $me['Фамилия'] && $row['Имя'] === $me['Имя'];
?>
<tr>
<td><input form="<?= e($form) ?>" name="surname" type="text" size="16" value="<?= e($row['Фамилия']) ?>"><?php if ($own): ?><br><span class="note">это вы</span><?php endif; ?></td>
<td><input form="<?= e($form) ?>" name="name" type="text" size="12" value="<?= e($row['Имя']) ?>"></td>
<td><input form="<?= e($form) ?>" name="patronymic" type="text" size="14" value="<?= e($row['Отчество']) ?>"></td>
<td><select form="<?= e($form) ?>" name="status"><?php foreach ($statuses as $status): ?><option value="<?= e($status) ?>"<?= $status === $row['Статус'] ? ' selected' : '' ?>><?= e($status) ?></option><?php endforeach; ?></select></td>
<td><input form="<?= e($form) ?>" name="email" type="text" size="18" value="<?= e($row['Email']) ?>"></td>
<td><input form="<?= e($form) ?>" name="phone" type="text" size="12" value="<?= e($row['Телефон']) ?>"></td>
<td><input form="<?= e($form) ?>" name="account" type="checkbox" value="1"<?= $row['Учёт'] === 1 ? ' checked' : '' ?>></td>
<td><input form="<?= e($form) ?>" name="view" type="checkbox" value="1"<?= $row['Просмотр'] === 1 ? ' checked' : '' ?>></td>
<td><input form="<?= e($form) ?>" name="edit" type="checkbox" value="1"<?= $row['Изменение'] === 1 ? ' checked' : '' ?>></td>
<?php // Права «Администрирование» и «Техобслуживание» — словами, а не галочками: их выдают не здесь ?>
<td><?= $row['Администрирование'] === 1 ? 'да' : 'нет' ?></td>
<td><?= $row['Техобслуживание'] === 1 ? 'да' : 'нет' ?></td>
<td><?= $row['ПарольЗадан'] ? 'задан' : 'нет' ?></td>
<td>
<form id="<?= e($form) ?>" method="post" action="<?= e(url('/settings/users')) ?>">
<?php // Ключ человека — то, чем его нашли: фамилия, имя и группа. Фамилию и имя правят выше, ?>
<?php // поэтому старые значения уезжают отдельно: иначе правка не нашла бы строку. ?>
<input name="_csrf" type="hidden" value="<?= e($csrf) ?>">
<input name="key_surname" type="hidden" value="<?= e($row['Фамилия']) ?>">
<input name="key_name" type="hidden" value="<?= e($row['Имя']) ?>">
<button type="submit" name="action" value="save">Сохранить</button>
<button type="submit" name="action" value="password"><?= $row['ПарольЗадан'] ? 'Заменить пароль' : 'Выдать пароль' ?></button>
<?php if (!$own): ?>
<button type="submit" name="action" value="remove">Убрать из группы</button>
<?php endif; ?>
</form>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<p class="note">«Убрать из группы» убирает человека совсем — и только если за ним нет записей.
Кто работал, тот не убирается: база держит его дни. Такому человеку снимают «Учёт» — он остаётся
в списке и перестаёт считаться в среднем.</p>
<?php endif; ?>
