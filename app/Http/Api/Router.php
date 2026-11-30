<?php

declare(strict_types=1);

namespace App\Http\Api;

/**
 * Routes requests by the paths of the bundled OpenAPI document (contract first).
 */
final class Router
{
    private const METHODS = ['get', 'put', 'post', 'delete', 'patch'];

    /** @var list<array{regex: string, template: string, names: list<string>, ops: array<string, array{id: string, auth: bool}>}> */
    private array $routes = [];

    /** @param  array<string, mixed>  $openapi */
    public function __construct(array $openapi)
    {
        $globalAuth = ($openapi['security'] ?? []) !== [];
        /** @var array<string, array<string, mixed>> $paths */
        $paths = is_array($openapi['paths'] ?? null) ? $openapi['paths'] : [];
        foreach ($paths as $template => $item) {
            $names = [];
            $regex = '';
            foreach (preg_split('/(\{[^}]+\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if (preg_match('/^\{([^}]+)\}$/', $part, $m) === 1) {
                    $names[] = $m[1];
                    $regex .= '([^/]+)';
                } else {
                    $regex .= preg_quote($part, '#');
                }
            }
            $ops = [];
            foreach (self::METHODS as $method) {
                $op = $item[$method] ?? null;
                if (is_array($op) && is_string($op['operationId'] ?? null)) {
                    $security = array_key_exists('security', $op) ? $op['security'] : null;
                    $ops[strtoupper($method)] = ['id' => $op['operationId'], 'auth' => $security === null ? $globalAuth : $security !== []];
                }
            }
            $this->routes[] = ['regex' => '#^'.$regex.'$#', 'template' => (string) $template, 'names' => $names, 'ops' => $ops];
        }
    }

    /** The test-mode routes (spec §5) live under `/__test__/`. */
    public static function isTestPath(string $path): bool
    {
        return $path === '/__test__' || str_starts_with($path, '/__test__/');
    }

    /**
     * @return Route|list<string>|null a route, the allowed methods of a known path, or null
     */
    public function match(string $method, string $path): Route|array|null
    {
        $method = $method === 'HEAD' ? 'GET' : strtoupper($method);
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $m) !== 1) {
                continue;
            }
            $op = $route['ops'][$method] ?? null;
            if ($op === null) {
                $allowed = array_keys($route['ops']);
                sort($allowed);

                return $allowed;
            }
            $params = [];
            foreach ($route['names'] as $i => $name) {
                $params[$name] = strtolower(rawurldecode($m[$i + 1]));
            }

            return new Route($op['id'], $route['template'], $params, $op['auth'], self::isTestPath($route['template']));
        }

        return null;
    }
}
