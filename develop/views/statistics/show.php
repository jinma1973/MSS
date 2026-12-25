<?php
/**
 * Экран статистики: §7.
 *
 * Одна таблица на весь экран: подтаблицы блоков столбцов и сводная подтаблица частичных итогов
 * идут одна за другой внутри одной <table class="musicians">, а между всеми ними — разделительная
 * строка <tr class="white">. Отдельной таблицы у сводной нет, и <thead> тоже нет: шапка каждой
 * подтаблицы — своя строка <tr class="head">, как у блока столбцов (решение 124).
 *
 * Столбцы разбиты на блоки по числу колонок из настройки (statistics.columns_per_table).
 * Правый столбец подтаблицы блока — «частичный итог», то есть сумма собственных столбцов блока;
 * у единственной подтаблицы он называется «итого» — это и есть итог по строке. В сводной столбцами
 * стали блоки, справа — «итого»; перед ним столько пустых клеток, сколько сводной не хватает
 * до ширины самого широкого блока, чтобы все правые столбцы встали один под другим.
 *
 * «Фамилия» и «Имя» — две клетки в каждой подтаблице. Исключение — первая клетка шапки первой
 * подтаблицы: это угол со стрелками, растянутый на оба имени, слов «Фамилия Имя» там нет
 * (как в v2 и в примере заказчика).
 *
 * Столбца «корректировка» на экране нет: он снят до этапа корректировок (§8, решение 124).
 *
 * Разметка воспроизводит v2 (classStatisticsTable.php, show_statistics.php):
 *   - <tr class="head"> в каждой подтаблице со стрелками навигации в первой;
 *   - разделитель <tr class="white"> между подтаблицами;
 *   - cells: points (с цветом) и points_ill (фиолетовая пометка без цвета);
 *   - заголовок в <span class="h">.
 *
 * @var array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
 * @var string $address
 * @var int $level
 * @var string $title
 * @var bool $empty
 * @var array{before: string, middle: string, prev: string, next: string, arrows: bool} $corner
 * @var list<array{columns: list<array{label: string, href: string}>, padding: int,
 *                 sumLabel: string}> $columns
 * @var int $separatorWidth
 * @var list<array{Фамилия: string, Имя: string, total: string, totalColor: string,
 *          totalWorking: int,
 *          blocks: list<array{cells: list<array{text: string, purple: bool, color: string}>,
 *                             blockTotal: string, blockColor: string}>}> $rows
 * @var array{padding: int, columns: list<string>,
 *            rows: list<array{Фамилия: string, Имя: string,
 *                             cells: list<array{text: string, color: string}>,
 *                             total: string, totalColor: string}>}|null $summary
 * @var array{href: string, text: string}|null $higherLink
 */
?>
<p>
<span class="h"><?= e($title) ?></span>
</p>

<?php if ($empty): ?>
<p class="no_data">Нет данных</p>
<?php else: ?>
<table class="musicians">
<?php foreach ($columns as $ci => $block): ?>
<?php if ($ci > 0): ?>
<tr class="white"><td colspan="<?= (int) $separatorWidth ?>">&nbsp;</td></tr>
<?php endif; ?>
<tr class="head"><?php if ($ci === 0): ?><td colspan="2" class="navigation"><?php if ($corner['before'] !== ''): ?><?= e($corner['before']) ?>&nbsp;<?php endif; ?><?php if ($corner['arrows']): ?><a href="<?= e($corner['prev']) ?>">&lt;&lt;</a>&nbsp;<?php endif; ?><?= e($corner['middle']) ?><?php if ($corner['arrows']): ?>&nbsp;<a href="<?= e($corner['next']) ?>">&gt;&gt;</a><?php endif; ?></td><?php else: ?><td>Фамилия</td><td>Имя</td><?php endif; ?>
<?php foreach ($block['columns'] as $col): ?>
<td><a href="<?= e($col['href']) ?>"><?= e($col['label']) ?></a></td>
<?php endforeach; ?>
<?php for ($p = 0; $p < (int) $block['padding']; $p++): ?>
<td></td>
<?php endfor; ?>
<td><?= e($block['sumLabel']) ?></td>
</tr>
<?php foreach ($rows as $row): ?>
<?php $b = $row['blocks'][$ci]; ?>
<tr title="<?= e($row['Фамилия']) ?> <?= e($row['Имя']) ?>">
<td><?= e($row['Фамилия']) ?></td>
<td><?= e($row['Имя']) ?></td>
<?php foreach ($b['cells'] as $cell): ?>
<?php if ($cell['purple']): ?>
<td class="points_ill"><?= e($cell['text']) ?></td>
<?php else: ?>
<td class="points" style="background-color: #<?= e($cell['color']) ?>"><?= e($cell['text']) ?></td>
<?php endif; ?>
<?php endforeach; ?>
<?php for ($p = 0; $p < (int) $block['padding']; $p++): ?>
<td></td>
<?php endfor; ?>
<?php if (empty($b['cells']) && ($row['totalWorking'] ?? 1) === 0): ?>
<td class="points_ill"><?= e($b['blockTotal']) ?></td>
<?php else: ?>
<td class="points" style="background-color: #<?= e($b['blockColor']) ?>"><?= e($b['blockTotal']) ?></td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
<?php endforeach; ?>
<?php if ($summary !== null): ?>
<tr class="white"><td colspan="<?= (int) $separatorWidth ?>">&nbsp;</td></tr>
<tr class="head">
<td>Фамилия</td>
<td>Имя</td>
<?php foreach ($summary['columns'] as $range): ?>
<td><?= e($range) ?></td>
<?php endforeach; ?>
<?php for ($p = 0; $p < (int) $summary['padding']; $p++): ?>
<td></td>
<?php endfor; ?>
<td>итого</td>
</tr>
<?php foreach ($summary['rows'] as $srow): ?>
<tr>
<td><?= e($srow['Фамилия']) ?></td>
<td><?= e($srow['Имя']) ?></td>
<?php foreach ($srow['cells'] as $cell): ?>
<td class="points" style="background-color: #<?= e($cell['color']) ?>"><?= e($cell['text']) ?></td>
<?php endforeach; ?>
<?php for ($p = 0; $p < (int) $summary['padding']; $p++): ?>
<td></td>
<?php endfor; ?>
<td class="points" style="background-color: #<?= e($srow['totalColor']) ?>"><?= e($srow['total']) ?></td>
</tr>
<?php endforeach; ?>
<?php endif; ?>
</table>
<?php endif; ?>

<?php if ($higherLink !== null): ?>
<p><a href="<?= e($higherLink['href']) ?>"><?= e($higherLink['text']) ?></a></p>
<?php endif; ?>
