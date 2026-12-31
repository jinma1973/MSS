<?php
/**
 * Форма входа — словами v2 (login.php).
 *
 * Разметка несёт и анимацию экрана: слой клеток `color_table`, полосу со словами `password_div`
 * и имена формы и кнопки — те же имена, что в v2. Имена сверяются со скриптом случаями
 * (`AuthChecks`): разметка и скрипт расходятся молча (журнал 109), а разошедшееся имя видно
 * было бы только глазами и только на этом экране — скрипт нашёл бы пустоту и просто не пошёл.
 *
 * Вид полосы — вид v2 (решение 140): прямоугольник, в нём одной строкой слова «Пароль:», поле
 * и кнопка. Заголовка «Вход» на экране нет: в v2 его не было, и слова о неудаче стоят над
 * прямоугольником. Одно расхождение с v2 названо заказчиком (решение 141): между полем и кнопкой
 * стоит пробел, хотя в v2 они стояли вплотную. Причина не названа, и здесь она не выдумана.
 * прямоугольником, как v2 ставила слово о базе. Прямоугольник — сама форма, её и красит
 * `assets/main.css` числами v2.
 *
 * @var string|null $problem «базы нет»: формы нет вовсе, показывать её нечем
 * @var string|null $notice  слово над формой: база закрыта на техобслуживание
 * @var string|null $error   неудача входа (неверный пароль, устаревшая форма)
 * @var string $csrf         отметка от подделки
 */
?>
<div id="color_table"></div>
<div id="password_div">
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
<form id="login_form" method="post" action="<?= e(url('/login')) ?>">
    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
    Пароль: <input id="pwd" type="password" name="password" maxlength="6" size="6" autocomplete="current-password" autofocus> <button type="submit" id="submit_button">Вход</button>
</form>
<?php endif; ?>
</div>
<?php // Анимация входа: только ASCII и только имена из этой разметки (assets/login.js). Файл идёт ?>
<?php // последним: ему нужны все четыре имени выше, а без базы он молча выходит — формы нет ?>
<script src="<?= e(asset('login.js')) ?>" defer></script>
