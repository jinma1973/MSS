<?php
declare(strict_types=1);

namespace App\Support\Router;

/**
 * Совпадение маршрута: обработчик, разобранные параметры пути и право маршрута.
 * Обработчик получает параметры одним массивом, а не позиционно.
 *
 * Право едет вместе с совпадением, а не лежит отдельным списком: маршрут и его право называются
 * в одном месте (`index.php`), и разойтись им негде. Право — слово из §5, а не класс: роутеру
 * незачем знать про права что-либо, кроме названия, а проверяет его тот, кто идёт за роутингом.
 */
final class RouteMatch
{
    /**
     * @param array<string, string> $params разобранные параметры пути
     * @param string|null           $right  право маршрута (`Rights::VIEW` и прочие) или null, если права нет
     */
    public function __construct(
        public readonly mixed $handler,
        public readonly array $params,
        public readonly ?string $right = null,
    ) {
    }
}
