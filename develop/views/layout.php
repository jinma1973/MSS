<?php
/**
 * Общий каркас страницы.
 *
 * @var string $content
 * @var string $appName
 * @var int $sessionIdle
 * @var string|null $title
 */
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
<script src="<?= e(asset('app.js')) ?>" defer></script>
</body>
</html>
