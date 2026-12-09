<?php
declare(strict_types=1);

namespace App\Support\Router;

/**
 * Маршрутизатор: путь — ресурс, query — состояние представления.
 *
 * Шаблон описывается сегментами:
 *   /day/{group}/{date}
 *   /day/{group}/{date:[0-9]{4}-[0-9]{2}-[0-9]{2}}
 *
 * Базовый путь отрезается от запроса, поэтому один и тот же код работает
 * и в /develop/, и в корне сайта. Первое совпадение выигрывает.
 *
 * У маршрута может быть право (§5). Роутер его только носит и отдаёт вместе с совпадением:
 * кто вошёл и что ему можно — вопрос не сюда, а к проверке прав, которая идёт за роутингом.
 * Поэтому право здесь слово, а не класс: роутеру незачем знать про права ничего, кроме названия.
 */
final class Router
{
    /**
     * @var list<array{method: string, regex: string, handler: callable, right: string|null}>
     */
    private array $routes = [];

    public function __construct(private readonly string $basePath = '')
    {
    }

    /**
     * @param string|null $right право маршрута (`Rights::VIEW` и прочие) или null, если права нет
     */
    public function get(string $pattern, callable $handler, ?string $right = null): void
    {
        $this->add('GET', $pattern, $handler, $right);
    }

    /**
     * @param string|null $right право маршрута (`Rights::VIEW` и прочие) или null, если права нет
     */
    public function post(string $pattern, callable $handler, ?string $right = null): void
    {
        $this->add('POST', $pattern, $handler, $right);
    }

    /**
     * @param string|null $right право маршрута (`Rights::VIEW` и прочие) или null, если права нет
     */
    public function add(string $method, string $pattern, callable $handler, ?string $right = null): void
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => self::compile($pattern),
            'handler' => $handler,
            'right' => $right,
        ];
    }

    public function match(string $method, string $path): ?RouteMatch
    {
        $method = strtoupper($method);
        if ($method === 'HEAD') {
            $method = 'GET';
        }

        $path = $this->stripBase($path);

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }

            $params = [];
            foreach ($matches as $name => $value) {
                if (is_string($name)) {
                    $params[$name] = $value;
                }
            }

            return new RouteMatch($route['handler'], $params, $route['right']);
        }

        return null;
    }

    private function stripBase(string $path): string
    {
        if ($path === '') {
            return '/';
        }
        if ($this->basePath === '') {
            return $path;
        }
        if ($path === $this->basePath) {
            return '/';
        }
        if (str_starts_with($path, $this->basePath . '/')) {
            $path = substr($path, strlen($this->basePath));
        }

        return $path === '' ? '/' : $path;
    }

    private static function compile(string $pattern): string
    {
        $segments = array_values(array_filter(
            explode('/', trim($pattern, '/')),
            static fn (string $segment): bool => $segment !== ''
        ));

        if ($segments === []) {
            return '#^/$#u';
        }

        $regex = '';
        foreach ($segments as $segment) {
            $regex .= '/';
            if (preg_match('/^\{([A-Za-z_][A-Za-z0-9_]*)(?::(.+))?\}$/u', $segment, $m) === 1) {
                $regex .= '(?P<' . $m[1] . '>' . ($m[2] ?? '[^/]+') . ')';
            } else {
                $regex .= preg_quote($segment, '#');
            }
        }

        return '#^' . $regex . '/?$#u';
    }
}
