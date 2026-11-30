<?php
/**
 * Страница проверок: архитектура §5, §12.
 *
 * @var list<array{group: string, rows: list<array{name: string, ok: bool, skipped: bool,
 *            expected: string, actual: string}>}> $groups
 * @var array{total: int, passed: int, failed: int, skipped: int} $summary
 * @var array{php: string, dbOk: bool, dbError: string, dbName: string, dbVersion: string} $environment
 */
?>
<h1>Проверки</h1>

<?php if ($summary['failed'] > 0): ?>
<p class="error">Не пройдено проверок: <?= (int) $summary['failed'] ?>.</p>
<?php elseif ($summary['skipped'] > 0): ?>
<p class="success">Ошибок нет.</p>
<?php else: ?>
<p class="success">Все проверки пройдены.</p>
<?php endif; ?>

<table>
<tbody>
<tr><td>Пройдено</td><td><?= (int) $summary['passed'] ?></td></tr>
<tr><td>Не пройдено</td><td><?= (int) $summary['failed'] ?></td></tr>
<tr><td>Пропущено</td><td><?= (int) $summary['skipped'] ?></td></tr>
<tr><td>Всего</td><td><?= (int) $summary['total'] ?></td></tr>
<tr><td>PHP</td><td><?= e($environment['php']) ?></td></tr>
<?php if ($environment['dbOk']): ?>
<tr>
  <td>База</td>
  <td><code><?= e($environment['dbName']) ?></code>, <?= e($environment['dbVersion']) ?></td>
</tr>
<?php else: ?>
<tr><td>База</td><td class="error">нет соединения</td></tr>
<?php endif; ?>
</tbody>
</table>

<?php if (!$environment['dbOk']): ?>
<p class="error">Соединение с базой не установлено, проверки согласия PHP и SQL пропущены.</p>
<p><code><?= e($environment['dbError']) ?></code></p>
<p>Проверьте реквизиты в <code>config/local.php</code>. Проверки формулы на PHP от базы не зависят
и выполняются в любом случае.</p>
<?php endif; ?>

<?php foreach ($groups as $group): ?>
<h2><?= e($group['group']) ?></h2>
<table>
<thead>
<tr><td>случай</td><td>результат</td></tr>
</thead>
<tbody>
<?php foreach ($group['rows'] as $row): ?>
<?php
$state = $row['skipped'] ? 'no_data' : ($row['ok'] ? 'success' : 'error');
$label = $row['skipped'] ? 'пропущено' : ($row['ok'] ? 'пройдено' : 'НЕ ПРОЙДЕНО');

if ($row['skipped']) {
    $detail = 'Почему: ' . $row['actual'];
} elseif ($row['expected'] === '') {
    $detail = 'Сбой: ' . $row['actual'];
} else {
    $detail = 'Ожидалось: ' . $row['expected'] . ' — получено: ' . $row['actual'];
}
?>
<tr>
<td><?= e($row['name']) ?></td>
<td class="<?= e($state) ?>"><?= e($label) ?></td>
</tr>
<?php if (!$row['ok']): ?>
<tr><td colspan="2" class="note"><?= e($detail) ?></td></tr>
<?php endif; ?>
<?php endforeach; ?>
</tbody>
</table>
<?php endforeach; ?>

<p class="note">
Случаи для этих проверок посчитаны вручную по §6 записки, а не сняты с работающего кода:
проверка сверяет расчёт на PHP и тот же расчёт в запросе между собой, поэтому совпадение
двух половин формулы и есть её результат. В v2 этих половин было две и они разошлись.
</p>

<p class="note">
Запуск — обновление страницы, отдельной кнопки нет: запросов, меняющих данные,
здесь не бывает. Право «Техобслуживание» (§5, §16) появится позже; пока страницу закрывает
шлюз разработки, как и весь раздел <code>/develop/</code>.
</p>
