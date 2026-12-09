<?php
/**
 * Форма входа — словами v2 (login.php).
 *
 * @var string|null $problem «базы нет»: формы нет вовсе, показывать её нечем
 * @var string|null $notice  слово над формой: база закрыта на техобслуживание
 * @var string|null $error   неудача входа (неверный пароль, устаревшая форма)
 * @var string $csrf         отметка от подделки
 */
?>
<h1>Вход</h1>
<?php if ($problem !== null): ?>
<p class="error"><?= e($problem) ?></p>
<?php else: ?>
<?php if ($notice !== null): ?>
<p class="warning"><?= e($notice) ?></p>
<?php endif; ?>
<?php if ($error !== null): ?>
<p class="error"><?= e($error) ?></p>
<p class="note">Пароль чувствителен к регистру. Если войти не удаётся, проверьте:</p>
<ul class="note">
    <li>Не включён ли Caps Lock;</li>
    <li>Включена ли английская раскладка клавиатуры;</li>
    <li>Не отключён ли приём cookies в браузере.</li>
</ul>
<?php endif; ?>
<form method="post" action="<?= e(url('/login')) ?>">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    <p><label>Пароль: <input id="pwd" type="password" name="password" maxlength="6" size="6"
        autocomplete="current-password" autofocus></label></p>
    <p><button type="submit">Вход</button></p>
</form>
<?php endif; ?>
