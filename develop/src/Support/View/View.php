<?php
declare(strict_types=1);

namespace App\Support\View;

use RuntimeException;

/**
 * Шаблоны — чистый PHP, без движка и без компиляции.
 * Шаблон рендерится в строку, затем подставляется в layout.
 * Экранирование выполняется в шаблоне через e().
 *
 * Часть общих значений известна только по ходу запроса — например, кто вошёл: это решает проверка
 * прав, а вид собирается раньше неё. Поэтому общие значения можно дополнить (`share`) и прочитать
 * (`shared`): раскладка берёт их как обычные переменные, а контроллер — тем же вызовом.
 */
final class View
{
    /**
     * @param array<string, mixed> $globals общие данные для всех шаблонов
     */
    public function __construct(
        private readonly string $viewsDir,
        private readonly string $layout = 'layout.php',
        private array $globals = [],
    ) {
    }

    /**
     * Дополнить общие значения: их получат и шаблон страницы, и раскладка.
     */
    public function share(string $key, mixed $value): void
    {
        $this->globals[$key] = $value;
    }

    /**
     * Общее значение по имени или `$default`, если такого не клали.
     */
    public function shared(string $key, mixed $default = null): mixed
    {
        return $this->globals[$key] ?? $default;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], int $status = 200): void
    {
        $content = $this->renderPartial($template, $data);

        http_response_code($status);

        $this->layout(
            array_merge($this->globals, $data, ['content' => $content])
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public function renderPartial(string $template, array $data = []): string
    {
        $file = $this->viewsDir . '/' . ltrim($template, '/');
        if (!is_file($file)) {
            throw new RuntimeException('Шаблон не найден: ' . $template);
        }

        return $this->capture($file, array_merge($this->globals, $data));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function layout(array $data): void
    {
        $file = $this->viewsDir . '/' . $this->layout;
        if (!is_file($file)) {
            throw new RuntimeException('Layout не найден: ' . $this->layout);
        }

        extract($data, EXTR_SKIP);
        require $file;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function capture(string $file, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require $file;

        return (string) ob_get_clean();
    }
}
