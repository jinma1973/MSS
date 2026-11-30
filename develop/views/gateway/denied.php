<?php
/**
 * @var string $ip
 */
?>
<h1>Доступ закрыт</h1>
<p>Этот адрес не входит в список разрешённых.</p>
<p>Ваш адрес: <code><?= e($ip) ?></code></p>
<p>Список задаётся в <code>config/local.php</code>, ключ <code>dev.gateway.ip_allow</code>.</p>
