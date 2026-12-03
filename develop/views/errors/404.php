<?php
/**
 * @var string $path
 * @var list<array{Название: string, Ссылка: string|null}>|null $groups
 */
?>
<h1>404</h1>
<p>Такой страницы нет.</p>
<p><code><?= e($path ?? '') ?></code></p>
<?php if (($groups ?? []) !== []): ?>
<?php // Список групп — только у страницы дня: без него ошибка в адресе оставляет человека без выхода на экран дня (адреса групп больше нигде не напечатаны) ?>
<p>Выберите группу — откроется последний день с данными:</p>
<ul>
<?php foreach ($groups as $group): ?>
<li>
<?php if ($group['Ссылка'] === null): ?>
<?= e($group['Название']) ?> — в базе нет ни одного дня
<?php else: ?>
<a href="<?= e($group['Ссылка']) ?>"><?= e($group['Название']) ?></a>
<?php endif; ?>
</li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<p><a href="<?= e(url('/')) ?>">На главную</a></p>
