<?php
declare(strict_types=1);

namespace App\Support\Router;

/**
 * Совпадение маршрута: обработчик и разобранные параметры пути.
 * Обработчик получает параметры одним массивом, а не позиционно.
 */
final class RouteMatch
{
    /**
     * @param array<string, string> $params
     */
    public function __construct(
        public readonly mixed $handler,
        public readonly array $params,
    ) {
    }
}
