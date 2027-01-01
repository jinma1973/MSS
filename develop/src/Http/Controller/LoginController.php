<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\Rights;
use App\Domain\Auth\User;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\MetaRepository;
use App\Infrastructure\Database\SqlLog;
use App\Infrastructure\Database\UserRepository;
use App\Http\Middleware\DevGateway;
use App\Support\Config\Config;
use App\Support\Security\Csrf;
use App\Support\Session\Identity;
use App\Support\View\View;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Вход и выход: /login и /logout (architecture.md §5, §10, решения 57–67).
 *
 * Вход состоит из четырёх дел, и все четыре взяты из v2 буквально:
 *
 *   1. Задержка. В v2 перед проверкой пароля стоял сон в две секунды — против перебора.
 *      Сон остался и стоит до всякой проверки, в том числе когда форма устарела: попытка входа
 *      не должна быть дешевле двух секунд, чем бы она ни кончилась (решение 61).
 *   2. Поиск человека по паролю. Не по имени: поле на форме одно, и имя спрашивать не у кого.
 *      Ключ поиска (столбец «ПарольПоиск») находит строку одним обращением, а без ключа и без
 *      секрета строка находится перебором (решения 58–59, 64–66). Всё это делает UserRepository.
 *   3. Новая сессия и запись в журнал. Номер сессии меняется на входе, а не после него, чтобы
 *      чужой старый номер не стал номером вошедшего (Identity::put). В журнал идёт адрес
 *      из X-Real-Ip с заменой на REMOTE_ADDR и браузер из заголовка — как в v2 (решение 62).
 *   4. Переход на экран суммы своей группы — туда же, куда попадал человек в v2 после входа.
 *
 * Отказов три вида, и они разные нарочно:
 *
 *   - неверный пароль (401) — форма заново и слово о пароле. Причин отказа не различаем:
 *     и «пароля нет ни у кого», и «такой пароль есть у двоих» (решения 59, 64) выглядят
 *     одинаково, иначе форма рассказывала бы, какие пароли в базе есть;
 *   - базы нет (503) — формы нет вовсе, показывать её нечем: проверить пароль не по чему;
 *   - база закрыта на техобслуживание (403) — форма остаётся на месте, слово о закрытой базе
 *     стоит над ней. Так расходимся с v2, где форма в этом случае пропадала: из закрытой базы
 *     тогда не мог войти никто, включая того, у кого есть право её открыть, — а открыть её
 *     можно только со страницы, куда пускают вошедшего. Войти при закрытой базе может лишь
 *     держатель права «Техобслуживание»; остальным — отказ, как в v2
 *     (lib/classSecurityManager.php, restrict_access).
 *
 * Выход — отдельный адрес, а не открытие формы входа, как получалось в v2 (там и вход, и выход
 * делал один файл login.php, потому что он же был DirectoryIndex). Случайно открытая форма
 * теперь не выкидывает вошедшего.
 */
final class LoginController
{
    // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
    private const WRONG_PASSWORD = 'Неверный пароль. Попробуйте войти ещё раз.';
    // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
    private const STALE_FORM = 'Форма устарела. Обновите страницу и попробуйте ещё раз.';
    // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
    private const NO_DATABASE = 'Ошибка при подключении к базе данных.';
    // СЛОВА ЗАКАЗЧИКА (решение 146): слово ниже правит только заказчик, агент его не меняет
    private const CLOSED = 'База данных закрыта на техническое обслуживание.';

    public function __construct(
        private readonly Config $config,
        private readonly View $view,
        private readonly SqlLog $sqlLog,
    ) {
    }

    /**
     * GET /login — форма входа.
     */
    public function form(): void
    {
        $this->show(null, 200);
    }

    /**
     * POST /login — вход.
     */
    public function login(): void
    {
        sleep($this->delay());

        if (!Csrf::check($_POST['_csrf'] ?? null)) {
            $this->show(self::STALE_FORM, 400);

            return;
        }

        $password = $_POST['password'] ?? '';

        try {
            $this->enter(is_string($password) ? $password : '');
        } catch (PDOException | RuntimeException $e) {
            // База отвалилась посреди входа. Человеку — то же слово, что и на форме без базы;
            // страницу 500 здесь показывать нечего, а подробности уходят в журнал сервера.
            $this->show(null, 503, true);
        }
    }

    /**
     * GET|POST /logout — выход.
     *
     * Стирается только опознание: строка журнала остаётся, и по ней видно, что человек входил.
     * Номер сессии при выходе меняется, как и при входе, — иначе старый номер, оставшийся
     * в чужом браузере, годился бы для следующего входа (Identity::forget).
     */
    public function logout(): void
    {
        Identity::forget();

        header('Location: ' . url('/login'), true, 303);
    }

    /**
     * Проверить пароль и войти. Отказ рисует форму заново и возвращается.
     *
     * @throws PDOException    база недоступна
     * @throws RuntimeException настройки соединения неполны
     */
    private function enter(string $password): void
    {
        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $users = new UserRepository($pdo, $this->secret(), $this->cost());

        $found = $users->byPassword($password);

        if ($found === []) {
            $this->show(self::WRONG_PASSWORD, 401);

            return;
        }

        // Пароль подошёл сразу к нескольким строкам: кто именно вошёл — неизвестно, а отметка
        // редактора дня обязана называть человека верно, поэтому угадывать здесь нельзя
        // (решение 59). Вход не состоялся, и отказ тот же, что и при неверном пароле: причина
        // не называется, иначе форма рассказывала бы, какие пароли в базе есть.
        if (count($found) > 1) {
            $this->show(self::WRONG_PASSWORD, 401);

            return;
        }

        $user = $found[0];

        // Право спрашивается из базы, а не из сессии (решение 67): отобранное право перестаёт
        // работать сразу. Здесь оно нужно, чтобы закрытая база не пускала никого, кроме того,
        // кто может её открыть.
        if ((new MetaRepository($pdo))->maintenance() && !$user->can(Rights::SERVICE)) {
            $this->show(null, 403);

            return;
        }

        if (!$users->refresh($user, $password)) {
            // Ключ поиска занят другим человеком: такой пароль есть у двоих, и одно поле на форме
            // не может сказать, кто из них пришёл. Отказ тот же, что и при неверном пароле.
            $this->show(self::WRONG_PASSWORD, 401);

            return;
        }

        $identity = Identity::put($user->surname(), $user->name(), $user->group());
        $users->logLogin($user, DevGateway::clientIp(), self::browser(), $identity->hash());

        header('Location: ' . $this->sumUrl($pdo, $user), true, 303);
    }

    /**
     * Показать форму входа.
     *
     * Соединение здесь открывается второй раз, но только на пути отказа — а он и так стоит
     * двух секунд задержки. Зато чтение переключателя техобслуживания собирается в одном месте,
     * а не в каждой ветке входа. Отметки от подделки в этих данных нет: её кладёт точка входа
     * в общие значения вида — одна на всё приложение (решение 82).
     */
    private function show(?string $error, int $status, bool $noDatabase = false): void
    {
        $notice = null;
        $problem = $noDatabase ? self::NO_DATABASE : null;

        if (!$noDatabase) {
            try {
                $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);

                if ((new MetaRepository($pdo))->maintenance()) {
                    $notice = self::CLOSED;
                }
            } catch (PDOException | RuntimeException $e) {
                $problem = self::NO_DATABASE;
            }
        }

        $this->view->render('login/form.php', [
            'title' => $this->title(),
            'error' => $error,
            'notice' => $notice,
            'problem' => $problem,
        ], $status);
    }

    /**
     * Куда идти после входа: экран суммы своей группы (v2 вёл туда же).
     *
     * Если группы с таким названием в базе нет — на главную: она сама переведёт человека
     * на экран его группы. Выдумывать адрес из названия группы нельзя: в адресе стоит латиница,
     * и название инструмента по-русски в него не подставляется.
     */
    private function sumUrl(PDO $pdo, User $user): string
    {
        $group = (new GroupRepository($pdo))->byRussian($user->group());

        if ($group === null) {
            return url('/');
        }

        return url('/sum/' . rawurlencode((string) $group['Instrument']));
    }

    private function title(): string
    {
        return (string) $this->config->get('app.name', 'Система учёта занятости музыкантов');
    }

    private function secret(): string
    {
        return (string) $this->config->get('auth.lookup_secret', '');
    }

    private function cost(): int
    {
        return (int) $this->config->get('auth.password_cost', 10);
    }

    private function delay(): int
    {
        return max(0, (int) $this->config->get('auth.delay_seconds', 2));
    }

    private static function browser(): string
    {
        $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

        return is_string($agent) ? $agent : '';
    }
}
