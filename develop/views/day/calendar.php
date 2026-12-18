<?php
/**
 * Календарь месяца: записка, §5.
 *
 * Разметка повторяет v2 (lib/classCalendarTable.php): таблица с классом «calendar» (вправо,
 * float), три строки навигации — годы, месяцы и, когда показанный день попал в сетку, дни, —
 * строка дней недели и недели по семь клеток.
 *
 * Навигация идёт двумя строками, а не одной: «<< 2025 >>» над «<< ноябрь >>», и каждая стрелка
 * ведёт в свою единицу счёта. В v3 обе пары стояли в одной строке — это расхождение с v2
 * (решение 101, ответ 10). Стрелки — &lt;&lt; и &gt;&gt;, как в v2: пара show_day_3 показывает,
 * что v2 печатал именно их, а не кавычки-лапки.
 *
 * Класс состояния стоит на ссылке, а фон оплаченного дня — на клетке. Это тоже из v2: правила
 * CSS v2 (.day_off, .no_data, a.out_of_range_date, .another_month a.day_off) написаны под ссылку,
 * а оплата в v2 была inline-стилем на клетке. Готовые имена классов считает DayController.
 *
 * Клетка выбранного дня — не ссылка (решение 102: ссылка не ведёт на свою же страницу), поэтому
 * у неё нет href, а состояние стоит на <span>: пустой адрес браузер понял бы как переход на ту же
 * страницу, то есть как ссылку в никуда.
 *
 * @var list<array{Дата: string, Число: string, ВМесяце: bool, Класс: string, КлассКлетки: string,
 *            КлассСсылки: string, Подпись: string|null, Выбран: bool, Ссылка: string}> $calendar
 * @var array{Месяц: string, Год: string, ДниНедели: list<string>, ПредМесяц: string, СледМесяц: string,
 *            ПредГод: string, СледГод: string,
 *            День: array{Число: string, Пред: string, След: string}|null} $nav
 */
?>
<table class="calendar">
<tr class="navigation">
<td colspan="7">
<a href="<?= e($nav['ПредГод']) ?>">&lt;&lt;</a>
<?= e($nav['Год']) ?>
<a href="<?= e($nav['СледГод']) ?>">&gt;&gt;</a>
</td>
</tr>
<tr class="navigation">
<td colspan="7">
<a href="<?= e($nav['ПредМесяц']) ?>">&lt;&lt;</a>
<?= e($nav['Месяц']) ?>
<a href="<?= e($nav['СледМесяц']) ?>">&gt;&gt;</a>
</td>
</tr>
<tr>
<?php foreach ($nav['ДниНедели'] as $day): ?>
<td><?= e($day) ?></td>
<?php endforeach; ?>
</tr>
<?php foreach (array_chunk($calendar, 7) as $week): ?>
<tr>
<?php foreach ($week as $cell): ?>
<td<?= $cell['КлассКлетки'] === '' ? '' : ' class="' . e($cell['КлассКлетки']) . '"' ?>><?php if ($cell['Ссылка'] === ''): ?><span<?= $cell['КлассСсылки'] === '' ? '' : ' class="' . e($cell['КлассСсылки']) . '"' ?><?= $cell['Подпись'] === null ? '' : ' title="' . e($cell['Подпись']) . '"' ?>><?= e($cell['Число']) ?></span><?php else: ?><a<?= $cell['КлассСсылки'] === '' ? '' : ' class="' . e($cell['КлассСсылки']) . '"' ?><?= $cell['Подпись'] === null ? '' : ' title="' . e($cell['Подпись']) . '"' ?> href="<?= e($cell['Ссылка']) ?>"><?= e($cell['Число']) ?></a><?php endif; ?></td>
<?php endforeach; ?>
</tr>
<?php endforeach; ?>
<?php if ($nav['День'] !== null): ?>
<tr class="navigation">
<td colspan="7">
<a href="<?= e($nav['День']['Пред']) ?>">&lt;&lt;</a>
<?= e($nav['День']['Число']) ?>
<a href="<?= e($nav['День']['След']) ?>">&gt;&gt;</a>
</td>
</tr>
<?php endif; ?>
</table>
