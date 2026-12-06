<?php
/**
 * Экран статистики: §7.
 *
 * Таблица баллов за период: дни месяца / месяцы года / годы учётного периода. Столбцы разбиты
 * на блоки по числу колонок из настройки (statistics.columns_per_table). Между блоками —
 * разделительная строка, внутри каждого блока — своя шапка и строки музыкантов.
 * Сводная таблица частичных итогов — когда блоков больше одного.
 *
 * Разметка воспроизводит v2 (classStatisticsTable.php, show_statistics.php):
 *   - <tr class="head"> в каждом блоке со стрелками навигации в первом;
 *   - разделитель <tr class="white"> между блоками;
 *   - cells: points (с цветом) и points_ill (фиолетовая пометка без цвета);
 *   - сводная таблица с <thead> и без <tbody>;
 *   - заголовок в <span class="h">.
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
 *          totalWorking: int,
 *          blocks: list<array{cells: list<array{text: string, purple: bool, color: string}>,
 *                             blockTotal: string, blockColor: string,
 *                             partialTotal: string, partialColor: string,
 *                             correction: string|null, correctionColor: string}>}> $rows
 * @var array{columns: list<string>, rows: list<array{Фамилия: string, Имя: string,
 *              cells: list<array{text: string, color: string}>,
 *              total: string, totalColor: string}>}|null $summary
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
<tr class="head">
<?php if ($ci === 0): ?>
<td colspan="2" class="navigation">
<?php if ($corner['before'] !== ''): ?><?= e($corner['before']) ?>&nbsp;<?php endif; ?>
<?php if ($corner['arrows']): ?><a href="<?= e($corner['prev']) ?>">&lt;&lt;</a>&nbsp;<?php endif; ?>
<?= e($corner['middle']) ?>
<?php if ($corner['arrows']): ?>&nbsp;<a href="<?= e($corner['next']) ?>">&gt;&gt;</a><?php endif; ?>
</td>
<?php else: ?>
<td colspan="2">Фамилия&nbsp;Имя</td>
<?php endif; ?>
<?php foreach ($block['columns'] as $col): ?>
<td><a href="<?= e($col['href']) ?>"><?= e($col['label']) ?></a></td>
<?php endforeach; ?>
<?php for ($p = 0; $p < (int) $block['padding']; $p++): ?>
<td></td>
<?php endfor; ?>
<td><?= e($block['sumLabel']) ?></td>
<?php if ($showCorrection): ?>
<td>корректировка</td>
<?php endif; ?>
</tr>
<?php foreach ($rows as $row): ?>
<?php $b = $row['blocks'][$ci]; ?>
<tr>
<td><?= e($row['Фамилия']) ?></td>
<td title="<?= e($row['Фамилия']) ?> <?= e($row['Имя']) ?>"><?= e($row['Имя']) ?></td>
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
<?php if ($showCorrection): ?>
<?php if ($b['correction'] !== null): ?>
<td class="points" style="background-color: #<?= e($b['correctionColor']) ?>"><?= e($b['correction']) ?></td>
<?php else: ?>
<td class="points"></td>
<?php endif; ?>
<?php endif; ?>
</tr>
<?php endforeach; ?>
<?php endforeach; ?>
</table>

<?php if ($summary !== null): ?>
<table class="musicians">
<thead>
<tr>
<td>Фамилия</td>
<td>Имя</td>
<?php foreach ($summary['columns'] as $range): ?>
<td><?= e($range) ?></td>
<?php endforeach; ?>
<td>частичный итог</td>
</tr>
</thead>
<?php foreach ($summary['rows'] as $srow): ?>
<tr>
<td><?= e($srow['Фамилия']) ?></td>
<td><?= e($srow['Имя']) ?></td>
<?php foreach ($srow['cells'] as $cell): ?>
<td class="points" style="background-color: #<?= e($cell['color']) ?>"><?= e($cell['text']) ?></td>
<?php endforeach; ?>
<td class="points" style="background-color: #<?= e($srow['totalColor']) ?>"><?= e($srow['total']) ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
<?php endif; ?>

<?php if ($higherLink !== null): ?>
<p><a href="<?= e($higherLink['href']) ?>"><?= e($higherLink['text']) ?></a></p>
<?php endif; ?>
