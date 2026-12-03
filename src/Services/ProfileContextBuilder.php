<?php

declare(strict_types=1);

namespace Burrow\Services;

use Burrow\Core\App;
use Burrow\Repositories\BookRepository;
use Burrow\Repositories\FollowRepository;
use Burrow\Repositories\ShelfRepository;
use Burrow\Repositories\UserBookRepository;

/**
 * Gathers everything a profile theme can show, as plain arrays.
 *
 * This is the full list of variables available to theme authors, and
 * the editor's reference panel documents the same names. Keep the two in
 * step when adding anything here.
 */
final class ProfileContextBuilder
{
    private const BOOKS_PER_LIST = 24;
    private const BOOKS_PER_SHELF = 24;

    public function __construct(private App $app)
    {
    }

    public function build(array $user, array $themeSettings, array $optionDefinitions): array
    {
        $database = $this->app->db();
        $books = new BookRepository($database);
        $userBooks = new UserBookRepository($database);
        $counts = $userBooks->countsByStatus($user['id']);
        $followCounts = (new FollowRepository($database))->counts($user['id']);

        $options = ThemeOptions::resolve($optionDefinitions, $themeSettings['option_values'] ?? []);

        $shelves = [];

        foreach ((new ShelfRepository($database))->forUser($user['id']) as $shelf) {
            $shelves[$shelf['slug']] = [
                'name' => $shelf['name'],
                'slug' => $shelf['slug'],
                'count' => $shelf['book_count'],
                'books' => $this->books($books->attachAuthors($userBooks->booksOnShelf($shelf['id'], self::BOOKS_PER_SHELF))),
            ];
        }

        return [
            'user' => [
                'username' => $user['username'],
                'name' => $user['display_name'] ?: $user['username'],
                'initial' => mb_strtoupper(mb_substr($user['display_name'] ?: $user['username'], 0, 1)),
                // Cleaned by HtmlSanitiser when saved, so safe to print with |raw
                'bio' => $user['bio'] ?? '',
                'joined' => $user['created_at'],
                'profile_url' => $this->app->config['app_url'] . '/people/' . rawurlencode($user['username']),
            ],
            'stats' => [
                'read' => $counts['read'],
                'reading' => $counts['currently_reading'],
                'want_to_read' => $counts['want_to_read'],
                'did_not_finish' => $counts['did_not_finish'],
                'total' => $counts['all'],
                'reviews' => $userBooks->countReviews($user['id']),
                'this_year' => $userBooks->countFinishedInYear($user['id'], (int) date('Y')),
                'followers' => $followCounts['followers'],
                'following' => $followCounts['following'],
            ],
            'reading' => $this->books($books->attachAuthors($userBooks->booksWithStatus($user['id'], 'currently_reading', self::BOOKS_PER_LIST))),
            'read' => $this->books($books->attachAuthors($userBooks->booksWithStatus($user['id'], 'read', self::BOOKS_PER_LIST))),
            'want_to_read' => $this->books($books->attachAuthors($userBooks->booksWithStatus($user['id'], 'want_to_read', self::BOOKS_PER_LIST))),
            'reviews' => $this->reviews($books->attachAuthors($userBooks->recentReviews($user['id'], 10))),
            'shelves' => $shelves,
            'options' => $options,
            'font_links' => ThemeOptions::fontLinks($options),
            'custom_css' => $themeSettings['custom_css'] ?? '',
            'site' => [
                'name' => 'Burrow',
                'url' => $this->app->config['app_url'],
            ],
            'year' => (int) date('Y'),
        ];
    }

    /**
     * Shape book rows into the simple form themes use.
     */
    private function books(array $rows): array
    {
        return array_map(fn (array $row) => [
            'title' => $row['title'],
            'author' => $row['author_names'] ?: 'Unknown author',
            'year' => $row['first_publish_year'] ?? null,
            'cover' => $row['cover_id'] ? 'https://covers.openlibrary.org/b/id/' . $row['cover_id'] . '-M.jpg' : null,
            'cover_large' => $row['cover_id'] ? 'https://covers.openlibrary.org/b/id/' . $row['cover_id'] . '-L.jpg' : null,
            'url' => $this->app->config['app_url'] . '/books/' . $row['id'],
            'rating' => isset($row['rating_half_stars']) ? $row['rating_half_stars'] / 2 : null,
            'finished' => $row['finished_on'] ?? null,
            'review' => $row['review_body'] ?? null,
        ], $rows);
    }

    private function reviews(array $rows): array
    {
        return array_map(fn (array $row) => [
            'title' => $row['title'],
            'author' => $row['author_names'] ?: 'Unknown author',
            'cover' => $row['cover_id'] ? 'https://covers.openlibrary.org/b/id/' . $row['cover_id'] . '-M.jpg' : null,
            'url' => $this->app->config['app_url'] . '/reviews/' . $row['user_book_id'],
            'rating' => $row['rating_half_stars'] !== null ? $row['rating_half_stars'] / 2 : null,
            'text' => $row['review_body'],
            'spoilers' => (bool) $row['review_has_spoilers'],
            'date' => $row['review_updated_at'],
        ], $rows);
    }
}
