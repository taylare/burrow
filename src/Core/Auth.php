<?php

declare(strict_types=1);

namespace Burrow\Core;

/**
 * Who is logged in. The session only stores the user id; the full user
 * row is loaded once per request when something asks for it.
 */
final class Auth
{
    private ?array $currentUser = null;
    private bool $hasLoaded = false;

    public function __construct(private Database $database)
    {
    }

    public function user(): ?array
    {
        if (!$this->hasLoaded) {
            $this->hasLoaded = true;
            $userId = Session::get('user_id');

            if ($userId !== null) {
                $this->currentUser = $this->database->fetchOne(
                    'SELECT id, username, email, display_name, bio, created_at FROM users WHERE id = ?',
                    [$userId]
                );
            }
        }

        return $this->currentUser;
    }

    public function id(): ?int
    {
        return $this->user()['id'] ?? null;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function login(int $userId): void
    {
        Session::regenerate();
        Session::set('user_id', $userId);
        $this->hasLoaded = false;
    }

    public function logout(): void
    {
        Session::destroy();
        $this->currentUser = null;
        $this->hasLoaded = true;
    }
}
