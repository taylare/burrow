<?php

declare(strict_types=1);

namespace Burrow\Services;

use Burrow\Core\Database;
use Burrow\Core\Text;
use Burrow\Repositories\BookRepository;
use Burrow\Repositories\ImportRepository;
use Burrow\Repositories\ShelfRepository;
use Burrow\Repositories\UserBookRepository;

/**
 * Matches Goodreads rows to books in our catalogue, then copies the
 * matched rows onto the reader's shelves.
 *
 * Matching tries, in order:
 *   1. ISBN-13, then ISBN-10, against our editions
 *   2. The same ISBNs on the live Open Library API (saving the book)
 *   3. A fuzzy title + author search of our catalogue
 * Anything left goes to the review screen for the reader to pick.
 */
final class GoodreadsImporter
{
    // Goodreads' three built-in shelves map onto our reading statuses
    private const STATUS_FOR_SHELF = [
        'read' => 'read',
        'currently-reading' => 'currently_reading',
        'to-read' => 'want_to_read',
    ];

    // Lowest score that still counts as a fuzzy match at all
    private const MINIMUM_FUZZY_SCORE = 0.6;

    public function __construct(
        private Database $database,
        private OpenLibraryClient $openLibrary
    ) {
    }

    /**
     * Match the next batch of rows. Returns how many were processed.
     */
    public function processBatch(int $importId, int $batchSize): int
    {
        $imports = new ImportRepository($this->database);
        $rows = $imports->pendingRows($importId, $batchSize);

        foreach ($rows as $row) {
            [$status, $workId, $editionId, $confidence] = $this->match($row);
            $imports->saveMatch($row['id'], $status, $workId, $editionId, $confidence);
        }

        $imports->saveTotals($importId);

        return count($rows);
    }

    /**
     * @return array{0: string, 1: ?int, 2: ?int, 3: ?float} status, work id, edition id, confidence
     */
    public function match(array $row): array
    {
        $books = new BookRepository($this->database);

        // 1. Exact ISBN in our catalogue
        $edition = $books->findEditionByIsbn($row['isbn_13'], $row['isbn_10']);

        if ($edition !== null) {
            return ['matched_isbn', $edition['work_id'], $edition['id'], 1.0];
        }

        // 2. ISBN on Open Library (adds the book to our catalogue as a bonus)
        foreach ([$row['isbn_13'], $row['isbn_10']] as $isbn) {
            if ($isbn !== null && $this->openLibrary->isEnabled()) {
                $found = $this->openLibrary->importByIsbn($isbn);

                if ($found !== null) {
                    return ['matched_isbn', $found['work_id'], $found['edition_id'], 1.0];
                }
            }
        }

        // 3. Fuzzy title + author
        $best = $this->bestFuzzyMatch($books, $row['title'], $row['author'] ?? '');

        if ($best !== null) {
            return ['matched_fuzzy', $best['id'], null, round($best['score'], 3)];
        }

        return ['unmatched', null, null, null];
    }

    /**
     * Search our catalogue by title and score each result by how closely
     * the title and author agree with the Goodreads row.
     */
    private function bestFuzzyMatch(BookRepository $books, string $title, string $author): ?array
    {
        // Search with the title minus Goodreads' "(Series, #1)" suffix
        $searchTitle = trim(preg_replace('/\s*\(.*?\)\s*$/u', '', $title));
        $candidates = $books->search($searchTitle, 10);

        $wantedTitle = Text::normaliseTitle($title);
        $wantedAuthor = Text::normaliseAuthor($author);
        $best = null;

        foreach ($candidates as $candidate) {
            $titleScore = Text::similarity($wantedTitle, Text::normaliseTitle($candidate['title']));

            // Compare against each credited author and keep the closest
            $authorScore = 0.0;

            foreach (explode(', ', $candidate['author_names']) as $candidateAuthor) {
                $authorScore = max($authorScore, Text::similarity($wantedAuthor, Text::normaliseAuthor($candidateAuthor)));
            }

            // Titles matter most; authors break ties between same-named books
            $score = $wantedAuthor === '' ? $titleScore : ($titleScore * 0.7) + ($authorScore * 0.3);

            if ($score >= self::MINIMUM_FUZZY_SCORE && ($best === null || $score > $best['score'])) {
                $best = ['id' => $candidate['id'], 'score' => $score];
            }
        }

        return $best;
    }

    /**
     * Copy every matched row onto the reader's shelves.
     * Returns how many books were added or updated.
     */
    public function apply(int $userId, int $importId): int
    {
        $imports = new ImportRepository($this->database);
        $userBooks = new UserBookRepository($this->database);
        $shelves = new ShelfRepository($this->database);
        $books = new BookRepository($this->database);
        $sanitiser = new HtmlSanitiser();
        $appliedCount = 0;

        foreach ($imports->rowsToApply($importId) as $row) {
            $this->database->transaction(function () use ($row, $userId, $userBooks, $shelves, $books, $sanitiser, &$appliedCount): void {
                $status = self::STATUS_FOR_SHELF[$row['exclusive_shelf']] ?? 'want_to_read';
                $rating = $row['my_rating'] !== null ? $row['my_rating'] * 2 : null;

                $userBookId = $userBooks->saveStatus($userId, $row['matched_work_id'], $status, $rating, $row['owned_copies'] > 0);

                if ($status === 'read' && $row['date_read'] !== null) {
                    $userBooks->saveLatestRead($userBookId, null, $row['date_read']);
                }

                if ($row['my_review'] !== null) {
                    // Goodreads reviews use <br/> for line breaks; the sanitiser keeps those
                    $userBooks->saveReview($userBookId, $sanitiser->clean($row['my_review']), false);
                }

                // Custom shelves come as "favourites, beach-reads"; the three
                // built-in ones are already covered by the status
                $shelfIds = [];

                foreach (explode(',', $row['bookshelves'] ?? '') as $shelfName) {
                    $shelfName = trim($shelfName);

                    if ($shelfName !== '' && !isset(self::STATUS_FOR_SHELF[$shelfName])) {
                        $shelfIds[] = $shelves->findOrCreate($userId, ucfirst(str_replace('-', ' ', $shelfName)));
                    }
                }

                if ($shelfIds !== []) {
                    $userBooks->setShelves($userBookId, array_unique($shelfIds));
                }

                $books->refreshRatings($row['matched_work_id']);
                $appliedCount++;
            });
        }

        $imports->setStatus($importId, 'done');

        return $appliedCount;
    }
}
