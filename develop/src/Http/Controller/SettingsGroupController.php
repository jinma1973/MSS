<?php
declare(strict_types=1);

namespace App\Http\Controller;

use App\Domain\Auth\Rights;
use App\Domain\Auth\User;
use App\Domain\Group\GroupNorm;
use App\Infrastructure\Database\Connection;
use App\Infrastructure\Database\GroupRepository;
use App\Infrastructure\Database\SqlLog;
use App\Support\Config\Config;
use App\Support\Security\Csrf;
use App\Support\Session\Flash;
use App\Support\View\Format;
use App\Support\View\View;
use PDOException;

/**
 * Экран «Группа»: /settings/group — норма оплаты своей группы (architecture.md §5 и §16).
 *
 * Экран новый: в v2 норму оплаты группы никто не правил ни одним экраном — её меняли прямо
 * в базе руками (§13, п. 69). Здесь у неё есть место, и место это — у администратора группы:
 * норма — деньги группы, а не устройство системы, поэтому право здесь «Администрирование»,
 * то же, что у музыкантов, и то же «своё»: администратор альтов в виолончелях никто.
 *
 * Группы в адресе нет вовсе, и это главное правило экрана: она берётся у вошедшего
 * (`User::group()`), а не из запроса. Подставить чужую нечем — ни адресом, ни полем формы, —
 * поэтому «правлю свою группу» здесь не проверка, а устройство (§16).
 *
 * Что экран делает и чего не делает:
 *
 *   - **правит норму оплаты** — одну колонку `Группы.НормаОплаты` и ничего больше
 *     (`GroupRepository::saveNorm`). Пустое поле значит «нормы нет» и записывается как `NULL`,
 *     а не нулём: это разные вещи (§9, решение 81);
 *   - **показывает три имени группы — только для сведения.** Русское имя, латиница и «Ирм»
 *     правятся на экране «Группы», и правит их «Техобслуживание»: переименование группы уносит
 *     за собой её записи, и это не дело администратора группы (§16, решение 76);
 *   - **не выдаёт прав** и не трогает музыкантов: и то и другое живёт на экране «Музыканты».
 *
 * Чего экран не объясняет молчанием, так это того, **какие дни норма меняет**: норма группы
 * подставляется только тем дням, у которых своей нормы нет (§4). Уже записанный день со своей
 * нормой так и остаётся со своей, и смена нормы группы его не пересчитывает. Об этом сказано
 * и на экране, и в слове после сохранения: иначе первое же изменение нормы выглядело бы
 * как «данные не пересчитались».
 *
 * Ответ на действие — перенаправление на тот же экран (Post/Redirect/Get, как у музыкантов
 * и групп): обновление страницы не должно повторять запись. Слово о сделанном уезжает
 * одноразовым словом сессии.
 *
 * Разметки здесь нет — она в `views/settings/group.php`, и собирает её `screenData`: функция
 * нарочно чистая (ни соединения, ни настроек внутри), чтобы разметку можно было проверить
 * без базы (tests/Checks/GroupNormChecks). Правил в этом файле тоже нет: разбор поля — в
 * `GroupNorm`, запись — в `GroupRepository`; контроллер только зовёт и говорит словами.
 */
final class SettingsGroupController
{
    /** Форма пришла не с этой страницы или устарела: разбирать её нельзя (§10). */
    private const STALE_FORM = 'Форма устарела: страница открывалась заново, действие не выполнено. Повторите его.';

    /** Действие не названо или названо незнакомым словом. */
    private const NO_ACTION = 'Ничего не сделано: непонятное действие.';

    /** В поле нормы не число: ставка за час — это число рублей. */
    private const NOT_A_NUMBER = 'Не сохранено: норма оплаты — число рублей за час, например 450 или 450,50.';

    /**
     * Число в поле есть, но нормой быть не может: ноль или слишком много.
     *
     * Слово говорит и то, как поступить вместо нуля: пустое поле. Молчаливая замена нуля
     * на «нормы нет» была бы хуже ошибки — человек не узнал бы, что его ввод понят иначе.
     */
    private const OUT_OF_RANGE = 'Не сохранено: норма оплаты — больше нуля и не больше ' . GroupNorm::MAX
        . ' рублей за час. Чтобы у группы не было нормы, оставьте поле пустым.';

    /** Группы, которую назвали, в базе уже нет: её переименовали или убрали — страница устарела. */
    private const GONE = 'Ничего не сделано: такой группы уже нет. Обновите страницу.';

    private const REFUSED = 'Не записано: база отказала. Подробность записана в журнал сервера.';

    public function __construct(
        private readonly Config $config,
        private readonly View $view,
        private readonly SqlLog $sqlLog,
    ) {
    }

    /**
     * Экран: GET /settings/group.
     */
    public function index(): void
    {
        $this->screen();
    }

    /**
     * Действие: POST /settings/group. Адрес один, действие одно — сохранить норму; имя кнопки
     * всё равно читается, как у соседних экранов: у формы должно быть названо то, что она делает,
     * а не угадано по адресу (§5).
     */
    public function action(): void
    {
        $user = $this->viewer();

        if ($user === null || !$user->can(Rights::ADMIN)) {
            $this->forbidden();

            return;
        }

        if (!Csrf::check($_POST['_csrf'] ?? null)) {
            // Запрос, который не признан своим, разбирать нельзя: ни одного значения из него
            // в форме не остаётся — ровно как у музыкантов, у групп и у сохранения дня.
            $this->screen([self::STALE_FORM], 400);

            return;
        }

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $groups = new GroupRepository($pdo);

        try {
            $word = match ((string) ($_POST['action'] ?? '')) {
                'save' => $this->store($groups, $user->group()),
                default => self::NO_ACTION,
            };
        } catch (PDOException $e) {
            // Наружу — слово, в журнал — подробность: пути и имена таблиц человеку не показываем.
            error_log(sprintf('[suzm] запись нормы группы: %s %s', $e->getCode(), $e->getMessage()));

            $word = self::REFUSED;
        }

        Flash::put($word);
        self::redirect('/settings/group');
    }

    /**
     * Данные экрана — то, что получает шаблон, и то, чем проверяется разметка.
     *
     * Функция чистая нарочно: ни соединения, ни настроек внутри, всё приходит аргументами. Иначе
     * разметку нельзя было бы проверить ни на выдуманной группе, ни без базы, а разметка здесь
     * решает не меньше запроса: именно она говорит человеку, что пустое поле — это «нормы нет»,
     * а не ноль, и что уже записанные дни смена нормы не пересчитывает.
     *
     * `norm` — норма для поля ввода (точкой, как её принимает браузер), `group['НормаОплаты']` —
     * норма для чтения (запятой и со знаком рубля, через Format::rate). Это одно и то же число
     * в двух видах, и оба нужны: поле правят, а строку о норме читают.
     *
     * `canRename` — есть ли у смотрящего «Техобслуживание»: от этого зависит, ссылкой или словами
     * ему сказано про имена группы. Право спрашивается у того же User, которым распорядился шлюз:
     * второго разбора прав в разметке не заводится.
     *
     * @param array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null} $group
     * @param list<string> $errors
     *
     * @return array{title: string, group: array{Инструмент: string, Instrument: string, Ирм: string, НормаОплаты: float|null}, norm: string, flash: string|null, errors: list<string>, canRename: bool}
     */
    public static function screenData(
        array $group,
        ?string $flash,
        array $errors,
        bool $canRename,
    ): array {
        return [
            'title' => 'Группа «' . $group['Инструмент'] . '»',
            'group' => $group,
            'norm' => GroupNorm::machine($group['НормаОплаты']),
            'flash' => $flash,
            'errors' => $errors,
            'canRename' => $canRename,
        ];
    }

    /**
     * Сохранить норму оплаты своей группы.
     *
     * Разбор поля — не здесь, а в `GroupNorm`: правило одно на форму и на случай в прогоне,
     * и второй его копии в контроллере не будет. Здесь только слова о том, что из этого вышло.
     */
    private function store(GroupRepository $groups, string $group): string
    {
        $text = trim((string) ($_POST['norm'] ?? ''));
        $norm = null;

        if (!GroupNorm::isEmpty($text)) {
            $number = GroupNorm::number($text);

            if ($number === null) {
                return self::NOT_A_NUMBER;
            }

            if (!GroupNorm::allowed($number)) {
                return self::OUT_OF_RANGE;
            }

            $norm = $number;
        }

        if (!$groups->saveNorm($group, $norm)) {
            return self::GONE;
        }

        if ($norm === null) {
            return 'Норма оплаты группы «' . $group . '» снята: у группы её больше нет. Дни, у которых'
                . ' есть своя норма, это не меняет — их считает она.';
        }

        return 'Норма оплаты группы «' . $group . '» — ' . Format::rate($norm) . ' ₽/час. Так считаются'
            . ' дни без своей нормы; уже записанные дни со своей нормой она не пересчитывает.';
    }

    /**
     * Экран целиком: своя группа, её норма и слово о прошлом действии.
     *
     * Группы вошедшего может не оказаться в базе: её переименовали или убрали, пока страница была
     * открыта. Тогда показать нечего, и ответ — 404, как у дня и суммы: страница, которая «есть»,
     * но ничего не значит, хуже честного «не найдено».
     *
     * @param list<string> $errors
     */
    private function screen(array $errors = [], int $status = 200): void
    {
        $user = $this->viewer();

        if ($user === null) {
            $this->forbidden();

            return;
        }

        $pdo = Connection::create((array) $this->config->get('db', []), $this->sqlLog);
        $group = (new GroupRepository($pdo))->byRussian($user->group());

        if ($group === null) {
            $this->view->render('errors/404.php', [
                'title' => 'Группа не найдена',
                'path' => '/settings/group',
            ], 404);

            return;
        }

        $this->view->render('settings/group.php', self::screenData(
            $group,
            Flash::take(),
            $errors,
            $user->can(Rights::SERVICE),
        ) + ['csrf' => Csrf::token()], $status);
    }

    /**
     * Кто смотрит страницу, или `null`, если вход не спрашивали.
     *
     * Пусто бывает только там, где контроллер звали без шлюза (прогон, выдуманные случаи): у самого
     * экрана право «Администрирование» стоит маршрутом, и без вошедшего сюда не попадают. Группа
     * берётся отсюда же — из вошедшего, а не из запроса, и это и есть правило «только своя группа».
     */
    private function viewer(): ?User
    {
        $user = $this->view->shared('user');

        return $user instanceof User ? $user : null;
    }

    /**
     * Отказ словами v2 — тот же шаблон, что у шлюза: второй такой страницы в приложении не заводится.
     */
    private function forbidden(): void
    {
        $this->view->render('errors/403.php', [
            'title' => 'Доступ запрещён',
            'user' => $this->view->shared('user'),
        ], 403);
    }

    /**
     * Ответ на действие — перенаправление (303): кнопка «обновить» не повторяет запись.
     */
    private static function redirect(string $address): void
    {
        header('Location: ' . url($address), true, 303);
    }
}
