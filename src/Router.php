<?php
declare(strict_types=1);

namespace Smis;

use Smis\Http\Response;

final class Router
{
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->routes['GET'][$path] = $handler;
    }

    public function post(string $path, callable $handler): void
    {
        $this->routes['POST'][$path] = $handler;
    }

    public function dispatch(): never
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $scriptDirectory = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        if ($scriptDirectory !== '' && str_starts_with($path, $scriptDirectory)) {
            $path = substr($path, strlen($scriptDirectory)) ?: '/';
        }
        if ($path === '/index.php' || $path === 'index.php' || $path === '') $path = '/';
        $action = $_GET['action'] ?? null;
        if ($action !== null) $path = $action === 'login' ? '/' : '/' . trim((string)$action, '/');

        $handler = $this->routes[$method][$path] ?? null;
        if ($handler === null) Response::json(404, ['message' => 'Route not found.']);
        $handler();
        Response::json(500, ['message' => 'The request could not be completed.']);
    }
}
