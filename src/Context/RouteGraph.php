<?php

declare(strict_types=1);

namespace SiroSoft\McpServer\Context;

/**
 * Builds a route → controller → model dependency graph.
 *
 * @package SiroSoft\McpServer\Context
 */
final class RouteGraph
{
    private string $basePath;

    /** @var array<int, array{method: string, path: string, handler: string, middleware: array<int, string>}> */
    private array $routes = [];

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '\\/');
    }

    /**
     * Parse routes from routes/*.php and extract structured route definitions.
     *
     * Sources, in order:
     *  1. `$router->get/post/…` and `$router->resource(…)` calls (legacy style).
     *  2. `Route::get/post/…` and `Route::resource(…)` facade calls
     *     (Siro\Core\Route, the current style).
     *  3. `#[Route('/path', method: 'GET')]` / `#[RouteAttribute(…)]`
     *     attributes on controller methods (Siro\Core\RouteAttribute).
     *
     * @return array<int, array{method: string, path: string, handler: string, middleware: array<int, string>}>
     */
    public function parse(): array
    {
        $this->routes = [];

        $routeFiles = glob($this->basePath . '/routes/*.php');
        if ($routeFiles !== false) {
            foreach ($routeFiles as $routeFile) {
                $content = file_get_contents($routeFile);
                if ($content !== false) {
                    $this->parseRouteFile($content);
                }
            }
        }

        $this->parseControllerAttributes();

        return $this->routes;
    }

    private function parseRouteFile(string $content): void
    {
        // Parse group prefix
        $groupPrefix = '';
        if (preg_match('/\$router->group\(\s*[\'\"]([^\'\"]+)[\'\"]/', $content, $gm)) {
            $groupPrefix = '/' . trim($gm[1], '/');
        }

        // Parse resource routes: $router->resource('products', Controller::class, [...])
        // and Route::resource('products', Controller::class, [...])
        $resourcePattern = '/(?:\$router->|Route::)resource\(\s*[\'\"]([^\'\"]+)[\'\"]\s*,\s*([^,\s\)]+)[^\)]*\)/';
        preg_match_all($resourcePattern, $content, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $name = $match[1];
            $controller = trim($match[2]);
            $handler = $this->resolveHandlerClass($controller ?: '');

            $this->routes[] = ['method' => 'GET', 'path' => "{$groupPrefix}/{$name}", 'handler' => "{$handler}::index", 'middleware' => []];
            $this->routes[] = ['method' => 'GET', 'path' => "{$groupPrefix}/{$name}/{id}", 'handler' => "{$handler}::show", 'middleware' => []];
            $this->routes[] = ['method' => 'POST', 'path' => "{$groupPrefix}/{$name}", 'handler' => "{$handler}::store", 'middleware' => []];
            $this->routes[] = ['method' => 'PUT', 'path' => "{$groupPrefix}/{$name}/{id}", 'handler' => "{$handler}::update", 'middleware' => []];
            $this->routes[] = ['method' => 'DELETE', 'path' => "{$groupPrefix}/{$name}/{id}", 'handler' => "{$handler}::delete", 'middleware' => []];
        }

        // Parse explicit routes: $router->get(...) / Route::get(...)
        $explicitPattern = '/(?:\$router->|Route::)(get|post|put|patch|delete)\(\s*[\'\"]([^\'\"]+)[\'\"]\s*,\s*(\[.*?\]|[^,\)]+?)\s*\)/';
        preg_match_all($explicitPattern, $content, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $method = strtoupper($match[1]);
            $path = $match[2];

            // Only add if path starts with /
            if (!str_starts_with($path, '/')) {
                $path = $groupPrefix . '/' . $path;
            }

            $this->routes[] = [
                'method' => $method,
                'path' => $path,
                'handler' => $this->resolveHandler($match[3]),
                'middleware' => [],
            ];
        }
    }

    /**
     * Scan app/Controllers for #[Route(...)] / #[RouteAttribute(...)]
     * attributes on methods (Siro\Core\RouteAttribute).
     */
    private function parseControllerAttributes(): void
    {
        $controllersDir = $this->basePath . '/app/Controllers';
        if (!is_dir($controllersDir)) {
            return;
        }

        $files = glob($controllersDir . '/*.php');
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            $content = file_get_contents($file);
            if ($content === false) {
                continue;
            }

            $controller = pathinfo($file, PATHINFO_FILENAME);

            // #[Route('/path', 'GET')] / #[Route('/path', method: 'POST', middleware: ['auth'])]
            // and the long form #[RouteAttribute(...)]. The attribute is
            // followed by the method declaration it decorates.
            $pattern = '/#\[(?:Route|RouteAttribute)\(\s*[\'"]([^\'"]+)[\'"]\s*(?:,\s*(?:method\s*:\s*)?([\'"]?[A-Za-z]+[\'"]?|\[[^\]]*\]))?[^\)]*\)\s*\]\s*(?:public\s+function\s+(\w+)|function\s+(\w+))/';
            preg_match_all($pattern, $content, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $path = $match[1];
                $methodArg = $match[2] ?? '';
                $methodName = ($match[3] ?? '') !== '' ? $match[3] : ($match[4] ?? '');

                $methods = $this->parseAttributeMethods($methodArg);
                $middleware = $this->parseAttributeMiddleware($match[0]);

                foreach ($methods as $httpMethod) {
                    $this->routes[] = [
                        'method' => $httpMethod,
                        'path' => $path,
                        'handler' => "{$controller}::{$methodName}",
                        'middleware' => $middleware,
                    ];
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function parseAttributeMethods(string $methodArg): array
    {
        $methodArg = trim($methodArg);
        if ($methodArg === '') {
            return ['GET'];
        }

        // ['GET', 'POST'] array form.
        if (str_starts_with($methodArg, '[')) {
            preg_match_all('/[\'"]([A-Za-z]+)[\'"]/', $methodArg, $m);
            $methods = array_map('strtoupper', $m[1]);
            return $methods !== [] ? $methods : ['GET'];
        }

        return [strtoupper(trim($methodArg, '\'"'))];
    }

    /**
     * @return list<string>
     */
    private function parseAttributeMiddleware(string $attributeText): array
    {
        if (!preg_match('/middleware\s*:\s*\[([^\]]*)\]/', $attributeText, $m)) {
            return [];
        }

        preg_match_all('/[\'"]([^\'"]+)[\'"]/', $m[1], $items);
        return $items[1];
    }

    private function resolveHandler(string $handlerExpr): string
    {
        $handlerExpr = trim($handlerExpr);

        // [Controller::class, 'method']
        if (preg_match('/\[([^,\]]+)\s*,\s*[\'\"]([^\'\"]+)[\'\"]\s*\]/', $handlerExpr, $m)) {
            $class = trim($m[1]);
            $class = preg_replace('/::class$/', '', $class) ?? $class;
            return $class . '::' . $m[2];
        }

        // Closure - mark as Closure
        if (str_starts_with($handlerExpr, 'function') || str_starts_with($handlerExpr, 'fn ')) {
            return 'Closure';
        }

        return $handlerExpr;
    }

    private function resolveHandlerClass(string $expr): string
    {
        $expr = trim($expr);
        // \App\Controllers\ProductController::class → App\Controllers\ProductController
        // Or string like '\App\Controllers\ProductController'
        return str_replace(['::class', '\\\\'], ['', '\\'], $expr);
    }

    /**
     * @return array<int, array{method: string, path: string, handler: string, middleware: array<int, string>}>
     */
    public function getRoutes(): array
    {
        if ($this->routes === []) {
            $this->parse();
        }
        return $this->routes;
    }
}
