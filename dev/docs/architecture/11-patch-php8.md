[← Оглавление](../architecture.md)

## 11. Патч старого кода под PHP 8.x (применён до переключения)

Правки внесены в живой код, чтобы сайт пережил смену версии:

| Файл | Правка |
|---|---|
| `lib.php` | `mysqli_report(MYSQLI_REPORT_OFF)`; `error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE)`; `display_errors=Off`; `log_errors=On` |
| `lib/classSecurityManager.php` | `utf8_encode($p)` → `mb_convert_encoding($p, 'UTF-8', 'ISO-8859-1')` |
| 16 страниц в корне | убран `ini_set('display_errors','On')`, перебивавший настройку из `lib.php` |

Причина первой правки: с PHP 8.1 `mysqli` по умолчанию бросает исключения, а старый код ждёт кодов
ошибок и проверяет `->error`. Без неё `DatabaseQueryException` не срабатывает никогда, а
`catch (DatabaseException)` перестаёт ловить — вместо сообщения об ошибке получается фатальная ошибка.

Проверено поиском по всем 45 файлам: `mysql_*`, `each()`, `create_function()`, `split()`, `ereg*`,
`__autoload`, `money_format`, `session_register`, `strftime`, `get_class()` без аргумента,
`(unset)`-приведение, `magic_quotes`, `utf8_decode`, `E_STRICT`, `assert()` со строкой, `mysqli_ping`,
`implode()` с обратным порядком, `$s{0}`, `/e` в `preg_replace` — отсутствуют.

Молчаливые изменения поведения: `"ОК" == 0` теперь `false` (было `true`); `htmlspecialchars` экранирует
кавычки по умолчанию (комментарий дня на просмотре станет корректнее).
