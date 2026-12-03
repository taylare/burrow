<?php

declare(strict_types=1);

namespace Burrow\Core;

use Burrow\Repositories\BookRepository;
use Burrow\Services\OpenLibraryClient;

/**
 * Holds the config and the shared services (database, views, login state).
 *
 * Services are created the first time they're asked for, so a page that
 * never touches the database never opens a connection.
 */
final class App
{
    private ?Database $database = null;
    private ?View $view = null;
    private ?Auth $auth = null;

    public function __construct(public readonly array $config)
    {
    }

    public function db(): Database
    {
        if ($this->database === null) {
            $this->database = new Database($this->config['database']);
        }

        return $this->database;
    }

    public function view(): View
    {
        if ($this->view === null) {
            $this->view = new View($this);
        }

        return $this->view;
    }

    public function auth(): Auth
    {
        if ($this->auth === null) {
            $this->auth = new Auth($this->db());
        }

        return $this->auth;
    }

    public function openLibrary(): OpenLibraryClient
    {
        return new OpenLibraryClient(
            new BookRepository($this->db()),
            $this->config['open_library']['user_agent'],
            $this->config['open_library']['api_enabled']
        );
    }

    public function isDevelopment(): bool
    {
        return ($this->config['environment'] ?? 'production') === 'development';
    }

    /**
     * Full address of a user's custom page on the profile domain.
     */
    public function profileUrl(string $username): string
    {
        return str_replace('{username}', rawurlencode($username), $this->config['profile_url_pattern']);
    }

    /**
     * The scheme + host + port of profile pages with a wildcard for the
     * username, e.g. "http://*.profiles.localhost:8080". Used in the main
     * site's Content-Security-Policy so the theme preview iframe can load.
     */
    public function profileOriginWildcard(): string
    {
        $parts = parse_url(str_replace('{username}', 'placeholder', $this->config['profile_url_pattern']));
        $host = preg_replace('/^placeholder/', '*', $parts['host']);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $parts['scheme'] . '://' . $host . $port;
    }

    /**
     * If this request's Host matches the profile pattern, return the
     * username it's for. Otherwise null, meaning it's the main site.
     */
    public function profileUsernameFromHost(string $host): ?string
    {
        $patternHost = parse_url(str_replace('{username}', 'USERNAME', $this->config['profile_url_pattern']), PHP_URL_HOST);
        $regex = '/^' . str_replace('USERNAME', '([a-z0-9_]{3,30})', preg_quote($patternHost, '/')) . '$/i';

        // Strip the port: "tayla.profiles.localhost:8080" -> "tayla.profiles.localhost"
        $hostWithoutPort = strtolower(preg_replace('/:\d+$/', '', $host));

        if (preg_match($regex, $hostWithoutPort, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return null;
    }
}
