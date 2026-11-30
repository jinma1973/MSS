<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Config\Config;
use App\Support\Security\Csrf;
use App\Support\Session\Session;
use App\Support\View\View;

/**
 * Шлюз разработки: до маршрутизации пускает только своих.
 *
 * Порядок проверок: список адресов, затем пароль в сессии, затем форма.
 * Клиентский адрес берётся из X-Real-Ip — впереди nginx, REMOTE_ADDR там
 * всегда адрес прокси.
 *
 * Если пароль не задан, шлюз закрыт и объясняет, что вписать в local.php.
 * Открытым он не становится никогда.
 */
final class DevGateway
{
    private const SESSION_KEY = '_dev_gateway';

    public function __construct(
        private readonly Config $config,
        private readonly View $view,
    ) {
    }

    /**
     * @return bool true — пропустить запрос дальше
     */
    public function handle(): bool
    {
        $cfg = (array) $this->config->get('dev.gateway', []);

        if (empty($cfg['enabled'])) {
            return true;
        }

        $ip = self::clientIp();
        $allow = array_values(array_filter(
            array_map('strval', (array) ($cfg['ip_allow'] ?? [])),
            static fn (string $item): bool => $item !== ''
        ));

        if ($allow !== [] && !in_array($ip, $allow, true)) {
            $this->view->render('gateway/denied.php', ['ip' => $ip], 403);

            return false;
        }

        if (!empty($_SESSION[self::SESSION_KEY])) {
            return true;
        }

        $hash = (string) ($cfg['password_hash'] ?? '');
        $plain = (string) ($cfg['password'] ?? '');

        if ($hash === '' && $plain === '') {
            $this->view->render('gateway/not-configured.php', [], 503);

            return false;
        }

        $error = null;

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $candidate = (string) ($_POST['password'] ?? '');

            if (!Csrf::check($_POST['_csrf'] ?? null)) {
                $error = 'Форма устарела. Обновите страницу и попробуйте ещё раз.';
            } elseif (self::verify($candidate, $hash, $plain)) {
                Csrf::token();
                Session::regenerate();
                $_SESSION[self::SESSION_KEY] = time();

                header('Location: ' . ($_SERVER['REQUEST_URI'] ?? '/'), true, 303);

                return false;
            } else {
                $error = 'Неверный пароль.';
            }
        }

        $this->view->render(
            'gateway/form.php',
            ['error' => $error, 'csrf' => Csrf::token()],
            $error === null ? 200 : 401
        );

        return false;
    }

    private static function verify(string $candidate, string $hash, string $plain): bool
    {
        if ($candidate === '') {
            return false;
        }
        if ($hash !== '') {
            return password_verify($candidate, $hash);
        }

        return hash_equals($plain, $candidate);
    }

    public static function clientIp(): string
    {
        $real = $_SERVER['HTTP_X_REAL_IP'] ?? '';
        if (is_string($real) && filter_var($real, FILTER_VALIDATE_IP) !== false) {
            return $real;
        }

        $remote = $_SERVER['REMOTE_ADDR'] ?? '';

        return is_string($remote) ? $remote : '';
    }
}
