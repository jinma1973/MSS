<?php
/*
 * Общий каркас страницы.
 *
 * @var string $content
 * @var string $appName
 * @var int $sessionIdle
 * @var string|null $title
 * @var \App\Infrastructure\Database\SqlLog|null $sqlLog счётчик запросов к базе (§16);
 *     приходит общим данным вида из точки входа, у остальных потребителей его нет
 */
use App\Infrastructure\Database\SqlLog;
use App\Support\View\Format;
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title ?? $appName) ?></title>
<link rel="stylesheet" href="<?= e(asset('main.css')) ?>">
</head>
<body data-session-idle="<?= (int) $sessionIdle ?>">
<div class="wrap">
<?php // $content — уже собранная разметка шаблона, экранировать её нельзя ?>
<?= $content ?>
</div>
<?php
// Диагностический подвал (§16). Включается двумя ключами config.php, по умолчанию выключен,
// поэтому в обычной странице этого блока нет вовсе — ни разметки, ни лишнего вывода.
// Проверка на instanceof, а не на непустоту: каркас рисуют и те, кто счётчика не заводил
// (проверки), и тогда подвал просто не печатается.
?>
<?php if (($sqlLog ?? null) instanceof SqlLog && $sqlLog->on()): ?>
<div class="sql_log">
<?php if ($sqlLog->showTotal()): ?>
<p class="sql_log_total">Запросов к базе: <?= (int) $sqlLog->count() ?>, время: <?= e(Format::milliseconds($sqlLog->totalMs())) ?> мс</p>
<?php endif; ?>
<?php if ($sqlLog->showQueries()): ?>
<ol class="sql_log_list">
<?php foreach ($sqlLog->entries() as $entry): ?>
<li><span class="sql_log_ms"><?= e(Format::milliseconds($entry['ms'])) ?> мс</span><pre><?= e($entry['sql']) ?></pre></li>
<?php endforeach; ?>
</ol>
<?php endif; ?>
</div>
<?php endif; ?>
<script src="<?= e(asset('app.js')) ?>" defer></script>
</body>
</html>
