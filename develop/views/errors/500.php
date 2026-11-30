<?php
/**
 * @var string $message
 */
?>
<h1>500</h1>
<p>Внутренняя ошибка. Подробности записаны в журнал сервера.</p>
<?php if (($message ?? '') !== ''): ?>
<p><code><?= e($message) ?></code></p>
<?php endif; ?>
<p><a href="<?= e(url('/')) ?>">На главную</a></p>
