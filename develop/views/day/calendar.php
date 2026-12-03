<?php
/**
 * Календарь месяца: записка, §5.
 *
 * Разметка повторяет v2 (lib/classCalendarTable.php): таблица с классом «calendar» (вправо,
 * float), строка навигации по годам и месяцам, строка дней недели, недели по семь клеток
 * и — когда показанный день попал в сетку — строка «<< 07 >>» для перехода по дням.
 *
 * Класс состояния стоит на ссылке, а фон оплаченного дня — на клетке. Это тоже из v2: правила
 * CSS v2 (.day_off, .no_data, a.out_of_range_date, .another_month a.day_off) написаны под ссылку,
 * а оплата в v2 была inline-стилем на клетке. Готовые имена классов считает DayController.
 *
 * @var list<array{Дата: string, Число: string, ВМесяце: bool, Класс: string, КлассКлетки: string,
 *            КлассСсылки: string, Подпись: string|null, Выбран: bool, Ссылка: string}> $calendar
 * @var array{Месяц: string, Год: string, ДниНедели: list<string>, ПредМесяц: string, СледМесяц: string,
 *            ПредГод: string, СледГод: string,
 *            День: array{Число: string, Пред: string, След: string}|null} $nav
 */
?>
<table class="calendar">
<tr>
<td colspan="7" class="navigation">
<a href="<?= e($nav['ПредГод']) ?>">&laquo;</a>
<a href="<?= e($nav['ПредМесяц']) ?>">&lsaquo;</a>
<?= e($nav['Месяц']) ?> <?= e($nav['Год']) ?>
<a href="<?= e($nav['СледМесяц']) ?>">&rsaquo;</a>
<a href="<?= e($nav['СледГод']) ?>">&raquo;</a>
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
<td<?= $cell['КлассКлетки'] === '' ? '' : ' class="' . e($cell['КлассКлетки']) . '"' ?>><a<?= $cell['КлассСсылки'] === '' ? '' : ' class="' . e($cell['КлассСсылки']) . '"' ?><?= $cell['Подпись'] === null ? '' : ' title="' . e($cell['Подпись']) . '"' ?> href="<?= e($cell['Ссылка']) ?>"><?= e($cell['Число']) ?></a></td>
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
