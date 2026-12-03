<?php

declare(strict_types=1);

namespace Nongjing\Http;

/**
 * 极简正则路由：支持 {id} 占位符，按 HTTP 方法分发。
 */
final class Router
{
    /** @var array<int, array{method: string, pattern: string, handler: callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = ['method' => $method, 'pattern' => $pattern, 'handler' => $handler];
    }

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    /**
     * @return array{handler: callable, params: array<string, string>}|null
     */
    public function match(string $method, string $path): ?array
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            $regex = preg_replace('/\{[a-z_]+\}/', '([^/]+)', $route['pattern']);
            $regex = '#^' . $regex . '$#';
            if (!preg_match($regex, $path, $matches)) {
                continue;
            }
            preg_match_all('/\{([a-z_]+)\}/', $route['pattern'], $keys);
            $params = [];
            foreach ($keys[1] as $i => $key) {
                $params[$key] = $matches[$i + 1];
            }
            return ['handler' => $route['handler'], 'params' => $params];
        }
        return null;
    }
}
