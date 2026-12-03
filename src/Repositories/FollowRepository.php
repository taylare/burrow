<?php

declare(strict_types=1);

namespace Burrow\Repositories;

use Burrow\Core\Database;

/**
 * Who follows whom.
 */
final class FollowRepository
{
    public function __construct(private Database $database)
    {
    }

    public function follow(int $followerId, int $followeeId): void
    {
        // INSERT IGNORE: following someone twice is harmless
        $this->database->execute(
            'INSERT IGNORE INTO follows (follower_id, followee_id) VALUES (?, ?)',
            [$followerId, $followeeId]
        );
    }

    public function unfollow(int $followerId, int $followeeId): void
    {
        $this->database->execute(
            'DELETE FROM follows WHERE follower_id = ? AND followee_id = ?',
            [$followerId, $followeeId]
        );
    }

    public function isFollowing(int $followerId, int $followeeId): bool
    {
        return $this->database->fetchValue(
            'SELECT COUNT(*) FROM follows WHERE follower_id = ? AND followee_id = ?',
            [$followerId, $followeeId]
        ) > 0;
    }

    /**
     * @return array{followers: int, following: int}
     */
    public function counts(int $userId): array
    {
        return [
            'followers' => $this->database->fetchValue('SELECT COUNT(*) FROM follows WHERE followee_id = ?', [$userId]),
            'following' => $this->database->fetchValue('SELECT COUNT(*) FROM follows WHERE follower_id = ?', [$userId]),
        ];
    }
}
