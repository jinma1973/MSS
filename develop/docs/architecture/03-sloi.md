[← Оглавление](../architecture.md)

## 3. Слои и правило зависимостей

Разрешено только «вниз»:

```
Http/            контроллеры, роутер, middleware (шлюз, авторизация, CSRF)
  ↓
Application/     сценарии: SaveWorkDay, Authenticate, BuildSummary, BuildStatistics
  ↓
Domain/          сущности и правила: Musician, WorkDay, WorkRecord, PointsFormula, Period
  ↑ (интерфейсы репозиториев объявлены в Domain)
Infrastructure/  PDO-репозитории, сессии, конфиг, журнал
  ↓
View/            шаблоны на чистом PHP
```

Законы, которые проверяются на ревью:

1. **Domain не знает** ни про SQL, ни про HTTP, ни про HTML. `PointsFormula` — чистая функция над массивами.
2. **SQL только в Infrastructure.** Ни одного SQL-запроса выше.
3. **HTML только в View.** Ни одного `echo '<td'` вне шаблонов.
4. **Контроллер ≤ 30 строк**: собрать вход → вызвать сценарий → отдать данные в шаблон.
5. **Экранирование по умолчанию**: любой вывод — через `e()`; сырой вывод — только явным `raw()` с обоснованием.

Пространство имён: `App\` → `src/`. Автозагрузка PSR-4 своя — `autoload.php`, без Composer.
