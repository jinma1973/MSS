[← Оглавление](../architecture.md)

## 4. Дерево каталогов

```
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
    assets/
      main.css               перенесён из v2; статический CSS, @charset "utf-8"
      app.js                 отсчёт сессии, только ASCII
      day.js                 (дальше) инлайн из edit_day.php v2, только ASCII
    src/
      Http/Controller/       тонкие контроллеры
      Http/Middleware/       DevGateway
      Infrastructure/Database/  Connection — PDO через сокет; PointsSql — та же формула в SQL
      Support/{View,Router,Config,Session,Security}
      Application/  (дальше)
      Domain/Points/         PointsFormula — формула баллов, чистая функция
    views/
      layout.php  health.php
      errors/  gateway/
      (дальше) day/  summary/  calendar/  statistics/  settings/
    tests/
      Checks/                таблицы случаев: формула, целый день
      Support/               CheckRunner — прогон без зависимостей
      run.php                консольный прогон (CLI PHP по SSH)
      .htaccess              прямой доступ к tests/ закрыт
    docs/
      architecture.md        этот файл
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

`develop/docs/` на сервер не выгружается никогда: существующий статический файл nginx отдаёт мимо
Apache, и `.htaccess` его не прикроет (§10).

### Порядок выкладки каркаса

1. Создать на сервере каталог `.../zenon.migration/orchestra.host.ru/config/` — рядом с `www/`,
   не внутри него — и выгрузить туда `config.php` и `local.php`.
2. В `local.php` вписать пароль БД и свой пароль шлюза. Пока пароль шлюза пуст, раздел закрыт
   и объясняет, что делать.
3. Выгрузить `develop/` в `www/develop/` (без `docs/`).
4. Открыть `https://orchestra.host.ru/develop/`: шлюз спросит пароль, затем покажет диагностику —
   версию PHP, найденный каталог настроек, соединение с БД и число строк в ключевых таблицах.
```
