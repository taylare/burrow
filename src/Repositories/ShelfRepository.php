<?php

declare(strict_types=1);

namespace Burrow\Repositories;

use Burrow\Core\Database;
use Burrow\Core\Text;

/**
 * Custom shelves ("Favourites", "Beach reads"). They work like tags:
 * a book can sit on several, alongside its reading status.
 */
final class ShelfRepository
{
    public function __construct(private Database $database)
    {
    }

    /**
     * Each shelf with how many books are on it.
     */
    public function forUser(int $userId): array
    {
        return $this->database->fetchAll(
            'SELECT s.id, s.name, s.slug, s.position, COUNT(ubs.user_book_id) AS book_count
             FROM shelves s
             LEFT JOIN user_book_shelves ubs ON ubs.shelf_id = s.id
             WHERE s.user_id = ?
             GROUP BY s.id
             ORDER BY s.position, s.name',
            [$userId]
        );
    }

    public function find(int $userId, int $shelfId): ?array
    {
        return $this->database->fetchOne(
            'SELECT id, name, slug FROM shelves WHERE id = ? AND user_id = ?',
            [$shelfId, $userId]
        );
    }

    /**
     * Find a shelf by name, creating it if it doesn't exist yet. Used by the
     * Goodreads importer, where shelf names arrive as plain text.
     */
    public function findOrCreate(int $userId, string $name): int
    {
        $slug = Text::slugify($name);
        $existingId = $this->database->fetchValue(
            'SELECT id FROM shelves WHERE user_id = ? AND slug = ?',
            [$userId, $slug]
        );

        if ($existingId !== null) {
            return $existingId;
        }

        return $this->create($userId, $name);
    }

    public function create(int $userId, string $name): int
    {
        $nextPosition = $this->database->fetchValue(
            'SELECT COALESCE(MAX(position), 0) + 1 FROM shelves WHERE user_id = ?',
            [$userId]
        );

        $this->database->execute(
            'INSERT INTO shelves (user_id, name, slug, position) VALUES (?, ?, ?, ?)',
            [$userId, $name, Text::slugify($name), $nextPosition]
        );

        return $this->database->lastInsertId();
    }

    public function slugTaken(int $userId, string $name, ?int $exceptShelfId = null): bool
    {
        return $this->database->fetchValue(
            'SELECT COUNT(*) FROM shelves WHERE user_id = ? AND slug = ? AND id <> ?',
            [$userId, Text::slugify($name), $exceptShelfId ?? 0]
        ) > 0;
    }

    public function rename(int $userId, int $shelfId, string $name): void
    {
        $this->database->execute(
            'UPDATE shelves SET name = ?, slug = ? WHERE id = ? AND user_id = ?',
            [$name, Text::slugify($name), $shelfId, $userId]
        );
    }

    public function delete(int $userId, int $shelfId): void
    {
        $this->database->execute('DELETE FROM shelves WHERE id = ? AND user_id = ?', [$shelfId, $userId]);
    }

    /**
     * Keep only the shelf ids that really belong to this user, so a tampered
     * form can't put books on someone else's shelf.
     *
     * @param array $shelfIds raw values from the form
     * @return int[]
     */
    public function filterOwned(int $userId, array $shelfIds): array
    {
        $ownedIds = array_column($this->forUser($userId), 'id');
        $requestedIds = array_map('intval', array_filter($shelfIds, 'is_numeric'));

        return array_values(array_intersect($requestedIds, $ownedIds));
    }

    public function createDefaults(int $userId): void
    {
        $this->create($userId, 'Favourites');
        $this->create($userId, 'Comfort reads');
    }
}
