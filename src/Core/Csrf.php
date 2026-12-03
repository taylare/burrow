<?php

declare(strict_types=1);

namespace Burrow\Core;

/**
 * Cross-site request forgery protection.
 *
 * Every form includes a hidden token that only our own pages know.
 * A malicious site can make a browser submit a form to us, but it can't
 * read the token, so the request is rejected.
 */
final class Csrf
{
    private const SESSION_KEY = 'csrf_token';

    public static function token(): string
    {
        $token = Session::get(self::SESSION_KEY);

        if ($token === null) {
            $token = bin2hex(random_bytes(32));
            Session::set(self::SESSION_KEY, $token);
        }

        return $token;
    }

    /**
     * Check the token from a form field or, for fetch() calls, the
     * X-CSRF-Token header.
     */
    public static function isValid(): bool
    {
        $submitted = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $expected = Session::get(self::SESSION_KEY, '');

        // hash_equals avoids leaking the token through timing differences
        return $expected !== '' && is_string($submitted) && hash_equals($expected, $submitted);
    }
}
