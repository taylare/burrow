<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Repositories\UserBookRepository;
use Burrow\Repositories\UserRepository;

/**
 * What the people you follow have been reading.
 */
final class FeedController extends Controller
{
    private const ITEMS_PER_PAGE = 25;

    public function index(): void
    {
        $user = $this->requireUser();
        $page = $this->currentPage();

        $items = (new UserBookRepository($this->app->db()))->feedFor($user['id'], self::ITEMS_PER_PAGE, ($page - 1) * self::ITEMS_PER_PAGE);

        $this->render('people/feed.twig', [
            'items' => array_slice($items, 0, self::ITEMS_PER_PAGE),
            'has_more' => count($items) > self::ITEMS_PER_PAGE,
            'page' => $page,
            'new_members' => (new UserRepository($this->app->db()))->newest(8),
        ]);
    }
}
