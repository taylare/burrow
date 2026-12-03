<?php

declare(strict_types=1);

namespace Burrow\Core;

/**
 * Starts the PHP session with safe cookie settings and handles flash
 * messages (one-time notices like "Saved!" shown after a redirect).
 */
final class Session
{
    public static function start(bool $isHttps): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_name('burrow_session');

        // No 'domain' is set on purpose: the cookie then belongs to the main
        // site only and is never sent to the profile-page domain, where
        // user-written themes run.
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /**
     * Queue a message to show on the next page load.
     *
     * @param string $type 'success' or 'error', used as a CSS class
     */
    public static function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    /**
     * Return queued messages and clear them so they only show once.
     */
    public static function takeFlashes(): array
    {
        $messages = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);

        return $messages;
    }

    /**
     * Give the session a new id. Called on login so an attacker who planted
     * a known session id before login can't ride along afterwards.
     */
    public static function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        session_destroy();
    }
}
