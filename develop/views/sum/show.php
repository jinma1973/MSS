<?php
/**
 * Экран суммы за период: записка, §6.
 *
 * Порядок тот же, что в v2 (show_sum.php): заголовок с периодом, затем один из трёх видов —
 * диаграмма баллов, таблица баллов или «дни и часы работы», — потом форма выбора периода и ссылки
 * на остальные виды.
 *
 * Ссылки названы по тому виду, куда ведут: на диаграмме — «Показать дни и часы работы», на таблице —
 * она же и «Показать диаграмму», на «днях и часах» — «Показать баллы», и ведёт она на диаграмму:
 * баллы показывает она (решение 126). На таблицу не ведёт никто — её называют адресом view=table.
 *
 * Слово «Нет данных» стоит здесь на месте показанного вида, а не вместо всего экрана, как в v2: из пустого
 * периода должна остаться дорога — форма. Остальное — слова v2 буквально, вместе с заголовками
 * столбцов, разбитыми переводом строки (таблица из семи столбцов должна оставаться узкой).
 *
 * @var array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
 * @var string $address
 * @var string $mode
 * @var string $title
 * @var string|null $problem
 * @var bool $empty
 * @var array{from: string, to: string} $form
 * @var string $detailsLink
 * @var string $diagramLink
 * @var bool $keepDetails
 * @var bool $keepTable
 * @var list<array{Фамилия: string, Имя: string, Баллы: string, Цвет: string, Нерабочий: bool}> $rows
 * @var list<array{Фамилия: string, Имя: string, Время: string, РабочиеДни: string,
 *                 НерабочиеДни: string, БольничныеДни: string, ОтпускныеДни: string}> $daysRows
 * @var array{Фамилия: string, Имя: string, Время: string, РабочиеДни: string, НерабочиеДни: string,
 *            БольничныеДни: string, ОтпускныеДни: string}|null $footer
 * @var array<string, mixed> $svg
 * @var string $diagramHtml
 */
?>
<p><span class="h"><?= e($title) ?></span></p>
<?php if ($problem !== null): ?>
<?php // Период не понять: слова вместо таблицы — и ни одного числа, которое нельзя было бы объяснить ?>
<p class="error"><?= e($problem) ?></p>
<?php elseif ($empty): ?>
<p class="no_data">Нет данных</p>
<?php elseif ($mode === 'details'): ?>
<?php // Предупреждение из v2 (show_sum.php) — дословно: по этой таблице очерёдность отдыха не считают ?>
<?php // Подпись над таблицей — предупреждение: цвет у неё общий со всеми предупреждениями ?>
<?php // сайта (решение 130), а размер свой, 6pt, и он у класса `.caption` — подпись под ?>
<?php // заголовком, а не текст для чтения (в v2 это был inline-стиль) ?>
<p class="warning caption">Таблица ниже не может быть использована для определения очерёдности отдыха! С этой целью используйте таблицу баллов.</p>
<?php // Таблица «дни и часы» стоит в своей рамке прокрутки — той же, что таблица дня (решение 111) и список ?>
<?php // группы (решение 134): семь столбцов на телефон не влезают, и вбок прокручивается она одна, а страница ?>
<?php // с заголовком, предупреждением, формой и ссылкой остаётся по ширине экрана. Рамка обнимает таблицу ?>
<?php // целиком — от шапки до строки «Вся группа». На широком экране правило рамки не действует: оно ?>
<?php // объявлено внутри @media, и там таблица стоит как в v2 ?>
<div class="table_scroll">
<table class="musicians">
<thead>
<tr>
<td>Фамилия</td>
<td>Имя</td>
<td>Рабочие<br>часы</td>
<td>Рабочие<br>дни</td>
<td>Нерабочие<br>дни</td>
<td>Дни<br>на больничном</td>
<td>Дни<br>в отпуске</td>
</tr>
</thead>
<tbody>
<?php foreach ($daysRows as $row): ?>
<tr>
<td><?= e($row['Фамилия']) ?></td>
<td><?= e($row['Имя']) ?></td>
<td><?= e($row['Время']) ?></td>
<td><?= e($row['РабочиеДни']) ?></td>
<td><?= e($row['НерабочиеДни']) ?></td>
<td><?= e($row['БольничныеДни']) ?></td>
<td><?= e($row['ОтпускныеДни']) ?></td>
</tr>
<?php endforeach; ?>
<?php if ($footer !== null): ?>
<?php // «Вся группа»: часы, больничные и отпускные по группе не считают — на их месте длинное тире (v2) ?>
<tr>
<td colspan="2"><?= e($footer['Фамилия']) ?></td>
<td class="centered">&mdash;</td>
<td><?= e($footer['РабочиеДни']) ?></td>
<td><?= e($footer['НерабочиеДни']) ?></td>
<td class="centered">&mdash;</td>
<td class="centered">&mdash;</td>
</tr>
<?php endif; ?>
</tbody>
</table>
</div>
<?php elseif ($mode === 'svg'): ?>
<?= $diagramHtml ?>
<?php else: ?>
<table class="musicians">
<thead>
<tr>
<td>Фамилия</td>
<td>Имя</td>
<td>Баллы</td>
</tr>
</thead>
<tbody>
<?php foreach ($rows as $row): ?>
<?php // Фон всей строки задан числом баллов — так было в v2 (classSummaryTable.php) ?>
<tr style="background-color: #<?= e($row['Цвет']) ?>">
<td><?= e($row['Фамилия']) ?></td>
<td><?= e($row['Имя']) ?></td>
<?php // «points» — баллы вправо моноширинным шрифтом (v2); «no_data» — за период не работал вовсе ?>
<td class="points<?= $row['Нерабочий'] ? ' no_data' : '' ?>"><?= e($row['Баллы']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>
<div>
<p>Изменить период:</p>
<form method="get" action="<?= e($address) ?>">
<?php if ($keepDetails): ?>
<?php // Вид «дни и часы работы» переживает смену периода: в v2 форма передавала его скрытым полем ?>
<input name="details" type="hidden" value="">
<?php endif; ?>
<?php if ($keepTable): ?>
<?php // Таблица — не умолчание, поэтому её вид переживает смену периода так же, как «дни и часы» ?>
<input name="view" type="hidden" value="table">
<?php endif; ?>
<?php // В поле — дата в записи браузера (ГГГГ-ММ-ДД); сам показанный период написан выше, в заголовке ?>
<input name="from" type="date" value="<?= e($form['from']) ?>">
<input name="to" type="date" value="<?= e($form['to']) ?>">
<button type="submit">изменить</button>
</form>
</div>
<?php if ($mode === 'problem'): ?>
<?php // Период не понять: ссылок на другие виды нет — их некуда вести, пока период не назван ?>
<?php elseif ($mode === 'svg'): ?>
<?php // Диаграмма и есть умолчание, и баллы — это она: ссылки на себя у неё нет ?>
<p><a href="<?= e($detailsLink) ?>">Показать дни и часы работы</a></p>
<?php elseif ($mode === 'details'): ?>
<?php // «Показать баллы» — слова v2, а ведут они на диаграмму: баллы показывает она (решение 126) ?>
<p><a href="<?= e($diagramLink) ?>">Показать баллы</a></p>
<?php else: ?>
<?php // Таблица: на «дни и часы» и на диаграмму; на саму таблицу не ведёт никто — её зовут адресом ?>
<p><a href="<?= e($detailsLink) ?>">Показать дни и часы работы</a></p>
<p><a href="<?= e($diagramLink) ?>">Показать диаграмму</a></p>
<?php endif; ?>
