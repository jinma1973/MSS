<?php
/**
 * Диагностика каркаса: /_health (architecture.md §16).
 *
 * Страница показывает устройство системы: версию PHP, базовый путь, каталог настроек,
 * живость базы и её настройки. Право у неё «Техобслуживание», поэтому список групп, который
 * стоял тут раньше, ушёл на /settings/groups — туда, где группы правят.
 *
 * @var \App\Support\Config\Config $config
 * @var array{ok: bool, error: string, version: string, tables: int, sql_mode: string, counts: array<string, int>} $db
 * @var string $groupTail хвост группы из адреса: экран общий, группу ему несёт точка входа
 */

// Каталог настроек и базовый путь берутся у самих настроек и у помощника адресов, а не
// из констант точки входа: страница собирается и в вебе, и проверкой в консоли, где этих
// констант нет (tests/Checks/HealthChecks.php).
$docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
$cfgDir = realpath($config->directory());
$base = rtrim(url(''), '/') ?: '/';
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
<tr><td>Базовый путь</td><td><code><?= e($base) ?></code></td></tr>
<tr><td>Каталог настроек</td><td><code><?= e($config->directory()) ?></code></td></tr>
<tr><td>Настройки вне веб-корня</td><td><?= $outside ? 'да' : 'НЕТ — проверить размещение' ?></td></tr>
<tr><td>Режим отладки</td><td><?= $config->isDebug() ? 'включён' : 'выключен' ?></td></tr>
<tr><td>Сессия</td><td><code><?= e(session_name()) ?></code>, бездействие до <?= (int) $sessionIdle ?> с</td></tr>
<tr><td>Таймер сессии</td><td><span id="session-timer">—</span></td></tr>
</tbody>
</table>

<p id="session-warning" class="warning" hidden>Сессия скоро истечёт, сохраните изменения.</p>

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

<?php // У главной теперь своё дело — переход на учёт своей группы, — и она не диагностика,
// поэтому диагностика стоит отдельным адресом: /_health (§16). ?>
<p class="note">Главная: <a href="<?= e(url('/')) ?>"><?= e(url('/')) ?></a> — переход на учёт
своей группы; сама главная ничего не показывает.</p>

<p class="note">Проверка маршрута: <a href="<?= e(url('/_ping')) ?>"><?= e(url('/_ping')) ?></a></p>

<?php // Хвост группы несёт и эта ссылка: «Проверки» — такой же общий экран, и переход
// на них с этой страницы группа потерялся бы (§5, решение 87). ?>
<p class="note">Проверки формулы: <a href="<?= e(url('/_tests') . ($groupTail ?? '')) ?>"><?= e(url('/_tests')) ?></a></p>
