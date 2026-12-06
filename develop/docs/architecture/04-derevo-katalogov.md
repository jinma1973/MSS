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
      day.js                 (дальше) инлайн из edit_day.php v2, только ASCII
    src/
      .htaccess              прямой доступ закрыт
      Http/Controller/       тонкие контроллеры: HealthController, TestsController, DayController (экран дня),
                             SumController (сумма за период: три вида), StatsController (экран
                             статистики: уровень, столбцы, клетки, итоги)
      Http/Middleware/       DevGateway — шлюз разработки
      Infrastructure/Database/  Connection — PDO; SqlLog — счётчик запросов (текст и время),
                             TimedPdo и TimedStatement — то же соединение с секундомером (§16);
                             PointsSql — формула в SQL;
                             DayRepository — день на просмотр и на правку, календарь месяца;
                             PeriodRepository — сумма за период; StatsRepository — матрица
                             статистики; GroupRepository, MetaRepository, SettingsRepository —
                             группы, границы учёта и настройки
      Support/View/          View.php, helpers.php (e(), url(), asset()), Format.php (числа на экране:
                             минуты, баллы, рубли, часы, миллисекунды подвала)
      Support/Date/          DateText — "это дата?" одним правилом для периода и для дня
      Support/Router/        Router.php, RouteMatch.php
      Support/Config/        Config.php — значения из файлов; Settings.php — настройки-правила:
                             значение из базы, умолчание из config.php, проверка границ (§16)
      Support/Session/       Session.php
      Support/Security/      Csrf.php
      Application/  (дальше) сценарии
      Domain/Points/         PointsFormula — формула баллов, чистая функция
      Domain/Day/            MonthGrid — клетки месяца; DayState — состояние дня: одно правило
                             сразу для экрана дня и для клетки календаря; CalendarNames — названия
                             месяцев и дней недели
      Domain/Sum/            PeriodRange — период из адреса и подстановки; PointsColor — цвет по
                             числу баллов; PointsDiagram — геометрия картинки
      Domain/Statistics/     StatsBlocks — нарезка столбцов на блоки и частичные итоги;
                             StatsCell — цвет клетки и фиолетовая пометка «не работал»
    views/
      .htaccess              прямой доступ закрыт
      layout.php             каркас страницы: меню, подвал, показ запросов (§16)
      health.php  tests.php
      day/                   экран дня: show.php (день), calendar.php (месяц)
      sum/                   экран суммы: show.php (таблица, дни и часы, слова), diagram.php (картинка)
      statistics/            экран статистики: show.php (блоки столбцов, клетки, итоги)
      errors/  gateway/
      (дальше) corrections/  history/  settings/
    tests/
      .htaccess              прямой доступ к tests/ закрыт
      Checks/                случаи: PointsChecks (формула и согласие PHP↔SQL),
                             DayChecks (день из базы), PeriodChecks, StatsChecks,
                             GroupChecks, MetaChecks, SettingsChecks, CalendarChecks
                             (сетка месяца, состояние дня, календарь в базе),
                             DayScreenChecks (экран дня: строки таблицы, календарь, разметка),
                             SumScreenChecks (сумма за период: период в адресе, цвет, диаграмма,
                             вид, что напечатано, разметка, тот же экран на копии),
                             StatisticsChecks и StatisticsChecks_Helpers (экран статистики: уровень
                             из адреса, блоки и частичные итоги, клетки, разметка),
                             SqlLogChecks (подвал: выключатели, счёт, разметка, соединение)
      Support/               CheckRunner — прогон без зависимостей
      run.php                консольный прогон (CLI PHP по SSH)
      progon.sh              тот же прогон целиком (PHPStan и случаи) короткой командой
    docs/                    эта записка
      00-nachalo-raboty.md   точка входа: что читать, правила, команды, где мы сейчас
      architecture.md        оглавление разделов 1–17
      sql-layer.md           оглавление разделов слоя 1–13
      architecture/  sql-layer/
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
4. Открыть `https://orchestra.host.ru/develop/`: шлюз спросит пароль, затем покажет диагностику —
   версию PHP, найденный каталог настроек, соединение с БД и число строк в ключевых таблицах.
