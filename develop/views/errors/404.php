<?php
/**
 * @var string $path
 */
?>
<h1>404</h1>
<p>Такой страницы нет.</p>
<p><code><?= e($path ?? '') ?></code></p>
<p><a href="<?= e(url('/')) ?>">На главную</a></p>
