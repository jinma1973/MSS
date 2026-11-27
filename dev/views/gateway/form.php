<?php
/**
 * @var string|null $error
 * @var string $csrf
 */
?>
<h1>Шлюз разработки</h1>
<p>Раздел закрыт. Введите пароль.</p>

<?php if (($error ?? '') !== ''): ?>
<p class="error"><?= e($error) ?></p>
<?php endif; ?>

<form method="post" action="<?= e($_SERVER['REQUEST_URI'] ?? url('/')) ?>">
<input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
<p><label>Пароль <input type="password" name="password" autocomplete="current-password" autofocus></label></p>
<p><button type="submit">Войти</button></p>
</form>
