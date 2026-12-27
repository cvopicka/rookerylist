<?php
declare(strict_types=1);

namespace Rookery\Http;

/** Minimal method + path router. Patterns use {name} for one path segment. */
final class Router
{
    /** @var list<array{string, string, callable(Request): Response}> */
    private array $routes = [];

    /** @param callable(Request): Response $handler */
    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler];
    }

    public function dispatch(Request $request): Response
    {
        $pathMatched = false;
        foreach ($this->routes as [$method, $regex, $handler]) {
            if (!preg_match($regex, $request->path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($method !== $request->method) {
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return $handler($request->withParams(array_map('strval', $params)));
        }
        throw $pathMatched
            ? new HttpError(405, 'method_not_allowed', 'Method not allowed.')
            : HttpError::notFound();
    }
}
