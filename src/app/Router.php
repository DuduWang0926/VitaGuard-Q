<?php
declare(strict_types=1);

final class Router
{
    private array $routes = [];

    public function add(string $method, string $path, callable $handler): void
    {
        $this->routes[$path][$method] = $handler;
    }

    public function dispatch(string $method, string $path): array
    {
        $handlers = $this->routes[$path] ?? [];
        if (!$handlers) {
            return [404, ['error' => 'not_found']];
        }
        if (isset($handlers['GET'])) {
            $handlers['HEAD'] ??= $handlers['GET'];
        }
        if (!isset($handlers[$method])) {
            header('Allow: ' . implode(', ', array_keys($handlers)));
            return [405, ['error' => 'method_not_allowed']];
        }
        return $handlers[$method]();
    }
}
