<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final class Router
{
    /** @var list<array{method: string, regex: string, handler: callable}> */
    private array $routes = [];

    /**
     * Register a route. `{name}` segments match exactly one path segment.
     * Patterns come from code only, never from request input.
     */
    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = preg_replace_callback(
            '/\{([A-Za-z_][A-Za-z0-9_]*)\}|[^{]+|\{/',
            static fn (array $m): string => isset($m[1])
                ? '(?P<' . $m[1] . '>[^/]+)'
                : preg_quote($m[0], '#'),
            $pattern,
        );

        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
        ];
    }

    public function dispatch(string $method, string $path): Response
    {
        $method = strtoupper($method);
        $allowed = [];

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }
            if ($route['method'] !== $method) {
                $allowed[] = $route['method'];
                continue;
            }
            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

            $response = ($route['handler'])($params);
            if (!$response instanceof Response) {
                throw new \UnexpectedValueException('Route handler must return a Response.');
            }

            return $response;
        }

        if ($allowed !== []) {
            return Response::json(
                405,
                ['code' => 'method_not_allowed'],
                ['Allow' => implode(', ', array_unique($allowed))],
            );
        }

        return Response::json(404, ['code' => 'not_found']);
    }
}
