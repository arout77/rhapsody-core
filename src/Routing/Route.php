<?php
namespace Rhapsody\Core\Routing;

/**
 * @phpstan-type CachedRoute array{
 *     method: string,
 *     path: string,
 *     callback: array{0: string, 1: string},
 *     middleware: list<string>,
 *     name: string|null
 * }
 */
class Route
{
    protected string $method;
    protected string $path;
    protected mixed $callback;

    /** @var list<string> */
    protected array $middleware = [];

    /** @var array<int|string, string> */
    protected array $params = [];
    protected ?string $name     = null;

    public function __construct(string $method, string $path, mixed $callback)
    {
        $this->method   = $method;
        $this->path     = $path;
        $this->callback = $callback;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getCallback(): mixed
    {
        return $this->callback;
    }

    /** @return list<string> */
    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    /** @return array<int|string, string> */
    public function getParams(): array
    {
        return $this->params;
    }

    public function middleware(string $middleware): self
    {
        $this->middleware[] = $middleware;
        return $this;
    }

    /** @param array<int|string, string> $params */
    public function setParams(array $params): self
    {
        $this->params = $params;
        return $this;
    }

    /**
     * Check if this route matches the given HTTP method and URI.
     * If it matches, extracts dynamic parameters and stores them in $this->params.
     *
     * @param string $method  The request method (e.g. GET, POST).
     * @param string $uri     The request path (e.g. /user/123).
     * @return bool           True if the route matches, false otherwise.
     */
    public function matches(string $method, string $uri): bool
    {
        // 1. Method mismatch?
        if ($this->method !== strtoupper($method)) {
            return false;
        }

        // 2. Convert route path to a regular expression.
        //    Replace {parameter} with ([^/]+) and escape all literal
        //    characters so regex metacharacters in the path (e.g. a literal
        //    '.') are matched literally rather than as regex syntax.
        $pattern = preg_replace_callback('/\{[a-zA-Z0-9_]+\}|[^{}]+/', function (array $m) {
            if (preg_match('/^\{[a-zA-Z0-9_]+\}$/', $m[0])) {
                return '([^/]+)';
            }
            return preg_quote($m[0], '#');
        }, $this->path);
        $pattern = '#^' . $pattern . '$#';

        // 3. Test the URI against the pattern.
        if (preg_match($pattern, $uri, $matches)) {
            // Remove the full match (index 0) – the rest are the parameter values.
            array_shift($matches);
            $this->params = $matches;
            return true;
        }

        return false;
    }

    // --- Named route support ---
    public function name(string $name): self
    {
        $this->name = $name;
        // Register this route with the Router's static named route collection.
        // (Make sure Router::addNamedRoute exists, or adjust accordingly.)
        Router::addNamedRoute($name, $this);
        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    // --- Route cache support ---

    /**
     * Only [ControllerClass::class, 'method'] callbacks can be written to the
     * route cache. Closures and pre-built controller instances cannot be
     * represented as plain data.
     */
    public function isCacheable(): bool
    {
        return is_array($this->callback)
            && count($this->callback) === 2
            && isset($this->callback[0], $this->callback[1])
            && is_string($this->callback[0])
            && is_string($this->callback[1]);
    }

    /**
     * Export this route as plain scalars/arrays (safe for var_export).
     *
     * @return CachedRoute
     * @throws \LogicException If the callback is a closure or object.
     */
    public function toCacheArray(): array
    {
        if (! is_array($this->callback) || ! $this->isCacheable()) {
            throw new \LogicException(sprintf(
                'Route %s %s uses a closure or object callback and cannot be cached.',
                $this->method,
                $this->path
            ));
        }

        return [
            'method'     => $this->method,
            'path'       => $this->path,
            'callback'   => [(string) $this->callback[0], (string) $this->callback[1]],
            'middleware' => $this->middleware,
            'name'       => $this->name,
        ];
    }

    /**
     * Rebuild a route from {@see toCacheArray()} output. Re-registers the
     * route name so Router::generateUrl() keeps working from the cache.
     *
     * @param CachedRoute $data
     */
    public static function fromCacheArray(array $data): self
    {
        $route = new self($data['method'], $data['path'], $data['callback']);

        foreach ($data['middleware'] as $middleware) {
            $route->middleware($middleware);
        }

        if ($data['name'] !== null) {
            $route->name($data['name']);
        }

        return $route;
    }
}
