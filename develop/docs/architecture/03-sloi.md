[← Оглавление](../architecture.md)

## 3. Слои и правило зависимостей

Разрешено только «вниз»:

```
Http/            контроллеры, роутер, middleware (шлюз, авторизация, CSRF)
  ↓
Application/     (дальше) сценарии: SaveWorkDay, Authenticate, BuildSummary, BuildStatistics
  ↓
Domain/          правила: Points/PointsFormula, Auth/Rights и Auth/User, Day/MonthGrid и Day/DayState,
                 Day/DayInput, Day/DayDraft, Day/DaySave, Day/EditWindow, Day/CalendarNames,
                 Sum/PeriodRange, Sum/PointsColor, Sum/PointsDiagram, Statistics/StatsBlocks,
                 Statistics/StatsCell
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
   **Оговорка (12.12.2026, решение 80):** у экранов правки по букве этого правила не выходит —
   длиннее тридцати строк `action`, `store` и `screenData` у «Музыкантов» и «Групп», `password`
   у «Музыкантов» и `inspect` у диагностики. Действия там по-прежнему короткие, а длинными стали
   разбор формы и сборка данных экрана; заказчик оставил как есть — правило остаётся написанным,
   а оговорка оговоркой, чтобы дальнейший рост было видно.
5. **Экранирование по умолчанию**: любой вывод — через `e()`; сырой вывод — только явным `raw()` с обоснованием.

Пространство имён: `App\` → `src/`. Автозагрузка PSR-4 своя — `autoload.php`, без Composer.
