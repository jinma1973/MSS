<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\User;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\SqlLog;
use App\Support\Config\Config;
use App\Support\View\View;

/**
 * Главная страница: переход на свой учёт (architecture.md §5).
 *
 * У главной нет своей разметки, и это нарочно. До этого захода на главной жила диагностика каркаса
 * вместе со списком групп — временное место, которое было нужно, пока настоящих экранов не было
 * (§5). Теперь экраны есть, и главная делает то, за чем на неё приходят: открывает учёт своей
 * группы. Диагностика никуда не делась — она переехала на свой адрес, `/_health` (§16): у неё своё
 * дело и свой читатель.
 *
 * Адрес у главной названный, а не «что-нибудь показать»: `/` и `/sum/{группа}` — не два экрана,
 * а один и тот же экран за разными дверями. Поэтому главная отвечает перенаправлением (303), и
 * в адресной строке остаётся настоящий адрес учёта: его можно скопировать, отправить товарищу
 * и заложить в закладку.
 *
 * Не вошедшего к главной не подпускает шлюз: право у главной «Просмотр» (сумма своей группы —
 * это просмотр, §13, п. 30), а запрос без прав шлюз отправляет на форму входа. Обещанное
 * «редирект на /sum/{своя группа} или /login» получается само, без второго редиректа здесь.
 */
final class HomeController
{
    public function __construct(
        private readonly Config $config,
        private readonly View $view,
        private readonly SqlLog $sqlLog,
    ) {
    }

    /**
     * GET / — перенаправление на сумму своей группы.
     */
    public function index(): void
    {
        $user = $this->view->shared('user');
        $latin = null;

        if ($user instanceof User) {
            $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
            $group = (new GroupRepository($pdo))->byRussian($user->group());

            $latin = $group === null ? null : $group['Instrument'];
        }

        self::redirect($latin);
    }

    /**
     * Адрес, на который ведёт главная: сумма своей группы, а если группы не видно — форма входа.
     *
     * Латинское имя нужно потому, что адреса носят латиницу, а в сессии лежит русское имя группы
     * (о трёх именах — §13). Группа вошедшего всегда найдётся: `Музанты.Инструмент` смотрит
     * на «Группы» ключом (§9), и без группы карточку музыканта не завести. Но если бы не нашлась —
     * отвечать формой входа честнее, чем пустой страницей: войти заново человеку будет что,
     * а смотреть чужую группу или пустоту — нечего.
     *
     * Функция статическая и чистая: адрес главной — правило, и проверяется оно без базы и без
     * заголовков ответа (§16, «что проверяется»).
     */
    public static function address(?string $latin): string
    {
        return $latin === null ? '/login' : '/sum/' . rawurlencode($latin);
    }

    private static function redirect(?string $latin): void
    {
        header('Location: ' . url(self::address($latin)), true, 303);
    }
}
