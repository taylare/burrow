<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Core\HttpException;
use Burrow\Core\Session;
use Burrow\Repositories\BookRepository;
use Burrow\Repositories\ShelfRepository;
use Burrow\Repositories\UserBookRepository;
use Burrow\Services\HtmlSanitiser;

/**
 * Searching the catalogue and showing a book's page.
 */
final class BookController extends Controller
{
    private const RESULTS_PER_PAGE = 20;

    /*
     * Accent colours for book pages, matching the six cloth-cover colours
     * in burrow.css (.cover.tone-N). Each is [main, soft tint, deep shade].
     * When a book has a real cover image, app.js samples its colours in
     * the browser and replaces these.
     */
    private const ACCENTS = [
        ['main' => '#557f46', 'soft' => '#e8f1e1', 'deep' => '#30502a'],
        ['main' => '#c4664f', 'soft' => '#fbe7e0', 'deep' => '#7e3626'],
        ['main' => '#c1902a', 'soft' => '#fbf0d3', 'deep' => '#6e5112'],
        ['main' => '#6d5bb4', 'soft' => '#eeeafb', 'deep' => '#43357a'],
        ['main' => '#3f8a7f', 'soft' => '#dff1ed', 'deep' => '#22524b'],
        ['main' => '#a3566f', 'soft' => '#f8e6ec', 'deep' => '#63293c'],
    ];

    public function search(): void
    {
        $query = $this->query('q');
        $page = $this->currentPage();
        $books = new BookRepository($this->app->db());

        $results = [];
        $openLibraryResults = [];
        $hasMore = false;

        if ($query !== '') {
            $results = $books->search($query, self::RESULTS_PER_PAGE, ($page - 1) * self::RESULTS_PER_PAGE);
            $hasMore = count($results) > self::RESULTS_PER_PAGE;
            $results = array_slice($results, 0, self::RESULTS_PER_PAGE);

            // Few local matches? Offer books from Open Library that readers can add
            $openLibrary = $this->app->openLibrary();

            if ($page === 1 && count($results) < 5 && $openLibrary->isEnabled()) {
                $openLibraryResults = $this->withoutLocalBooks($openLibrary->search($query, 10), $books);
            }
        }

        $this->render('books/search.twig', [
            'search_query' => $query,
            'results' => $results,
            'open_library_results' => $openLibraryResults,
            'page' => $page,
            'has_more' => $hasMore,
            'popular' => $query === '' ? $books->popular(18) : [],
        ]);
    }

    /**
     * Search results as JSON, for the Goodreads import "pick the right book" box.
     */
    public function searchJson(): void
    {
        $this->requireUser();
        $query = $this->query('q');

        if (mb_strlen($query) < 2) {
            $this->json(['results' => []]);
        }

        $results = array_slice((new BookRepository($this->app->db()))->search($query, 8), 0, 8);

        $this->json(['results' => array_map(fn (array $book) => [
            'id' => $book['id'],
            'title' => $book['title'],
            'author_names' => $book['author_names'],
            'year' => $book['first_publish_year'],
            'cover_id' => $book['cover_id'],
        ], $results)]);
    }

    /**
     * Save a book from Open Library to our catalogue, then open its page.
     */
    public function addFromOpenLibrary(): void
    {
        $this->requireUser();
        $workKey = $this->input('work_key');

        // Open Library work keys look like OL45883W
        if (preg_match('/^OL\d+W$/', $workKey) !== 1) {
            throw new HttpException(400, 'That doesn\'t look like an Open Library book.');
        }

        $workId = $this->app->openLibrary()->importWork($workKey);

        if ($workId === null) {
            Session::flash('error', 'We couldn\'t reach Open Library just now. Please try again in a moment.');
            $this->redirectBack('/search');
        }

        $this->redirect('/books/' . $workId);
    }

    public function show(string $id): void
    {
        $workId = $this->idFrom($id);
        $books = new BookRepository($this->app->db());
        $work = $books->findWork($workId);

        if ($work === null) {
            throw new HttpException(404, 'We couldn\'t find that book.');
        }

        $userBooks = new UserBookRepository($this->app->db());
        $user = $this->app->auth()->user();
        $userBook = null;
        $shelves = [];

        if ($user !== null) {
            $userBook = $userBooks->find($user['id'], $workId);
            $shelves = (new ShelfRepository($this->app->db()))->forUser($user['id']);

            if ($userBook !== null) {
                $userBook['review_text'] = HtmlSanitiser::toEditableText($userBook['review_body']);
            }
        }

        $distribution = $books->ratingDistribution($workId);

        $this->render('books/show.twig', [
            'work' => $work,
            'accent' => self::ACCENTS[$workId % count(self::ACCENTS)],
            'reader_counts' => $books->readerCounts($workId),
            'rating_distribution' => $distribution,
            'rating_max' => max(1, max($distribution)),
            'editions' => $books->editionsForWork($workId, 8),
            'user_book' => $userBook,
            'shelves' => $shelves,
            'reviews' => $userBooks->reviewsForWork($workId, 30),
        ]);
    }

    /**
     * Drop Open Library results we already have, so a book never shows twice.
     */
    private function withoutLocalBooks(array $openLibraryResults, BookRepository $books): array
    {
        return array_values(array_filter(
            $openLibraryResults,
            fn (array $result) => $books->findWorkIdByOlKey($result['ol_key']) === null
        ));
    }
}
