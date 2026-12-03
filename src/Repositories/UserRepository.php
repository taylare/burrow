<?php

declare(strict_types=1);

namespace Burrow\Repositories;

use Burrow\Core\Database;

/**
 * Reads and writes rows in the users table.
 */
final class UserRepository
{
    // Columns that are safe to show anywhere; never includes password_hash
    private const PUBLIC_COLUMNS = 'id, username, display_name, bio, created_at';

    public function __construct(private Database $database)
    {
    }

    public function findByUsername(string $username): ?array
    {
        return $this->database->fetchOne(
            'SELECT ' . self::PUBLIC_COLUMNS . ' FROM users WHERE username = ?',
            [$username]
        );
    }

    /**
     * Includes the password hash, so only the login code should call this.
     */
    public function findForLogin(string $usernameOrEmail): ?array
    {
        return $this->database->fetchOne(
            'SELECT id, username, password_hash FROM users WHERE username = ? OR email = ?',
            [$usernameOrEmail, $usernameOrEmail]
        );
    }

    public function usernameExists(string $username): bool
    {
        return $this->database->fetchValue('SELECT COUNT(*) FROM users WHERE username = ?', [$username]) > 0;
    }

    public function emailExists(string $email): bool
    {
        return $this->database->fetchValue('SELECT COUNT(*) FROM users WHERE email = ?', [$email]) > 0;
    }

    public function create(string $username, string $email, string $password, string $displayName): int
    {
        $this->database->execute(
            'INSERT INTO users (username, email, password_hash, display_name) VALUES (?, ?, ?, ?)',
            [$username, $email, password_hash($password, PASSWORD_DEFAULT), $displayName]
        );

        return $this->database->lastInsertId();
    }

    /**
     * @param string $bioHtml already cleaned by HtmlSanitiser
     */
    public function updateProfile(int $userId, string $displayName, string $bioHtml): void
    {
        $this->database->execute(
            'UPDATE users SET display_name = ?, bio = ? WHERE id = ?',
            [$displayName, $bioHtml, $userId]
        );
    }

    /**
     * Newest members, for the "say hello" list on the home page.
     */
    public function newest(int $limit): array
    {
        return $this->database->fetchAll(
            'SELECT ' . self::PUBLIC_COLUMNS . ' FROM users ORDER BY created_at DESC LIMIT ?',
            [$limit]
        );
    }
}
