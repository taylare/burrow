<?php

declare(strict_types=1);

namespace Burrow\Services;

/**
 * Signed links that let the theme editor's preview show an unpublished draft.
 *
 * The profile domain has no login cookies (on purpose), so it can't tell
 * who is looking. Instead the editor builds a link that carries an
 * expiry time and a signature made with the secret app_key. Only our
 * server can make a valid signature, and it stops working after an hour.
 */
final class PreviewToken
{
    private const LIFETIME_SECONDS = 3600;

    public function __construct(private string $appKey)
    {
    }

    /**
     * @return array{expires: int, token: string}
     */
    public function create(int $userId): array
    {
        $expires = time() + self::LIFETIME_SECONDS;

        return ['expires' => $expires, 'token' => $this->sign($userId, $expires)];
    }

    public function isValid(int $userId, string $token, string $expires): bool
    {
        if (!ctype_digit($expires) || (int) $expires < time()) {
            return false;
        }

        return hash_equals($this->sign($userId, (int) $expires), $token);
    }

    private function sign(int $userId, int $expires): string
    {
        return hash_hmac('sha256', 'theme-preview|' . $userId . '|' . $expires, $this->appKey);
    }
}
