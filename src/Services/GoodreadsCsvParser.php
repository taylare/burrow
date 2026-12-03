<?php

declare(strict_types=1);

namespace Burrow\Services;

use DateTimeImmutable;
use RuntimeException;

/**
 * Reads a Goodreads library export (goodreads_library_export.csv).
 *
 * Goodreads has a few quirks this handles:
 *   - ISBNs are wrapped like ="0441172717" so spreadsheets keep leading zeros
 *   - dates are written 2024/03/09
 *   - a rating of 0 means "not rated"
 *   - reviews can contain <br/> tags and line breaks
 */
final class GoodreadsCsvParser
{
    // Columns we need to recognise the file as a Goodreads export
    private const REQUIRED_COLUMNS = ['Title', 'Author', 'ISBN', 'ISBN13', 'Exclusive Shelf'];

    // Generous limit so huge libraries fit, but a wrong file doesn't hang the server
    public const MAX_ROWS = 20000;

    /**
     * @return \Generator<int, array> yields [csvLine => row]
     * @throws RuntimeException when the file isn't a Goodreads export
     */
    public function parse(string $path): \Generator
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('We couldn\'t open that file.');
        }

        try {
            $header = fgetcsv($handle, 0, ',', '"', '');

            if (!is_array($header)) {
                throw new RuntimeException('That file is empty.');
            }

            // Strip a UTF-8 byte order mark from the first column name, if present
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            $header = array_map('trim', $header);

            $missing = array_diff(self::REQUIRED_COLUMNS, $header);

            if ($missing !== []) {
                throw new RuntimeException('This doesn\'t look like a Goodreads export (missing: ' . implode(', ', $missing) . ').');
            }

            $columnIndex = array_flip($header);
            $csvLine = 1;

            while (($fields = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $csvLine++;

                if ($csvLine > self::MAX_ROWS + 1) {
                    throw new RuntimeException('That file has more than ' . self::MAX_ROWS . ' books. Please contact us for help with very large libraries.');
                }

                // Skip blank lines
                if ($fields === [null] || $fields === []) {
                    continue;
                }

                $value = fn (string $column): string => trim((string) ($fields[$columnIndex[$column] ?? -1] ?? ''));

                $title = $value('Title');

                if ($title === '') {
                    continue;
                }

                $rating = (int) $value('My Rating');

                yield $csvLine => [
                    'goodreads_book_id' => $value('Book Id') ?: null,
                    'title' => mb_substr($title, 0, 500),
                    'author' => mb_substr($value('Author'), 0, 255) ?: null,
                    'isbn_10' => $this->cleanIsbn($value('ISBN'), 10),
                    'isbn_13' => $this->cleanIsbn($value('ISBN13'), 13),
                    'exclusive_shelf' => mb_substr($value('Exclusive Shelf'), 0, 50) ?: null,
                    'bookshelves' => mb_substr($value('Bookshelves'), 0, 1000) ?: null,
                    'my_rating' => $rating >= 1 && $rating <= 5 ? $rating : null,
                    'date_read' => $this->date($value('Date Read')),
                    'date_added' => $this->date($value('Date Added')),
                    'my_review' => $value('My Review') ?: null,
                    'read_count' => min(255, max(0, (int) $value('Read Count'))) ?: null,
                    'owned_copies' => min(255, max(0, (int) $value('Owned Copies'))) ?: null,
                ];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * ="0441172717" -> 0441172717, or null if it isn't a real ISBN.
     */
    private function cleanIsbn(string $raw, int $length): ?string
    {
        $isbn = strtoupper(preg_replace('/[^0-9Xx]/', '', $raw));

        return strlen($isbn) === $length ? $isbn : null;
    }

    /**
     * "2024/03/09" -> "2024-03-09"
     */
    private function date(string $raw): ?string
    {
        foreach (['Y/m/d', 'Y-m-d', 'Y/m', 'Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $raw);

            if ($date !== false) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }
}
