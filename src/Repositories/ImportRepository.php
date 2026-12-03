<?php

declare(strict_types=1);

namespace Burrow\Repositories;

use Burrow\Core\Database;

/**
 * Goodreads import jobs and the CSV rows waiting to be matched.
 */
final class ImportRepository
{
    // Fuzzy matches below this confidence are shown on the review screen
    public const CONFIDENT_MATCH = 0.85;

    public function __construct(private Database $database)
    {
    }

    public function create(int $userId, string $originalName): int
    {
        $this->database->execute(
            'INSERT INTO goodreads_imports (user_id, original_name, status) VALUES (?, ?, \'queued\')',
            [$userId, $originalName]
        );

        return $this->database->lastInsertId();
    }

    /**
     * Only returns the import if it belongs to this user.
     */
    public function find(int $userId, int $importId): ?array
    {
        return $this->database->fetchOne(
            'SELECT * FROM goodreads_imports WHERE id = ? AND user_id = ?',
            [$importId, $userId]
        );
    }

    public function latestFor(int $userId, int $limit = 5): array
    {
        return $this->database->fetchAll(
            'SELECT * FROM goodreads_imports WHERE user_id = ? ORDER BY created_at DESC LIMIT ?',
            [$userId, $limit]
        );
    }

    /**
     * Imports that still have rows to match, oldest first (for the CLI worker).
     */
    public function unfinished(int $limit): array
    {
        return $this->database->fetchAll(
            'SELECT * FROM goodreads_imports WHERE status IN (\'queued\', \'processing\') ORDER BY created_at LIMIT ?',
            [$limit]
        );
    }

    public function addRow(int $importId, int $csvLine, array $row): void
    {
        $this->database->execute(
            'INSERT INTO goodreads_import_rows
                (import_id, csv_line, goodreads_book_id, title, author, isbn_10, isbn_13, exclusive_shelf,
                 bookshelves, my_rating, date_read, date_added, my_review, read_count, owned_copies)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $importId,
                $csvLine,
                $row['goodreads_book_id'],
                $row['title'],
                $row['author'],
                $row['isbn_10'],
                $row['isbn_13'],
                $row['exclusive_shelf'],
                $row['bookshelves'],
                $row['my_rating'],
                $row['date_read'],
                $row['date_added'],
                $row['my_review'],
                $row['read_count'],
                $row['owned_copies'],
            ]
        );
    }

    public function setStatus(int $importId, string $status, ?string $errorMessage = null): void
    {
        $this->database->execute(
            'UPDATE goodreads_imports
             SET status = ?, error_message = ?, finished_at = IF(? IN (\'done\', \'failed\'), NOW(), finished_at)
             WHERE id = ?',
            [$status, $errorMessage, $status, $importId]
        );
    }

    public function pendingRows(int $importId, int $limit): array
    {
        return $this->database->fetchAll(
            'SELECT * FROM goodreads_import_rows WHERE import_id = ? AND match_status = \'pending\' ORDER BY csv_line LIMIT ?',
            [$importId, $limit]
        );
    }

    public function findRow(int $importId, int $rowId): ?array
    {
        return $this->database->fetchOne(
            'SELECT * FROM goodreads_import_rows WHERE id = ? AND import_id = ?',
            [$rowId, $importId]
        );
    }

    public function saveMatch(int $rowId, string $matchStatus, ?int $workId, ?int $editionId, ?float $confidence): void
    {
        $this->database->execute(
            'UPDATE goodreads_import_rows
             SET match_status = ?, matched_work_id = ?, matched_edition_id = ?, match_confidence = ?
             WHERE id = ?',
            [$matchStatus, $workId, $editionId, $confidence, $rowId]
        );
    }

    /**
     * Rows the reader should look at: no match, or a fuzzy match we're unsure of.
     */
    public function rowsNeedingReview(int $importId): array
    {
        return $this->database->fetchAll(
            'SELECT r.*, w.title AS matched_title, w.cover_id AS matched_cover_id
             FROM goodreads_import_rows r
             LEFT JOIN works w ON w.id = r.matched_work_id
             WHERE r.import_id = ?
               AND (r.match_status = \'unmatched\'
                    OR (r.match_status = \'matched_fuzzy\' AND r.match_confidence < ?))
             ORDER BY r.csv_line',
            [$importId, self::CONFIDENT_MATCH]
        );
    }

    /**
     * Rows ready to copy onto the reader's shelves.
     */
    public function rowsToApply(int $importId): array
    {
        return $this->database->fetchAll(
            'SELECT * FROM goodreads_import_rows
             WHERE import_id = ? AND matched_work_id IS NOT NULL
               AND match_status IN (\'matched_isbn\', \'matched_fuzzy\', \'confirmed\')
             ORDER BY csv_line',
            [$importId]
        );
    }

    /**
     * @return array{total: int, processed: int, matched: int, unmatched: int}
     */
    public function counts(int $importId): array
    {
        $row = $this->database->fetchOne(
            'SELECT COUNT(*) AS total,
                    SUM(match_status <> \'pending\') AS processed,
                    SUM(match_status IN (\'matched_isbn\', \'matched_fuzzy\', \'confirmed\')) AS matched,
                    SUM(match_status = \'unmatched\') AS unmatched
             FROM goodreads_import_rows
             WHERE import_id = ?',
            [$importId]
        );

        return [
            'total' => (int) $row['total'],
            'processed' => (int) $row['processed'],
            'matched' => (int) $row['matched'],
            'unmatched' => (int) $row['unmatched'],
        ];
    }

    public function saveTotals(int $importId): void
    {
        $counts = $this->counts($importId);

        $this->database->execute(
            'UPDATE goodreads_imports SET total_rows = ?, matched_rows = ?, unmatched_rows = ? WHERE id = ?',
            [$counts['total'], $counts['matched'], $counts['unmatched'], $importId]
        );
    }
}
