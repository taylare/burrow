<?php

declare(strict_types=1);

namespace Burrow\Repositories;

use Burrow\Core\Database;

/**
 * The book catalogue: works, editions, authors and subjects.
 *
 * Most pages need a list of works with their author names attached, so
 * attachAuthors() does that in one extra query rather than one per book.
 */
final class BookRepository
{
    public function __construct(private Database $database)
    {
    }

    // ---------------------------------------------------------------
    // Reading
    // ---------------------------------------------------------------

    public function findWork(int $workId): ?array
    {
        $work = $this->database->fetchOne('SELECT * FROM works WHERE id = ?', [$workId]);

        if ($work === null) {
            return null;
        }

        $work['authors'] = $this->database->fetchAll(
            'SELECT a.id, a.name, a.ol_key
             FROM work_authors wa
             JOIN authors a ON a.id = wa.author_id
             WHERE wa.work_id = ?
             ORDER BY wa.position',
            [$workId]
        );
        $work['author_names'] = implode(', ', array_column($work['authors'], 'name'));

        $work['subjects'] = $this->database->fetchAll(
            'SELECT s.name, s.slug
             FROM work_subjects ws
             JOIN subjects s ON s.id = ws.subject_id
             WHERE ws.work_id = ?
             ORDER BY s.name
             LIMIT 12',
            [$workId]
        );

        $work['edition_count'] = $this->database->fetchValue(
            'SELECT COUNT(*) FROM editions WHERE work_id = ?',
            [$workId]
        );

        return $work;
    }

    /**
     * How many readers have this book on each status, for the book page.
     */
    public function readerCounts(int $workId): array
    {
        $counts = ['want_to_read' => 0, 'currently_reading' => 0, 'read' => 0, 'did_not_finish' => 0];
        $rows = $this->database->fetchAll(
            'SELECT status, COUNT(*) AS total FROM user_books WHERE work_id = ? GROUP BY status',
            [$workId]
        );

        foreach ($rows as $row) {
            $counts[$row['status']] = $row['total'];
        }

        return $counts;
    }

    /**
     * How many readers gave each star rating, 5 down to 1, rounding half
     * stars up. Used for the little bar chart on the book page.
     */
    public function ratingDistribution(int $workId): array
    {
        $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        $rows = $this->database->fetchAll(
            'SELECT CEIL(rating_half_stars / 2) AS stars, COUNT(*) AS total
             FROM user_books
             WHERE work_id = ? AND rating_half_stars IS NOT NULL
             GROUP BY stars',
            [$workId]
        );

        foreach ($rows as $row) {
            $distribution[(int) $row['stars']] = $row['total'];
        }

        return $distribution;
    }

    public function findWorkIdByOlKey(string $olKey): ?int
    {
        return $this->database->fetchValue('SELECT id FROM works WHERE ol_key = ?', [$olKey]);
    }

    /**
     * Find an edition by ISBN-13 or ISBN-10. Used by the Goodreads importer.
     */
    public function findEditionByIsbn(?string $isbn13, ?string $isbn10): ?array
    {
        if ($isbn13 !== null && $isbn13 !== '') {
            $edition = $this->database->fetchOne(
                'SELECT id, work_id FROM editions WHERE isbn_13 = ? LIMIT 1',
                [$isbn13]
            );

            if ($edition !== null) {
                return $edition;
            }
        }

        if ($isbn10 !== null && $isbn10 !== '') {
            return $this->database->fetchOne(
                'SELECT id, work_id FROM editions WHERE isbn_10 = ? LIMIT 1',
                [$isbn10]
            );
        }

        return null;
    }

    public function editionsForWork(int $workId, int $limit = 20): array
    {
        return $this->database->fetchAll(
            'SELECT id, title, isbn_13, isbn_10, publisher, publish_date, page_count, physical_format, cover_id
             FROM editions
             WHERE work_id = ?
             ORDER BY cover_id IS NULL, id
             LIMIT ?',
            [$workId, $limit]
        );
    }

    /**
     * Search by title or author.
     *
     * Uses MySQL FULLTEXT indexes on works.title and authors.name. Results
     * matching the title rank first, then popular books (most ratings).
     * Returns one more row than asked for, so the caller can tell whether
     * there's a next page without a separate COUNT query.
     */
    public function search(string $query, int $limit, int $offset = 0): array
    {
        $works = $this->database->fetchAll(
            'SELECT w.id, w.title, w.subtitle, w.cover_id, w.first_publish_year,
                    w.ratings_count, w.ratings_average,
                    MAX(scores.score) AS score
             FROM (
                 SELECT id AS work_id, MATCH(title, subtitle) AGAINST (? IN NATURAL LANGUAGE MODE) * 2 AS score
                 FROM works
                 WHERE MATCH(title, subtitle) AGAINST (? IN NATURAL LANGUAGE MODE)
                 UNION ALL
                 SELECT wa.work_id, MATCH(a.name) AGAINST (? IN NATURAL LANGUAGE MODE) AS score
                 FROM authors a
                 JOIN work_authors wa ON wa.author_id = a.id
                 WHERE MATCH(a.name) AGAINST (? IN NATURAL LANGUAGE MODE)
             ) AS scores
             JOIN works w ON w.id = scores.work_id
             GROUP BY w.id
             ORDER BY score DESC, w.ratings_count DESC
             LIMIT ? OFFSET ?',
            [$query, $query, $query, $query, $limit + 1, $offset]
        );

        // FULLTEXT ignores very short words ("It", "Up"), so fall back to a
        // simple prefix match on the title when it finds nothing
        if ($works === [] && $offset === 0) {
            $works = $this->database->fetchAll(
                'SELECT id, title, subtitle, cover_id, first_publish_year, ratings_count, ratings_average
                 FROM works
                 WHERE title LIKE ?
                 ORDER BY ratings_count DESC
                 LIMIT ?',
                [$query . '%', $limit + 1]
            );
        }

        return $this->attachAuthors($works);
    }

    /**
     * Books the community has rated most, for the home page shelf.
     */
    public function popular(int $limit): array
    {
        $works = $this->database->fetchAll(
            'SELECT id, title, cover_id, ratings_count, ratings_average
             FROM works
             ORDER BY ratings_count DESC, (cover_id IS NULL), id DESC
             LIMIT ?',
            [$limit]
        );

        return $this->attachAuthors($works);
    }

    /**
     * Add an 'author_names' string to each work row, e.g. "Neil Gaiman, Terry Pratchett".
     */
    public function attachAuthors(array $works, string $idColumn = 'id'): array
    {
        if ($works === []) {
            return [];
        }

        $workIds = array_unique(array_column($works, $idColumn));
        $rows = $this->database->fetchAll(
            'SELECT wa.work_id, a.name
             FROM work_authors wa
             JOIN authors a ON a.id = wa.author_id
             WHERE wa.work_id IN (' . Database::placeholders(count($workIds)) . ')
             ORDER BY wa.work_id, wa.position',
            $workIds
        );

        $namesByWork = [];

        foreach ($rows as $row) {
            $namesByWork[$row['work_id']][] = $row['name'];
        }

        foreach ($works as $index => $work) {
            $works[$index]['author_names'] = implode(', ', $namesByWork[$work[$idColumn]] ?? []);
        }

        return $works;
    }

    // ---------------------------------------------------------------
    // Writing (used by the Open Library importers)
    // ---------------------------------------------------------------

    /**
     * Insert or update an author by Open Library key and return its id.
     */
    public function upsertAuthor(array $author): int
    {
        $this->database->execute(
            'INSERT INTO authors (ol_key, name, bio, birth_date, death_date, photo_id)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                name = VALUES(name), bio = VALUES(bio), birth_date = VALUES(birth_date),
                death_date = VALUES(death_date), photo_id = VALUES(photo_id),
                id = LAST_INSERT_ID(id)',
            [
                $author['ol_key'],
                $author['name'],
                $author['bio'],
                $author['birth_date'],
                $author['death_date'],
                $author['photo_id'],
            ]
        );

        // "id = LAST_INSERT_ID(id)" above makes this return the existing id on update too
        return $this->database->lastInsertId();
    }

    public function upsertWork(array $work): int
    {
        $this->database->execute(
            'INSERT INTO works (ol_key, title, subtitle, description, first_publish_year, cover_id)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                title = VALUES(title), subtitle = VALUES(subtitle), description = VALUES(description),
                first_publish_year = VALUES(first_publish_year), cover_id = VALUES(cover_id),
                id = LAST_INSERT_ID(id)',
            [
                $work['ol_key'],
                $work['title'],
                $work['subtitle'],
                $work['description'],
                $work['first_publish_year'],
                $work['cover_id'],
            ]
        );

        return $this->database->lastInsertId();
    }

    public function upsertEdition(int $workId, array $edition): int
    {
        $this->database->execute(
            'INSERT INTO editions (ol_key, work_id, title, isbn_10, isbn_13, publisher, publish_date,
                                   page_count, physical_format, language_code, cover_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                work_id = VALUES(work_id), title = VALUES(title), isbn_10 = VALUES(isbn_10),
                isbn_13 = VALUES(isbn_13), publisher = VALUES(publisher), publish_date = VALUES(publish_date),
                page_count = VALUES(page_count), physical_format = VALUES(physical_format),
                language_code = VALUES(language_code), cover_id = VALUES(cover_id),
                id = LAST_INSERT_ID(id)',
            [
                $edition['ol_key'],
                $workId,
                $edition['title'],
                $edition['isbn_10'],
                $edition['isbn_13'],
                $edition['publisher'],
                $edition['publish_date'],
                $edition['page_count'],
                $edition['physical_format'],
                $edition['language_code'],
                $edition['cover_id'],
            ]
        );

        return $this->database->lastInsertId();
    }

    public function linkAuthor(int $workId, int $authorId, int $position): void
    {
        $this->database->execute(
            'INSERT IGNORE INTO work_authors (work_id, author_id, position) VALUES (?, ?, ?)',
            [$workId, $authorId, $position]
        );
    }

    /**
     * @param array<int, array{name: string, slug: string}> $subjects
     */
    public function linkSubjects(int $workId, array $subjects): void
    {
        foreach ($subjects as $subject) {
            $this->database->execute(
                'INSERT INTO subjects (name, slug) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
                [$subject['name'], $subject['slug']]
            );
            $subjectId = $this->database->lastInsertId();

            $this->database->execute(
                'INSERT IGNORE INTO work_subjects (work_id, subject_id) VALUES (?, ?)',
                [$workId, $subjectId]
            );
        }
    }

    /**
     * Recalculate a work's cached rating count and average after someone
     * rates it, so book pages don't have to add up every rating each time.
     */
    public function refreshRatings(int $workId): void
    {
        $this->database->execute(
            'UPDATE works
             SET ratings_count = (SELECT COUNT(*) FROM user_books WHERE work_id = ? AND rating_half_stars IS NOT NULL),
                 ratings_average = (SELECT AVG(rating_half_stars) / 2 FROM user_books WHERE work_id = ? AND rating_half_stars IS NOT NULL)
             WHERE id = ?',
            [$workId, $workId, $workId]
        );
    }
}
