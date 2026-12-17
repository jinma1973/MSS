<?php
/*
 * Общий каркас страницы.
 *
 * @var string $content
 * @var string $appName
 * @var int $sessionIdle
 * @var string|null $title
 * @var \App\Domain\Auth\User|null $user вошедший, каким его нашёл шлюз: точка входа кладёт его
 *     в общие значения вида, и каркас печатает по нему строку о вошедшем. Пусто там, где право
 *     не спрашивали, — на главной и на форме входа: тогда строки нет вовсе
 * @var \App\Infrastructure\Database\SqlLog|null $sqlLog счётчик запросов к базе (§16);
 *     приходит общим данным вида из точки входа, у остальных потребителей его нет
 * @var string $pageGroup русское имя группы этой страницы: из адреса, а без группы в адресе — своя
 *     (решение 83). Кладёт его шлюз, и по нему меню остаётся в той же группе (решение 87)
 * @var string $pageLatin латиница группы из адреса; пусто, если адрес группы не называет
 * @var string $calendarUrl путь к экрану дня для пункта «Календарь работы»: латиница группы
 *     страницы и день, посчитанный точкой входа (решение 97). Пусто, если группа не нашлась, —
 *     тогда пункт печатается словами, без ссылки
 */
use App\Domain\Auth\Rights;
use App\Domain\Auth\User;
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
<?php if (($user ?? null) instanceof User): ?>
<?php
// Строка о вошедшем — словами v2 (`create_user_line_html`): «Пользователь: ИМЯ ФАМИЛИЯ (ГРУППА)».
// Порядок имени и фамилии взят оттуда, а не из User::fullName(): это подпись человека, а не
// отметка о редакторе, которая пишется в базу наоборот («Фамилия Имя», sql-layer/10, п. 6).
//
// Счётчик до конца сессии ведёт assets/app.js: срок простоя приходит ему отсюда
// (data-session-idle), ответ он печатает в #session-timer, а за пять минут до конца
// показывает #session-warning.
// Без счётчика (JavaScript выключен) остаётся серверное правило: срок простоя кончился — страница
// просит войти, потому что личность в сессии живёт ровно этот срок.
?>
<div class="user">Пользователь: <?= e($user->name() . ' ' . $user->surname()) ?>
(<?= e($user->group()) ?>)
<span class="session">до конца сессии <span id="session-timer">&mdash;</span>
<a href="<?= e(url('/logout')) ?>">выход</a></span></div>
<?php
// Меню (§16, решение 87). Оно **липкое**: каждый пункт несёт в адрес ту самую группу, о которой
// эта страница, и спрашивает право на неё же. Поэтому меню не уводит из группы — администратор
// виолончели, открывший музыкантов чужой группы, остаётся в ней, переходя с экрана на экран,
// а «Моя группа» в чужой группе так и называется — чужой группой, а не своей.
//
// Группа берётся из адреса, а не из сессии (решение 83): сессия о группе ничего не знает.
// Без группы в адресе пункт ведёт на адрес без группы — то есть на свою группу, и это то же
// правило, по которому работают старые ссылки и закладки.
//
// Пунктов ровно столько, сколько экранов есть сегодня, и каждый показывается тому, у кого есть
// на него право: список, где половина ссылок ведёт к отказу, — не меню, а проверка прав
// на человеке.
// Права спрашиваются у того же User, которым уже распорядился шлюз: второго разбора прав в разметке
// не заводится. У «Групп», «Техобслуживания», «Проверок» и «Диагностики» группы в адресе нет и быть
// не может: они про всю систему, поэтому и спрашивается у них «Техобслуживание», а не право группы.
// «Параметры» стоят в том же ряду и по той же причине: настройки общие для всех групп.
//
// «Суммарные баллы» — это главная: она же и открывает сумму **своей** группы, поэтому в адресе
// у неё группы нет — это единственный пункт, который не липнет. «Календарь работы» — экран дня,
// и он открывает тот день, который система считает сегодняшним (решение 97): адрес дня приходит
// готовым из точки входа, в разметке не считается ни день, ни группа. Право у пункта то же,
// что у самого экрана дня, — «Просмотр» на группу страницы.
//
// Владельцу «Техобслуживания» видны его экраны, администратору группы — свои; оба права бывают
// у одного человека, и это не ошибка: они разные (решения 74 и 85).
$pageGroup = is_string($pageGroup ?? null) ? $pageGroup : '';
$pageLatin = is_string($pageLatin ?? null) ? $pageLatin : '';
$calendarUrl = is_string($calendarUrl ?? null) ? $calendarUrl : '';
$inGroup = $pageLatin === '' ? '' : '/' . rawurlencode($pageLatin);
$ownGroup = $pageGroup === $user->group();
?>
<p class="menu">
<a href="<?= e(url('/')) ?>">Суммарные баллы</a>
<?php if ($user->covers(Rights::VIEW, $pageGroup)): ?>
<?php if ($calendarUrl === ''): ?>
· Календарь работы
<?php else: ?>
· <a href="<?= e(url($calendarUrl)) ?>">Календарь работы</a>
<?php endif; ?>
<?php endif; ?>
<?php if ($user->covers(Rights::ADMIN, $pageGroup)): ?>
· <a href="<?= e(url('/settings/users' . $inGroup)) ?>">Управление группой</a>
· <a href="<?= e(url('/settings/group' . $inGroup)) ?>"><?= $ownGroup
    ? 'Моя группа' : 'Группа «' . e($pageGroup) . '»' ?></a>
<?php endif; ?>
<?php if ($user->can(Rights::SERVICE)): ?>
· <a href="<?= e(url('/settings/groups')) ?>">Группы</a>
· <a href="<?= e(url('/settings/maintenance')) ?>">Техобслуживание</a>
· <a href="<?= e(url('/settings/params')) ?>">Параметры</a>
· <a href="<?= e(url('/_tests')) ?>">Проверки</a>
· <a href="<?= e(url('/_health')) ?>">Диагностика</a>
<?php endif; ?>
</p>
<hr>
<p class="session_warning" id="session-warning" hidden>Сессия заканчивается: если вы что-то
заполнили, сохраните это сейчас — после окончания срока страница попросит войти заново.</p>
<?php endif; ?>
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
<p class="sql_log_total">Запросов к базе: <?= (int) $sqlLog->count() ?>,
время: <?= e(Format::milliseconds($sqlLog->totalMs())) ?> мс</p>
<?php endif; ?>
<?php if ($sqlLog->showQueries()): ?>
<ol class="sql_log_list">
<?php foreach ($sqlLog->entries() as $entry): ?>
<li><span class="sql_log_ms"><?= e(Format::milliseconds($entry['ms'])) ?> мс</span>
<pre><?= e($entry['sql']) ?></pre></li>
<?php endforeach; ?>
</ol>
<?php endif; ?>
</div>
<?php endif; ?>
<script src="<?= e(asset('app.js')) ?>" defer></script>
</body>
</html>
