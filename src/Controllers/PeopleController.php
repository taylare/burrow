<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Core\HttpException;
use Burrow\Core\Session;
use Burrow\Repositories\BookRepository;
use Burrow\Repositories\FollowRepository;
use Burrow\Repositories\UserBookRepository;
use Burrow\Repositories\UserRepository;

/**
 * A reader's profile summary on the main site (their custom-designed
 * page lives on the profile domain), plus follow and unfollow.
 */
final class PeopleController extends Controller
{
    public function show(string $username): void
    {
        $person = $this->findPerson($username);
        $books = new BookRepository($this->app->db());
        $userBooks = new UserBookRepository($this->app->db());
        $follows = new FollowRepository($this->app->db());
        $viewerId = $this->app->auth()->id();

        $this->render('people/show.twig', [
            'person' => $person,
            'is_me' => $viewerId === $person['id'],
            'is_following' => $viewerId !== null && $follows->isFollowing($viewerId, $person['id']),
            'follow_counts' => $follows->counts($person['id']),
            'counts' => $userBooks->countsByStatus($person['id']),
            'reading' => $books->attachAuthors($userBooks->booksWithStatus($person['id'], 'currently_reading', 6)),
            'recently_read' => $books->attachAuthors($userBooks->booksWithStatus($person['id'], 'read', 12)),
            'reviews' => $userBooks->recentReviews($person['id'], 5),
        ]);
    }

    public function follow(string $username): void
    {
        $user = $this->requireUser();
        $person = $this->findPerson($username);

        if ($person['id'] !== $user['id']) {
            (new FollowRepository($this->app->db()))->follow($user['id'], $person['id']);
            Session::flash('success', 'You\'re now following ' . ($person['display_name'] ?: $person['username']) . '.');
        }

        $this->redirect('/people/' . $person['username']);
    }

    public function unfollow(string $username): void
    {
        $user = $this->requireUser();
        $person = $this->findPerson($username);

        (new FollowRepository($this->app->db()))->unfollow($user['id'], $person['id']);
        $this->redirect('/people/' . $person['username']);
    }

    private function findPerson(string $username): array
    {
        $person = (new UserRepository($this->app->db()))->findByUsername($username);

        if ($person === null) {
            throw new HttpException(404, 'We couldn\'t find that reader.');
        }

        return $person;
    }
}
