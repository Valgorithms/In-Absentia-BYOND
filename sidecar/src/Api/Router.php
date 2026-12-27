<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Api;

final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, paramNames: list<string>, auth: bool, writeScope: bool, handler: callable}> */
    private array $routes = [];

    public function add(
        string $method,
        string $pattern,
        callable $handler,
        bool $requiresAuth = true,
        bool $requiresWriteScope = false,
    ): void {
        $paramNames = [];
        $regex = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            static function (array $m) use (&$paramNames): string {
                $paramNames[] = $m[1];

                return '([^/]+)';
            },
            $pattern
        );

        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => '#\A' . $regex . '\z#',
            'paramNames' => $paramNames,
            'auth' => $requiresAuth,
            'writeScope' => $requiresWriteScope,
            'handler' => $handler,
        ];
    }

    /**
     * @return array{matched: bool, allowedMethods?: list<string>, route?: array{method: string, pattern: string, auth: bool, writeScope: bool, handler: callable}, params?: array<string, string>}
     */
    public function match(string $method, string $path): array
    {
        $method = strtoupper($method);
        $allowed = [];

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }
            if ($route['method'] === $method) {
                $params = [];
                foreach ($route['paramNames'] as $idx => $name) {
                    $params[$name] = rawurldecode($matches[$idx + 1]);
                }

                return [
                    'matched' => true,
                    'route' => $route,
                    'params' => $params,
                ];
            }
            $allowed[] = $route['method'];
        }

        if ($allowed !== []) {
            return [
                'matched' => false,
                'allowedMethods' => array_values(array_unique($allowed)),
            ];
        }

        return ['matched' => false];
    }

    /**
     * Export registered routes (method + OpenAPI-style path pattern) for parity checks & introspection.
     *
     * @return list<array{method: string, pattern: string, auth: bool}>
     */
    public function listRoutes(): array
    {
        $out = [];
        foreach ($this->routes as $r) {
            $out[] = [
                'method' => $r['method'],
                'pattern' => $r['pattern'],
                'auth' => $r['auth'],
            ];
        }

        return $out;
    }
}
