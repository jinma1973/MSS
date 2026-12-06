<?php
/**
 * Экран статистики: §7.
 *
 * Таблица баллов за период: дни месяца / месяцы года / годы учётного периода. Столбцы разбиты
 * на блоки по числу колонок из настройки (statistics.columns_per_table). Между блоками —
 * разделительная строка с частичным итогом. Если блоков больше одного, под таблицами —
 * сводная таблица частичных итогов.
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
<?php if ($corner['before'] !== ''): ?><br><?= e($corner['before']) ?><?php endif; ?>
<?php if ($corner['arrows'] && $corner['prev'] !== ''): ?>
<a href="<?= e($corner['prev']) ?>">&#8249;&#8249;</a>
<?php endif; ?>
<?= e($corner['middle']) ?>
<?php if ($corner['arrows'] && $corner['next'] !== ''): ?>
<a href="<?= e($corner['next']) ?>">&#8250;&#8250;</a>
<?php endif; ?>
</p>
<?php if ($empty): ?>
<p class="no_data">Нет данных</p>
<?php else: ?>
<?php // Таблицы по блокам: каждая — отдельный <table>, между ними — разделитель ?>
<?php foreach ($columns as $ci => $block): ?>
<?php if ($ci > 0): ?>
<?php // Разделительная строка: частичный итог и, если есть, корректировка ?>
<tr><td colspan="<?= (int) $separatorWidth ?>"><hr></td></tr>
<?php foreach ($rows as $row): ?>
<?php $b = $row['blocks'][$ci - 1]; ?>
<tr style="background-color: #<?= e($b['partialColor']) ?>">
<td><?= e($row['Фамилия']) ?></td>
<td><?= e($row['Имя']) ?></td>
<?php // Пустые клетки — до разделителя: он подводит черту, а не повторяет данные ?>
<?php for ($p = 0; $p < count($block['columns']); $p++): ?>
<td class="points"></td>
<?php endfor; ?>
<td class="points"><?= e($b['partialTotal']) ?></td>
<?php if ($showCorrection): ?>
<td class="points"
    style="background-color: #<?= e($b['correctionColor'] ?? '') ?>"><?= e($b['correction'] ?? '') ?></td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
<?php // Ещё одна черта отделяет разделитель от следующей таблицы ?>
<tr><td colspan="<?= (int) $separatorWidth ?>"><hr></td></tr>
<?php endif; ?>
<table class="musicians">
<thead>
<tr>
<td>Фамилия</td>
<td>Имя</td>
<?php foreach ($block['columns'] as $col): ?>
<td><a href="<?= e($col['href']) ?>"><?= e($col['label']) ?></a></td>
<?php endforeach; ?>
<?php // Пустые клетки отступа, если блок уже последнего ?>
<?php for ($p = 0; $p < (int) $block['padding']; $p++): ?>
<td></td>
<?php endfor; ?>
<td><?= e($block['sumLabel']) ?></td>
<?php if ($showCorrection): ?>
<td>к</td>
<?php endif; ?>
</tr>
</thead>
<tbody>
<?php foreach ($rows as $row): ?>
<?php $b = $row['blocks'][$ci]; ?>
<tr style="background-color: #<?= e($b['blockColor']) ?>">
<td><?= e($row['Фамилия']) ?></td>
<td><?= e($row['Имя']) ?></td>
<?php foreach ($b['cells'] as $cell): ?>
<td class="points<?= $cell['purple'] ? ' purple' : '' ?>"
    style="background-color: #<?= e($cell['color']) ?>"><?= e($cell['text']) ?></td>
<?php endforeach; ?>
<?php for ($p = 0; $p < (int) $block['padding']; $p++): ?>
<td></td>
<?php endfor; ?>
<td class="points"><?= e($b['blockTotal']) ?></td>
<?php if ($showCorrection): ?>
<?php if ($b['correction'] !== null): ?>
<td class="points"
    style="background-color: #<?= e($b['correctionColor']) ?>"><?= e($b['correction']) ?></td>
<?php else: ?>
<td class="points"></td>
<?php endif; ?>
<?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endforeach; ?>
<?php // Сводная таблица частичных итогов — только когда больше одного блока ?>
<?php if ($summary !== null): ?>
<p><span class="h">Частичные итоги</span></p>
<table class="musicians">
<thead>
<tr>
<td>Фамилия</td>
<td>Имя</td>
<?php foreach ($summary['columns'] as $range): ?>
<td><?= e($range) ?></td>
<?php endforeach; ?>
<td>итого</td>
<?php if ($showCorrection): ?>
<td>к</td>
<?php endif; ?>
</tr>
</thead>
<tbody>
<?php foreach ($summary['rows'] as $srow): ?>
<tr>
<td><?= e($srow['Фамилия']) ?></td>
<td><?= e($srow['Имя']) ?></td>
<?php foreach ($srow['cells'] as $cell): ?>
<td class="points"
    style="background-color: #<?= e($cell['color']) ?>"><?= e($cell['text']) ?></td>
<?php endforeach; ?>
<td class="points"
    style="background-color: #<?= e($srow['totalColor']) ?>"><?= e($srow['total']) ?></td>
<?php if ($showCorrection): ?>
<td class="points"></td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
<?php // Ссылка на уровень выше ?>
<?php if ($higherLink !== null): ?>
<p><a href="<?= e($higherLink['href']) ?>"><?= e($higherLink['text']) ?></a></p>
<?php endif; ?>
<?php endif; ?>