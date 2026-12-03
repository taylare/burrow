<?php

declare(strict_types=1);

namespace Burrow\Services;

use Burrow\Repositories\BookRepository;

/**
 * Talks to the live Open Library API, for books that aren't in our copy
 * of the catalogue yet.
 *
 * Open Library asks that the API isn't used for bulk downloads (that's
 * what the monthly dumps are for), so this only ever fetches one book at
 * a time, when a reader actually asks for it.
 */
final class OpenLibraryClient
{
    private const BASE_URL = 'https://openlibrary.org';

    // How many editions to save when importing a work through the API
    private const EDITIONS_PER_WORK = 50;

    public function __construct(
        private BookRepository $books,
        private string $userAgent,
        private bool $isEnabled = true
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    /**
     * Search Open Library. Returns simple rows ready for a results list.
     */
    public function search(string $query, int $limit = 10): array
    {
        $response = $this->get('/search.json', [
            'q' => $query,
            'limit' => $limit,
            'fields' => 'key,title,author_name,first_publish_year,cover_i,edition_count',
        ]);

        $results = [];

        foreach ($response['docs'] ?? [] as $doc) {
            $results[] = [
                'ol_key' => OpenLibraryMapper::keyFromPath($doc['key']),
                'title' => $doc['title'] ?? 'Untitled',
                'author_names' => implode(', ', array_slice($doc['author_name'] ?? [], 0, 3)),
                'first_publish_year' => $doc['first_publish_year'] ?? null,
                'cover_id' => $doc['cover_i'] ?? null,
                'edition_count' => $doc['edition_count'] ?? 0,
            ];
        }

        return $results;
    }

    /**
     * Save a work (with its authors and editions) to our catalogue and
     * return its local id. Does nothing extra if we already have it.
     */
    public function importWork(string $workKey): ?int
    {
        $existingId = $this->books->findWorkIdByOlKey($workKey);

        if ($existingId !== null) {
            return $existingId;
        }

        $workRecord = $this->get('/works/' . rawurlencode($workKey) . '.json');

        if ($workRecord === null || !isset($workRecord['key'])) {
            return null;
        }

        $editions = $this->get('/works/' . rawurlencode($workKey) . '/editions.json', [
            'limit' => self::EDITIONS_PER_WORK,
        ])['entries'] ?? [];

        $work = OpenLibraryMapper::work($workRecord);

        // Many works have no cover of their own; borrow the first edition's
        if ($work['cover_id'] === null) {
            foreach ($editions as $editionRecord) {
                $work['cover_id'] = OpenLibraryMapper::edition($editionRecord)['cover_id'];

                if ($work['cover_id'] !== null) {
                    break;
                }
            }
        }

        $workId = $this->books->upsertWork($work);

        foreach (OpenLibraryMapper::workAuthorKeys($workRecord) as $position => $authorKey) {
            $authorRecord = $this->get('/authors/' . rawurlencode($authorKey) . '.json');

            if ($authorRecord !== null && isset($authorRecord['key'])) {
                $authorId = $this->books->upsertAuthor(OpenLibraryMapper::author($authorRecord));
                $this->books->linkAuthor($workId, $authorId, $position + 1);
            }
        }

        $this->books->linkSubjects($workId, OpenLibraryMapper::subjects($workRecord));

        foreach ($editions as $editionRecord) {
            if (isset($editionRecord['key'])) {
                $this->books->upsertEdition($workId, OpenLibraryMapper::edition($editionRecord));
            }
        }

        return $workId;
    }

    /**
     * Find a book by ISBN on Open Library and save it.
     *
     * @return array{work_id: int, edition_id: ?int}|null
     */
    public function importByIsbn(string $isbn): ?array
    {
        $editionRecord = $this->get('/isbn/' . rawurlencode($isbn) . '.json');
        $workKey = $editionRecord === null ? null : OpenLibraryMapper::editionWorkKey($editionRecord);

        if ($workKey === null) {
            return null;
        }

        $workId = $this->importWork($workKey);

        if ($workId === null) {
            return null;
        }

        // Make sure this exact edition is saved, even if it wasn't in the first 50
        $editionId = $this->books->upsertEdition($workId, OpenLibraryMapper::edition($editionRecord));

        return ['work_id' => $workId, 'edition_id' => $editionId];
    }

    /**
     * GET a JSON endpoint. Returns null on any failure (network down,
     * 404, bad JSON) so callers can simply carry on without the book.
     */
    private function get(string $path, array $query = []): ?array
    {
        if (!$this->isEnabled) {
            return null;
        }

        $url = self::BASE_URL . $path . ($query === [] ? '' : '?' . http_build_query($query));

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "User-Agent: {$this->userAgent}\r\nAccept: application/json\r\n",
                'timeout' => 8,
                'ignore_errors' => true,
            ],
        ]);

        $body = @file_get_contents($url, false, $context);

        // $http_response_header is filled in by file_get_contents. Some
        // endpoints (like /isbn/) redirect, so use the last status line.
        $statusLine = '';

        foreach ($http_response_header ?? [] as $header) {
            if (str_starts_with($header, 'HTTP/')) {
                $statusLine = $header;
            }
        }

        if ($body === false || !str_contains($statusLine, '200')) {
            return null;
        }

        $data = json_decode($body, true);

        return is_array($data) ? $data : null;
    }
}
