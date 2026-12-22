[← Оглавление](../architecture.md)

## 4. Дерево каталогов

Два места, и их не надо путать: рабочая копия на устройстве и раскладка на сервере.

**Рабочая копия (устройство):**

```
СУЗМ/
  config/                    общие настройки и реквизиты
    config.php
    local.php
  develop/                   каркас
    .htaccess                DirectoryIndex, перезапись, запрет листинга
    index.php                единственная точка входа
    autoload.php             PSR-4 без Composer
    phpstan.neon             статический анализ: уровень, пути, автозагрузка
    robots.txt               закрывает служебный раздел от индексации
    assets/
      main.css               перенесён из v2; статический CSS, @charset "utf-8"
      app.js                 отсчёт сессии, только ASCII
      day-edit.js            форма правки дня: слова времени из разметки, клетка с галочкой
                             и нижняя строка, правила времени (инлайн из edit_day.php v2),
                             только ASCII
    src/
      .htaccess              прямой доступ закрыт
      Http/Controller/       тонкие контроллеры: HomeController (главная: переход на учёт своей группы),
                             HealthController (диагностика `/_health`), TestsController, DayController (экран дня),
                             SumController (сумма за период: три вида), StatsController (экран
                             статистики: уровень, столбцы, клетки, итоги), LoginController (вход
                             и выход), SettingsUsersController («Музыканты группы»: список, карточка человека
                             и норма оплаты внизу — решение 110),
                             SettingsGroupsController («Группы»),
                             SettingsMaintenanceController («Техобслуживание»: переключатель базы),
                             SettingsParamsController («Параметры»: настройки-правила)
      Http/Middleware/       DevGateway — шлюз разработки; AuthGate — право маршрута и охват
                             группы (§5, решение 67)
      Infrastructure/Database/  Connection — PDO; SqlLog — счётчик запросов (текст и время),
                             TimedPdo и TimedStatement — то же соединение с секундомером (§16);
                             PointsSql — формула в SQL;
                             DayRepository — день на просмотр и на правку, календарь месяца;
                             DayWriter — запись дня; PeriodRepository — сумма за период;
                             StatsRepository — матрица статистики; GroupRepository — группы: чтение,
                             заведение, три имени и норма отдельным действием (`saveNorm`);
                             MetaRepository и SettingsRepository — границы учёта и настройки;
                             MusicianRepository — музыканты группы и статусы;
                             UserRepository — строка входа: пароль, ключ поиска, права, журнал
      Support/View/          View.php, helpers.php (e(), url(), asset()), Format.php (числа на экране:
                             минуты, баллы со знаком, рубли, часы, миллисекунды подвала);
                             Menu.php — имена экранов: по ним каркас отмечает пункт меню
                             (решение 108)
      Support/Date/          DateText — "это дата?" одним правилом для периода и для дня
      Support/Router/        Router.php, RouteMatch.php
      Support/Config/        Config.php — значения из файлов; Settings.php — настройки-правила:
                             значение из базы, умолчание из config.php, проверка границ (§16)
      Support/Session/       Session.php; Identity.php — кто вошёл (фамилия, имя, группа);
                             Flash.php — слово на один показ
      Support/Security/      Csrf.php — отметка от подделки; PasswordHash.php — bcrypt, старый md5
                             и ключ поиска пароля (§10)
      Application/  (дальше) сценарии
      Domain/Auth/           Rights — четыре права и охват групп; User — кто вошёл
      Domain/Points/         PointsFormula — формула баллов, чистая функция
      Domain/Day/            MonthGrid — клетки месяца; DayState — состояние дня: одно правило
                             сразу для экрана дня и для клетки календаря; CalendarNames — названия
                             месяцев и дней недели
      Domain/Group/          GroupNorm — норма оплаты группы: разбор поля, предел, запрет нуля
                             и «нормы нет» как `NULL` (§16, решение 81)
      Domain/Sum/            PeriodRange — период из адреса и подстановки; PointsColor — цвет по
                             числу баллов; PointsDiagram — геометрия картинки
      Domain/Statistics/     StatsBlocks — нарезка столбцов на блоки и частичные итоги;
                             StatsCell — цвет клетки и фиолетовая пометка «не работал»
    views/
      .htaccess              прямой доступ закрыт
      layout.php             каркас страницы: меню, подвал, показ запросов (§16)
      health.php  tests.php
      login/                 form.php — форма входа
      day/                   экран дня: show.php (день), calendar.php (месяц), edit.php (форма правки)
      sum/                   экран суммы: show.php (таблица, дни и часы, слова), diagram.php (картинка)
      statistics/            экран статистики: show.php (блоки столбцов, клетки, итоги)
      settings/              users.php — «Музыканты группы» (норма оплаты внизу, решение 110),
                             card.php — карточка человека (старшие
                             права), groups.php — «Группы»,
                             maintenance.php — «Техобслуживание», params.php — «Параметры»
      errors/                отказ 403, «не найдено» 404, ошибка 500
      gateway/               шлюз разработки: form.php, denied.php, not-configured.php
      (дальше) corrections/  history/
    tests/
      .htaccess              прямой доступ к tests/ закрыт
      Checks/                случаи: MenuChecks (меню каркаса: состав и порядок пунктов, адрес
                             «Статистики», текущий пункт словами, заголовок окна, черта),
                             PointsChecks (формула и согласие PHP↔SQL),
                             DayChecks (день из базы), DayScreenChecks (экран дня: строки таблицы,
                             календарь, разметка), DayEditChecks и DaySaveChecks (форма правки
                             и запись дня), PeriodChecks, SumScreenChecks (сумма за период:
                             период в адресе, цвет, диаграмма, вид, что напечатано, разметка,
                             тот же экран на копии), StatsChecks, StatisticsChecks
                             и StatisticsChecks_Helpers (экран статистики: уровень из адреса,
                             блоки и частичные итоги, клетки, разметка), CalendarChecks (сетка
                             месяца, состояние дня, календарь в базе), GroupChecks, MetaChecks,
                             SettingsChecks, HealthChecks (диагностика: разметка, отказ соединения,
                             реквизиты базы, что ушло со страницы, живая база копии), AuthChecks
                             (вход, права, сессия), UserAdminChecks («Музыканты группы»: разметка
                             списка и раздела нормы — решение 110), GroupAdminChecks («Группы»),
                             GroupNormChecks (норма оплаты группы: правило нормы без базы и запись
                             нормы), MaintenanceChecks
                             («Техобслуживание»: разметка обеих сторон переключателя, запись
                             и возврат состояния), ParamsChecks («Параметры»: разбор значений
                             и решение о записи без базы, разметка трёх групп, набор полей формы
                             против набора настроек в коде, запись и возврат умолчания),
                             SqlLogChecks (подвал: выключатели, счёт, разметка, соединение)
      Support/               CheckRunner — прогон без зависимостей
      run.php                консольный прогон (CLI PHP по SSH)
      progon.sh              тот же прогон целиком (PHPStan и случаи) короткой командой
    tools/                   password.php — выдача пароля из консоли (остаётся пока, заказчик
                             12.12.2026, решение 79, §15);
                             schema.php и schema.sh — чтение схемы базы
    docs/                    эта записка
      00-nachalo-raboty.md   точка входа: что читать, правила, команды, где мы сейчас
      architecture.md        оглавление разделов 1–17
      sql-layer.md           оглавление разделов слоя 1–13
      architecture/  sql-layer/
      sverka/                (решение 98) пары HTML, отданного старой и новой версией,
                             по одному экрану: <экран>-v2.html и <экран>-v3.html — вход для сверки
                             вида (§13); на сервер не выгружается вместе с docs/
  <старая система>           файлы v2 в корне рабочей копии
```

**Раскладка на сервере:**

```
.../zenon.migration/orchestra.host.ru/
  config/                    ВНЕ веб-корня — сюда local.php с реквизитами
    config.php
    local.php
  tools/                     PHPStan одним файлом — тоже ВНЕ веб-корня
  www/                       веб-корень (DOCUMENT_ROOT)
    develop/                 каркас целиком, кроме docs/
    ...                      старая система, пока идёт сверка
```

`develop/docs/` в веб-корень не выгружается никогда: статический файл nginx отдаёт мимо Apache,
и `.htaccess` его не прикроет (§10). Если записка понадобится на сервере, её место — рядом
с `config/`, вне корня.

### Порядок выкладки каркаса

1. Создать на сервере каталог `.../zenon.migration/orchestra.host.ru/config/` — рядом с `www/`,
   не внутри него — и выгрузить туда `config.php` и `local.php`.
2. В `local.php` вписать пароль БД и свой пароль шлюза. Пока пароль шлюза пуст, раздел закрыт
   и объясняет, что делать.
3. Выгрузить `develop/` в `www/develop/` (без `docs/`).
4. Открыть `https://orchestra.host.ru/develop/`: шлюз спросит пароль, затем главная переведёт
   на учёт своей группы (`/sum/{своя группа}`), а если своей группы не видно — на форму входа.
   Диагностика каркаса — на своём адресе `/_health` (право «Техобслуживание»): версия PHP,
   найденный каталог настроек, соединение с БД и число строк в ключевых таблицах.
