<?php
/**
 * Диагностическая страница каркаса. Удаляется, когда появятся настоящие экраны.
 *
 * @var \App\Support\Config\Config $config
 * @var array{ok: bool, error: string, version: string, tables: int, sql_mode: string, counts: array<string, int>} $db
 * @var list<array{Название: string, Сумма: string, Статистика: string}> $groups
 */

$docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
$cfgDir = realpath(APP_CONFIG_DIR);
$outside = $docRoot !== false && $cfgDir !== false
    && !str_starts_with($cfgDir . '/', $docRoot . '/');
?>
<h1>Каркас работает</h1>

<p class="success">Маршрутизация, шлюз, настройки и шаблоны на месте.</p>

<table>
<tbody>
<tr><td>PHP</td><td><?= e(PHP_VERSION) ?></td></tr>
<tr><td>SAPI</td><td><?= e(PHP_SAPI) ?></td></tr>
<tr><td>Часовой пояс</td><td><?= e(date_default_timezone_get()) ?></td></tr>
<tr><td>Базовый путь</td><td><code><?= e(APP_BASE === '' ? '/' : APP_BASE) ?></code></td></tr>
<tr><td>Каталог настроек</td><td><code><?= e(APP_CONFIG_DIR) ?></code></td></tr>
<tr><td>Настройки вне веб-корня</td><td><?= $outside ? 'да' : 'НЕТ — проверить размещение' ?></td></tr>
<tr><td>Режим отладки</td><td><?= $config->isDebug() ? 'включён' : 'выключен' ?></td></tr>
<tr><td>Сессия</td><td><code><?= e(session_name()) ?></code>, бездействие до <?= (int) $sessionIdle ?> с</td></tr>
<tr><td>Таймер сессии</td><td><span id="session-timer">—</span></td></tr>
</tbody>
</table>

<p id="session-warning" class="error" hidden>Сессия скоро истечёт, сохраните изменения.</p>

<h2>База данных</h2>

<?php if ($db['ok']): ?>
<p class="success">Соединение установлено.</p>
<table>
<tbody>
<tr><td>Сервер</td><td><?= e($db['version']) ?></td></tr>
<tr><td>sql_mode сессии</td><td><code><?= e($db['sql_mode']) ?></code></td></tr>
<tr><td>Таблиц в базе</td><td><?= (int) $db['tables'] ?></td></tr>
<?php foreach ($db['counts'] as $name => $count): ?>
<tr><td><?= e($name) ?></td><td><?= (int) $count ?></td></tr>
<?php endforeach; ?>
</tbody>
</table>
<?php else: ?>
<p class="error">Соединение не установлено.</p>
<p><code><?= e($db['error']) ?></code></p>
<p>Проверьте реквизиты в <code>config/local.php</code> и права пользователя БД на эту базу.</p>
<?php endif; ?>

<h2>Группы</h2>

<?php // Список групп — временный, вместо страницы групп v2 (instruments.php): он нужен, чтобы
// сверить новый расчёт со старым глазами, группой за группой. Подпись — «Ирм», как в v2
// («Группа скрипок»), сумма открывается без параметров — это и есть весь учётный период. ?>
<p class="note">Ссылки — на весь учётный период: у суммы отсутствующие даты и означают весь период
группы, статистика открывается третьим уровнем («весь учётный период»). Так же называлась и вела
себя страница групп в v2 — только там статистики рядом не было.</p>

<?php if ($groups === []): ?>
<p class="note">Список групп появится, когда база ответит.</p>
<?php else: ?>
<table>
<tbody>
<tr class="head"><td>Группа</td><td>Сумма</td><td>Статистика</td></tr>
<?php foreach ($groups as $group): ?>
<tr>
<td>Группа <?= e($group['Название']) ?></td>
<td><a href="<?= e($group['Сумма']) ?>">баллы за период</a></td>
<td><a href="<?= e($group['Статистика']) ?>">весь учётный период</a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php endif; ?>

<p class="note">Проверка маршрута: <a href="<?= e(url('/_ping')) ?>"><?= e(url('/_ping')) ?></a></p>

<p class="note">Проверки формулы: <a href="<?= e(url('/_tests')) ?>"><?= e(url('/_tests')) ?></a></p>
