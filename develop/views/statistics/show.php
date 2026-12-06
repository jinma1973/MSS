<?php
/**
 * Экран статистики: записка, §7.
 *
 * Порядок тот же, что в v2 (show_statistics.php): заголовок с группой и периодом, затем сводная
 * таблица «частичных итогов» (если таблиц больше одной), затем сама таблица баллов и ссылка
 * на уровень выше.
 *
 * Таблица одна на все блоки столбцов: блоки разделены строкой класса «white», а не отдельными
 * таблицами, — иначе ширина столбцов разъезжалась бы от блока к блоку (в v2 так же). Шапка —
 * строка «head» внутри tbody, без thead: она повторяется у каждого блока и вместе с ним ездит
 * по горизонтали; настоящий thead есть только у сводной таблицы.
 *
 * Столбцов может не быть вовсе — у группы, которая в этом месяце не работала ни дня: тогда блок
 * один и пустой, в шапке остаётся «итого», а в строках — нули. Пустой набор столбцов достраивает
 * StatsController (§7); без него от таблицы не осталось бы ни шапки, ни строк.
 *
 * Клетка с числом либо покрашена по баллам, либо помечена фиолетовым «points_ill» — у человека,
 * который в этом периоде не работал (решение принимает StatsCell, шаблон только печатает).
 * Столбец «корректировка» стоит последним перед итогом и повторяется в каждом блоке: в v2 он тоже
 * повторялся, потому что это одна и та же сумма за весь учётный период, а не за блок.
 *
 * @var array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
 * @var string $address
 * @var int $level
 * @var string $title
 * @var bool $empty
 * @var bool $showCorrection
 * @var array{before: string, middle: string, prev: string, next: string, arrows: bool} $corner
 * @var list<array{columns: list<array{label: string, href: string}>, padding: int,
 *                 sumLabel: string}> $columns
 * @var int $separatorWidth
 * @var list<array{Фамилия: string, Имя: string, total: string, totalColor: string,
 *                 blocks: list<array{cells: list<array{text: string, purple: bool, color: string}>,
 *                                    blockTotal: string, blockColor: string,
 *                                    partialTotal: string, partialColor: string,
 *                                    correction: string|null, correctionColor: string}>}> $rows
 * @var array{columns: list<string>, rows: list<array{Фамилия: string, Имя: string,
 *            cells: list<array{text: string, color: string}>,
 *            total: string, totalColor: string}>}|null $summary
 * @var array{href: string, text: string}|null $higherLink
 */
?>
<?php // Заголовок печатается и при пустой группе: из него видно, чью статистику и за какой период смотрят ?>
<p><span class="h"><?= e($title) ?></span></p>
<?php if ($empty): ?>
<?php // Группа не работала ни в одном дне учётного периода: таблицы у неё не бывает, и «нет данных» — про группу, а не про период (§7) ?>
<p class="no_data">Нет данных</p>
<?php else: ?>
<?php if ($summary !== null): ?>
<?php // Сводная таблица: по столбцу на блок и «итого». В клетке — сумма столбцов блока, подписанная их диапазоном ?>
<table class="musicians">
<thead>
<tr>
<td>Фамилия</td>
<td>Имя</td>
<?php foreach ($summary['columns'] as $range): ?>
<td><?= e($range) ?></td>
<?php endforeach; ?>
<td>итого</td>
</tr>
</thead>
<tbody>
<?php foreach ($summary['rows'] as $row): ?>
<tr title="<?= e($row['Фамилия'] . ' ' . $row['Имя']) ?>">
<td><?= e($row['Фамилия']) ?></td>
<td><?= e($row['Имя']) ?></td>
<?php foreach ($row['cells'] as $cell): ?>
<td class="points" style="background-color: #<?= e($cell['color']) ?>"><?= e($cell['text']) ?></td>
<?php endforeach; ?>
<td class="points" style="background-color: #<?= e($row['totalColor']) ?>"><?= e($row['total']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<br>
<?php endif; ?>
<table class="musicians">
<tbody>
<?php foreach ($columns as $index => $block): ?>
<?php if ($index > 0): ?>
<?php // Разделительная строка между блоками столбцов: та же, что в v2 (classStatisticsTable.php) ?>
<tr class="white"><td colspan="<?= e($separatorWidth) ?>">&nbsp;</td></tr>
<?php endif; ?>
<tr class="head">
<?php // Угол шапки: год и месяц со стрелками сдвига. Стрелки — всегда ссылки, в том числе за границей учёта (§7) ?>
<td colspan="2" class="navigation"><?php if ($corner['before'] !== ''): ?><?= e($corner['before']) ?>&nbsp;<?php endif; ?><?php if ($corner['arrows']): ?><a href="<?= e($corner['prev']) ?>">&lt;&lt;</a>&nbsp;<?php endif; ?><?= e($corner['middle']) ?><?php if ($corner['arrows']): ?>&nbsp;<a href="<?= e($corner['next']) ?>">&gt;&gt;</a><?php endif; ?></td>
<?php foreach ($block['columns'] as $column): ?>
<td><a href="<?= e($column['href']) ?>"><?= e($column['label']) ?></a></td>
<?php endforeach; ?>
<?php if ($showCorrection): ?>
<?php // Слова без ссылки: экрана корректировок ещё нет, а столбец с числами есть — и ему нужно имя (§8) ?>
<td>корректировка</td>
<?php endif; ?>
<?php if ($block['padding'] > 0): ?>
<?php // Узкий последний блок добивается пустым местом, чтобы столбец итога стоял в одном месте по всей высоте (v2) ?>
<td colspan="<?= e($block['padding']) ?>">&nbsp;</td>
<?php endif; ?>
<td><?= e($block['sumLabel']) ?></td>
</tr>
<?php foreach ($rows as $row): ?>
<tr title="<?= e($row['Фамилия'] . ' ' . $row['Имя']) ?>">
<td><?= e($row['Фамилия']) ?></td>
<td><?= e($row['Имя']) ?></td>
<?php foreach ($row['blocks'][$index]['cells'] as $cell): ?>
<?php if ($cell['purple']): ?>
<td class="points_ill"><?= e($cell['text']) ?></td>
<?php else: ?>
<td class="points" style="background-color: #<?= e($cell['color']) ?>"><?= e($cell['text']) ?></td>
<?php endif; ?>
<?php endforeach; ?>
<?php if ($row['blocks'][$index]['correction'] !== null): ?>
<td class="points" style="background-color: #<?= e($row['blocks'][$index]['correctionColor']) ?>"><?= e($row['blocks'][$index]['correction']) ?></td>
<?php endif; ?>
<?php if ($block['padding'] > 0): ?>
<td colspan="<?= e($block['padding']) ?>">&nbsp;</td>
<?php endif; ?>
<?php // «Частичный итог» — нарастающая сумма: последний блок показывает итог по всей строке ?>
<td class="points" style="background-color: #<?= e($row['blocks'][$index]['partialColor']) ?>"><?= e($row['blocks'][$index]['partialTotal']) ?></td>
</tr>
<?php endforeach; ?>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
<?php // Дорога наверх: месяц → год → весь учётный период. На верхнем уровне её нет ?>
<?php if ($higherLink !== null): ?>
<p><a href="<?= e($higherLink['href']) ?>"><?= e($higherLink['text']) ?></a></p>
<?php endif; ?>
