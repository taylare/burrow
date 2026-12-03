<?php

declare(strict_types=1);

namespace Burrow\Repositories;

use Burrow\Core\Database;

/**
 * A reader's relationship with a book: status, rating, review, the dates
 * they read it and which custom shelves it sits on.
 */
final class UserBookRepository
{
    public const STATUSES = ['want_to_read', 'currently_reading', 'read', 'did_not_finish'];

    public function __construct(private Database $database)
    {
    }

    public function find(int $userId, int $workId): ?array
    {
        $userBook = $this->database->fetchOne(
            'SELECT * FROM user_books WHERE user_id = ? AND work_id = ?',
            [$userId, $workId]
        );

        if ($userBook === null) {
            return null;
        }

        $userBook['shelf_ids'] = array_column(
            $this->database->fetchAll('SELECT shelf_id FROM user_book_shelves WHERE user_book_id = ?', [$userBook['id']]),
            'shelf_id'
        );
        $userBook['latest_read'] = $this->database->fetchOne(
            'SELECT started_on, finished_on FROM user_book_reads WHERE user_book_id = ? ORDER BY id DESC LIMIT 1',
            [$userBook['id']]
        );

        return $userBook;
    }

    /**
     * One review with its book and author, for the review page.
     */
    public function findReview(int $userBookId): ?array
    {
        return $this->database->fetchOne(
            'SELECT ub.*, u.username, u.display_name, w.title, w.cover_id
             FROM user_books ub
             JOIN users u ON u.id = ub.user_id
             JOIN works w ON w.id = ub.work_id
             WHERE ub.id = ? AND ub.review_body IS NOT NULL',
            [$userBookId]
        );
    }

    /**
     * Create or update a reader's entry for a book and return its id.
     */
    public function saveStatus(int $userId, int $workId, string $status, ?int $ratingHalfStars, bool $isOwned): int
    {
        $this->database->execute(
            'INSERT INTO user_books (user_id, work_id, status, rating_half_stars, is_owned)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                rating_half_stars = VALUES(rating_half_stars),
                is_owned = VALUES(is_owned),
                id = LAST_INSERT_ID(id)',
            [$userId, $workId, $status, $ratingHalfStars, $isOwned]
        );

        return $this->database->lastInsertId();
    }

    /**
     * @param string|null $reviewHtml already cleaned by HtmlSanitiser; null removes the review
     */
    public function saveReview(int $userBookId, ?string $reviewHtml, bool $hasSpoilers): void
    {
        $this->database->execute(
            'UPDATE user_books
             SET review_body = ?, review_has_spoilers = ?, review_updated_at = IF(? IS NULL, NULL, NOW())
             WHERE id = ?',
            [$reviewHtml, $hasSpoilers, $reviewHtml, $userBookId]
        );
    }

    public function remove(int $userId, int $workId): void
    {
        // user_book_reads and user_book_shelves rows go too, via ON DELETE CASCADE
        $this->database->execute('DELETE FROM user_books WHERE user_id = ? AND work_id = ?', [$userId, $workId]);
    }

    /**
     * Update the most recent read's dates, or add one if there's none yet.
     */
    public function saveLatestRead(int $userBookId, ?string $startedOn, ?string $finishedOn): void
    {
        $latestReadId = $this->database->fetchValue(
            'SELECT id FROM user_book_reads WHERE user_book_id = ? ORDER BY id DESC LIMIT 1',
            [$userBookId]
        );

        if ($latestReadId === null) {
            if ($startedOn === null && $finishedOn === null) {
                return;
            }

            $this->addRead($userBookId, $startedOn, $finishedOn);

            return;
        }

        $this->database->execute(
            'UPDATE user_book_reads SET started_on = ?, finished_on = ? WHERE id = ?',
            [$startedOn, $finishedOn, $latestReadId]
        );
    }

    public function addRead(int $userBookId, ?string $startedOn, ?string $finishedOn): void
    {
        $this->database->execute(
            'INSERT INTO user_book_reads (user_book_id, started_on, finished_on) VALUES (?, ?, ?)',
            [$userBookId, $startedOn, $finishedOn]
        );
    }

    /**
     * Replace which custom shelves a book sits on.
     *
     * @param int[] $shelfIds only ids already checked to belong to this user
     */
    public function setShelves(int $userBookId, array $shelfIds): void
    {
        $this->database->execute('DELETE FROM user_book_shelves WHERE user_book_id = ?', [$userBookId]);

        foreach ($shelfIds as $shelfId) {
            $this->database->execute(
                'INSERT IGNORE INTO user_book_shelves (user_book_id, shelf_id) VALUES (?, ?)',
                [$userBookId, $shelfId]
            );
        }
    }

    /**
     * A reader's books, newest first, optionally filtered by status or shelf.
     * Returns one extra row so the caller knows if there's a next page.
     */
    public function listForUser(int $userId, ?string $status, ?int $shelfId, int $limit, int $offset = 0): array
    {
        $sql = 'SELECT ub.id AS user_book_id, ub.status, ub.rating_half_stars, ub.updated_at,
                       ub.review_body IS NOT NULL AS has_review,
                       w.id, w.title, w.cover_id, w.first_publish_year,
                       (SELECT finished_on FROM user_book_reads r WHERE r.user_book_id = ub.id ORDER BY r.id DESC LIMIT 1) AS finished_on
                FROM user_books ub
                JOIN works w ON w.id = ub.work_id';
        $params = [];

        if ($shelfId !== null) {
            $sql .= ' JOIN user_book_shelves ubs ON ubs.user_book_id = ub.id AND ubs.shelf_id = ?';
            $params[] = $shelfId;
        }

        $sql .= ' WHERE ub.user_id = ?';
        $params[] = $userId;

        if ($status !== null) {
            $sql .= ' AND ub.status = ?';
            $params[] = $status;
        }

        $sql .= ' ORDER BY ub.updated_at DESC LIMIT ? OFFSET ?';
        $params[] = $limit + 1;
        $params[] = $offset;

        return $this->database->fetchAll($sql, $params);
    }

    /**
     * How many books are on each status, e.g. ['read' => 42, ...].
     */
    public function countsByStatus(int $userId): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        $rows = $this->database->fetchAll(
            'SELECT status, COUNT(*) AS total FROM user_books WHERE user_id = ? GROUP BY status',
            [$userId]
        );

        foreach ($rows as $row) {
            $counts[$row['status']] = $row['total'];
        }

        $counts['all'] = array_sum($counts);

        return $counts;
    }

    public function countFinishedInYear(int $userId, int $year): int
    {
        return $this->database->fetchValue(
            'SELECT COUNT(DISTINCT ub.id)
             FROM user_books ub
             JOIN user_book_reads r ON r.user_book_id = ub.id
             WHERE ub.user_id = ? AND YEAR(r.finished_on) = ?',
            [$userId, $year]
        );
    }

    public function countReviews(int $userId): int
    {
        return $this->database->fetchValue(
            'SELECT COUNT(*) FROM user_books WHERE user_id = ? AND review_body IS NOT NULL',
            [$userId]
        );
    }

    /**
     * Everyone's reviews of one book, newest first.
     */
    public function reviewsForWork(int $workId, int $limit): array
    {
        return $this->database->fetchAll(
            'SELECT ub.id, ub.rating_half_stars, ub.review_body, ub.review_has_spoilers, ub.review_updated_at,
                    u.username, u.display_name,
                    (SELECT COUNT(*) FROM review_comments c WHERE c.user_book_id = ub.id) AS comment_count
             FROM user_books ub
             JOIN users u ON u.id = ub.user_id
             WHERE ub.work_id = ? AND ub.review_body IS NOT NULL
             ORDER BY ub.review_updated_at DESC
             LIMIT ?',
            [$workId, $limit]
        );
    }

    /**
     * Recent activity from the people a reader follows: books they shelved,
     * rated or reviewed. Built from user_books.updated_at, so there's no
     * separate activity table to keep in step.
     */
    public function feedFor(int $userId, int $limit, int $offset = 0): array
    {
        return $this->database->fetchAll(
            'SELECT ub.id AS user_book_id, ub.status, ub.rating_half_stars, ub.updated_at,
                    ub.review_body IS NOT NULL AS has_review,
                    u.username, u.display_name,
                    w.id, w.title, w.cover_id
             FROM follows f
             JOIN user_books ub ON ub.user_id = f.followee_id
             JOIN users u ON u.id = ub.user_id
             JOIN works w ON w.id = ub.work_id
             WHERE f.follower_id = ?
             ORDER BY ub.updated_at DESC
             LIMIT ? OFFSET ?',
            [$userId, $limit + 1, $offset]
        );
    }

    /**
     * Books on one status for theme pages and the dashboard. Includes the
     * review and dates so themes can show them.
     */
    public function booksWithStatus(int $userId, string $status, int $limit): array
    {
        return $this->database->fetchAll(
            'SELECT w.id, w.title, w.cover_id, w.first_publish_year,
                    ub.rating_half_stars, ub.review_body, ub.updated_at,
                    (SELECT finished_on FROM user_book_reads r WHERE r.user_book_id = ub.id ORDER BY r.id DESC LIMIT 1) AS finished_on
             FROM user_books ub
             JOIN works w ON w.id = ub.work_id
             WHERE ub.user_id = ? AND ub.status = ?
             ORDER BY ub.updated_at DESC
             LIMIT ?',
            [$userId, $status, $limit]
        );
    }

    public function booksOnShelf(int $shelfId, int $limit): array
    {
        return $this->database->fetchAll(
            'SELECT w.id, w.title, w.cover_id, w.first_publish_year, ub.rating_half_stars
             FROM user_book_shelves ubs
             JOIN user_books ub ON ub.id = ubs.user_book_id
             JOIN works w ON w.id = ub.work_id
             WHERE ubs.shelf_id = ?
             ORDER BY ubs.added_at DESC
             LIMIT ?',
            [$shelfId, $limit]
        );
    }

    public function recentReviews(int $userId, int $limit): array
    {
        return $this->database->fetchAll(
            'SELECT ub.id AS user_book_id, ub.rating_half_stars, ub.review_body, ub.review_has_spoilers, ub.review_updated_at,
                    w.id, w.title, w.cover_id
             FROM user_books ub
             JOIN works w ON w.id = ub.work_id
             WHERE ub.user_id = ? AND ub.review_body IS NOT NULL
             ORDER BY ub.review_updated_at DESC
             LIMIT ?',
            [$userId, $limit]
        );
    }

    // ---------------------------------------------------------------
    // Review comments
    // ---------------------------------------------------------------

    public function commentsFor(int $userBookId): array
    {
        return $this->database->fetchAll(
            'SELECT c.id, c.body, c.created_at, u.username, u.display_name
             FROM review_comments c
             JOIN users u ON u.id = c.user_id
             WHERE c.user_book_id = ?
             ORDER BY c.created_at',
            [$userBookId]
        );
    }

    /**
     * @param string $bodyHtml already cleaned by HtmlSanitiser
     */
    public function addComment(int $userBookId, int $userId, string $bodyHtml): void
    {
        $this->database->execute(
            'INSERT INTO review_comments (user_book_id, user_id, body) VALUES (?, ?, ?)',
            [$userBookId, $userId, $bodyHtml]
        );
    }
}
