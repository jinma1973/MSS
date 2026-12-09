<?php
/**
 * Экран дня: записка, §4.
 *
 * Порядок тот же, что в v2 (show_day.php): календарь, заголовок с днём недели и датой, таблица
 * дня (у пустого дня вместо неё — слово о состоянии), затем норма оплаты, комментарий и строка
 * о том, кто вносил данные.
 *
 * @var string $title
 * @var string $date
 * @var string $editUrl ссылка на форму правки; пусто, если права «Изменение» нет — тогда ссылки
 *     на экране нет вовсе
 * @var string|null $stateWord
 * @var string|null $wordClass
 * @var float|null $norm
 * @var bool $paid
 * @var string $comment
 * @var string $editor
 * @var list<array<string, string>> $rows
 * @var string $calendarHtml
 * @var string|null $flash слово о том, что случилось перед этим переходом (§5 и §7);
 *     приходит от Flash::take() — из сессии, один раз, и у показов без записи его просто нет
 */

use App\Support\View\Format;
?>
<?php // Календарь идёт первым: он выровнен вправо (float, как в v2) и потому должен начаться выше заголовка ?>
<?= $calendarHtml ?>
<p><span class="h"><?= e($title) ?></span></p>
<?php // Слово о только что сделанном: запись дня отвечает перенаправлением (303), и слово
// доезжает сюда в сессии, а не в ответе на запись. Забирается один раз (Flash::take),
// поэтому обновление страницы его не повторяет ?>
<?php if (($flash ?? null) !== null): ?>
<p class="success"><?= e((string) $flash) ?></p>
<?php endif; ?>
<?php // Ссылка на правку — по праву «Изменение», как в v2 (sql-layer/12, вопрос 6): экран получает
// её готовой, а пустая значит «нельзя». Пустой адрес в ссылке не печатается никогда: `href=""`
// браузер понял бы как ссылку на ту же страницу, то есть как ссылку в никуда ?>
<?php if ($editUrl !== ''): ?>
<p><a href="<?= e($editUrl) ?>">Редактировать</a></p>
<?php endif; ?>
<?php if ($rows === []): ?>
<?php // Слово о состоянии печатается вместо таблицы — как в v2: либо таблица, либо слово ?>
<p class="<?= e((string) $wordClass) ?>"><?= e((string) $stateWord) ?></p>
<?php else: ?>
<table class="musicians">
<thead>
<tr>
<td>№</td>
<td>Фамилия</td>
<td>Имя</td>
<td>Статус</td>
<td>Время работы</td>
<?php if ($paid): ?>
<td>Оплата</td>
<td>Неоплаченное время</td>
<?php endif; ?>
<td>Баллы за день</td>
</tr>
</thead>
<tbody>
<?php foreach ($rows as $row): ?>
<tr<?= $row['Класс'] === '' ? '' : ' class="' . e($row['Класс']) . '"' ?>>
<td><?= e($row['Номер']) ?></td>
<td><?= e($row['Фамилия']) ?></td>
<td><?= e($row['Имя']) ?></td>
<td><?= e($row['Статус']) ?></td>
<td><?= e($row['Время']) ?></td>
<?php if ($paid): ?>
<td><?= e($row['Оплата']) ?></td>
<td><?= e($row['Неоплаченное']) ?></td>
<?php endif; ?>
<?php // «points» — выравнивание баллов вправо моноширинным шрифтом, как в v2 ?>
<td class="points"><?= e($row['Баллы']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
<?php if ($paid && $norm !== null): ?>
<p>Норма оплаты: <?= e(Format::rate($norm)) ?> ₽/час</p>
<?php endif; ?>
<?php if ($comment !== ''): ?>
<p><span class="h">Комментарий:</span><br><?= nl2br(e($comment)) ?></p>
<?php endif; ?>
<?php if ($editor !== ''): ?>
<p class="editorinfo"><?= e($editor) ?></p>
<?php endif; ?>
