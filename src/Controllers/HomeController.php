<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Repositories\BookRepository;
use Burrow\Repositories\UserBookRepository;
use Burrow\Repositories\UserRepository;

/**
 * The front page: a welcome for visitors, a dashboard for members.
 */
final class HomeController extends Controller
{
    public function index(): void
    {
        $books = new BookRepository($this->app->db());
        $user = $this->app->auth()->user();

        if ($user === null) {
            $this->render('home/guest.twig', [
                'popular' => $books->popular(12),
            ]);

            return;
        }

        $userBooks = new UserBookRepository($this->app->db());

        $this->render('home/dashboard.twig', [
            'counts' => $userBooks->countsByStatus($user['id']),
            'finished_this_year' => $userBooks->countFinishedInYear($user['id'], (int) date('Y')),
            'reading' => $books->attachAuthors($userBooks->booksWithStatus($user['id'], 'currently_reading', 4)),
            'up_next' => $books->attachAuthors($userBooks->booksWithStatus($user['id'], 'want_to_read', 6)),
            'feed' => array_slice($userBooks->feedFor($user['id'], 6), 0, 6),
            'popular' => $books->popular(6),
            'new_members' => (new UserRepository($this->app->db()))->newest(5),
        ]);
    }
}
