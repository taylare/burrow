<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Core\App;
use Burrow\Core\HttpException;
use Burrow\Core\Session;

/**
 * Shared helpers for every controller: rendering, redirects, JSON
 * responses and "you must be logged in" checks.
 */
abstract class Controller
{
    public function __construct(protected App $app)
    {
    }

    protected function render(string $template, array $data = [], int $status = 200): void
    {
        http_response_code($status);
        echo $this->app->view()->render($template, $data);
    }

    protected function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }

    /**
     * Send the user back to the page they came from, but only if it's on
     * our own site, so a crafted Referer can't bounce them somewhere else.
     */
    protected function redirectBack(string $fallback = '/'): never
    {
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        $path = parse_url($referer, PHP_URL_PATH);
        $query = parse_url($referer, PHP_URL_QUERY);
        $isOwnSite = parse_url($referer, PHP_URL_HOST) === parse_url($this->app->config['app_url'], PHP_URL_HOST);

        if ($isOwnSite && is_string($path)) {
            $this->redirect($path . ($query ? '?' . $query : ''));
        }

        $this->redirect($fallback);
    }

    protected function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Return the logged-in user, or send guests to the login page and come
     * back here afterwards.
     */
    protected function requireUser(): array
    {
        $user = $this->app->auth()->user();

        if ($user === null) {
            Session::flash('error', 'Please log in first.');
            $this->redirect('/login?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? '/'));
        }

        return $user;
    }

    /**
     * A trimmed text value from the submitted form, or '' when missing.
     */
    protected function input(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * A trimmed value from the query string (?key=value).
     */
    protected function query(string $key): string
    {
        $value = $_GET[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Turn a route value like "42" into an int, or 404 for anything else.
     */
    protected function idFrom(string $value): int
    {
        if (!ctype_digit($value)) {
            throw new HttpException(404, 'Page not found');
        }

        return (int) $value;
    }

    /**
     * Current page number from ?page=, never less than 1.
     */
    protected function currentPage(): int
    {
        $page = $this->query('page');

        return ctype_digit($page) && $page !== '0' ? (int) $page : 1;
    }
}
