<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Core\HttpException;
use Burrow\Core\Session;
use Burrow\Core\Text;
use Burrow\Repositories\BookRepository;
use Burrow\Repositories\ShelfRepository;
use Burrow\Repositories\UserBookRepository;
use Burrow\Services\HtmlSanitiser;
use DateTimeImmutable;

/**
 * Putting books on shelves, rating, reviewing, and managing custom shelves.
 */
final class ShelfController extends Controller
{
    private const BOOKS_PER_PAGE = 30;

    /**
     * Save status, rating, owned, dates and custom shelves for one book.
     */
    public function saveBook(string $id): void
    {
        $user = $this->requireUser();
        $workId = $this->requireWork($id);

        $status = $this->input('status');

        if (!in_array($status, UserBookRepository::STATUSES, true)) {
            $status = 'want_to_read';
        }

        $rating = $this->input('rating');
        $ratingHalfStars = ctype_digit($rating) && (int) $rating >= 1 && (int) $rating <= 10 ? (int) $rating : null;

        $userBooks = new UserBookRepository($this->app->db());
        $shelves = new ShelfRepository($this->app->db());

        $userBookId = $userBooks->saveStatus($user['id'], $workId, $status, $ratingHalfStars, isset($_POST['is_owned']));
        $userBooks->saveLatestRead($userBookId, $this->dateInput('started_on'), $this->dateInput('finished_on'));
        $userBooks->setShelves($userBookId, $shelves->filterOwned($user['id'], (array) ($_POST['shelves'] ?? [])));

        (new BookRepository($this->app->db()))->refreshRatings($workId);

        Session::flash('success', 'Saved to your shelves.');
        $this->redirect('/books/' . $workId);
    }

    public function saveReview(string $id): void
    {
        $user = $this->requireUser();
        $workId = $this->requireWork($id);
        $userBooks = new UserBookRepository($this->app->db());
        $userBook = $userBooks->find($user['id'], $workId);

        // Reviewing a book you haven't shelved puts it on "Read"
        $userBookId = $userBook['id'] ?? $userBooks->saveStatus($user['id'], $workId, 'read', null, false);

        $reviewHtml = (new HtmlSanitiser())->clean($this->input('review'));
        $userBooks->saveReview($userBookId, $reviewHtml, isset($_POST['has_spoilers']));

        Session::flash('success', $reviewHtml === null ? 'Review removed.' : 'Review saved. Thanks for sharing!');
        $this->redirect('/books/' . $workId . '#reviews');
    }

    public function removeBook(string $id): void
    {
        $user = $this->requireUser();
        $workId = $this->requireWork($id);

        (new UserBookRepository($this->app->db()))->remove($user['id'], $workId);
        (new BookRepository($this->app->db()))->refreshRatings($workId);

        Session::flash('success', 'Taken off your shelves.');
        $this->redirect('/books/' . $workId);
    }

    /**
     * The reader's own list, filtered by status or custom shelf.
     */
    public function myBooks(): void
    {
        $user = $this->requireUser();
        $userBooks = new UserBookRepository($this->app->db());
        $shelfRepository = new ShelfRepository($this->app->db());

        $status = in_array($this->query('status'), UserBookRepository::STATUSES, true) ? $this->query('status') : null;
        $shelf = ctype_digit($this->query('shelf')) ? $shelfRepository->find($user['id'], (int) $this->query('shelf')) : null;
        $page = $this->currentPage();

        $books = $userBooks->listForUser($user['id'], $status, $shelf['id'] ?? null, self::BOOKS_PER_PAGE, ($page - 1) * self::BOOKS_PER_PAGE);
        $hasMore = count($books) > self::BOOKS_PER_PAGE;

        $baseUrl = '/my-books';

        if ($status !== null) {
            $baseUrl .= '?status=' . $status;
        } elseif ($shelf !== null) {
            $baseUrl .= '?shelf=' . $shelf['id'];
        }

        $this->render('shelves/my-books.twig', [
            'books' => (new BookRepository($this->app->db()))->attachAuthors(array_slice($books, 0, self::BOOKS_PER_PAGE)),
            'counts' => $userBooks->countsByStatus($user['id']),
            'shelves' => $shelfRepository->forUser($user['id']),
            'active_status' => $status,
            'active_shelf' => $shelf,
            'page' => $page,
            'has_more' => $hasMore,
            'base_url' => $baseUrl,
        ]);
    }

    public function manage(): void
    {
        $user = $this->requireUser();

        $this->render('shelves/manage.twig', [
            'shelves' => (new ShelfRepository($this->app->db()))->forUser($user['id']),
        ]);
    }

    public function create(): void
    {
        $user = $this->requireUser();
        $name = $this->validShelfName($user['id'], null);

        if ($name !== null) {
            (new ShelfRepository($this->app->db()))->create($user['id'], $name);
            Session::flash('success', 'New shelf "' . $name . '" is ready.');
        }

        $this->redirect('/shelves');
    }

    public function rename(string $id): void
    {
        $user = $this->requireUser();
        $shelfId = $this->idFrom($id);
        $name = $this->validShelfName($user['id'], $shelfId);

        if ($name !== null) {
            (new ShelfRepository($this->app->db()))->rename($user['id'], $shelfId, $name);
            Session::flash('success', 'Shelf renamed.');
        }

        $this->redirect('/shelves');
    }

    public function delete(string $id): void
    {
        $user = $this->requireUser();
        (new ShelfRepository($this->app->db()))->delete($user['id'], $this->idFrom($id));

        Session::flash('success', 'Shelf deleted. The books are still on your other shelves.');
        $this->redirect('/shelves');
    }

    /**
     * Check a submitted shelf name, flashing an error and returning null if it's no good.
     */
    private function validShelfName(int $userId, ?int $shelfId): ?string
    {
        $name = mb_substr($this->input('name'), 0, 100);

        if ($name === '' || Text::slugify($name) === '') {
            Session::flash('error', 'Give the shelf a name with at least one letter or number.');

            return null;
        }

        if ((new ShelfRepository($this->app->db()))->slugTaken($userId, $name, $shelfId)) {
            Session::flash('error', 'You already have a shelf with that name.');

            return null;
        }

        return $name;
    }

    private function requireWork(string $id): int
    {
        $workId = $this->idFrom($id);

        if ((new BookRepository($this->app->db()))->findWork($workId) === null) {
            throw new HttpException(404, 'We couldn\'t find that book.');
        }

        return $workId;
    }

    /**
     * A YYYY-MM-DD date from the form, or null if blank or invalid.
     */
    private function dateInput(string $key): ?string
    {
        $value = $this->input($key);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }
}
