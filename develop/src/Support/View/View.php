<?php
declare(strict_types=1);

namespace App\Support\View;

use RuntimeException;

/**
 * Шаблоны — чистый PHP, без движка и без компиляции.
 * Шаблон рендерится в строку, затем подставляется в layout.
 * Экранирование выполняется в шаблоне через e().
 */
final class View
{
    /**
     * @param array<string, mixed> $globals общие данные для всех шаблонов
     */
    public function __construct(
        private readonly string $viewsDir,
        private readonly string $layout = 'layout.php',
        private readonly array $globals = [],
    ) {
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
