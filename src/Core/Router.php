<?php

declare(strict_types=1);

namespace Burrow\Core;

/**
 * Matches the request path to a controller method.
 *
 * Routes are written like '/books/{id}'. Each {name} becomes a value
 * passed to the controller method, in order.
 */
final class Router
{
    /** @var array<int, array{method: string, regex: string, handler: array{0: class-string, 1: string}}> */
    private array $routes = [];

    public function get(string $path, array $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, array $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    /**
     * Find the route for this request.
     *
     * Returns the handler plus the values captured from the path, or null
     * when no route matches (the caller shows a 404).
     */
    public function match(string $method, string $path): ?array
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            if (preg_match($route['regex'], $path, $matches) === 1) {
                // Drop the full match, keep only the {placeholder} values
                array_shift($matches);

                return [
                    'handler' => $route['handler'],
                    'params' => array_map('rawurldecode', $matches),
                ];
            }
        }

        return null;
    }

    private function add(string $method, string $path, array $handler): void
    {
        // {id} style placeholders match one path segment
        $pattern = preg_replace('#\{[a-z_]+\}#', '([^/]+)', $path);

        $this->routes[] = [
            'method' => $method,
            'regex' => '#^' . $pattern . '$#',
            'handler' => $handler,
        ];
    }
}
