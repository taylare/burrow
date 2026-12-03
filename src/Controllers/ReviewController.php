<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Core\HttpException;
use Burrow\Core\Session;
use Burrow\Repositories\UserBookRepository;
use Burrow\Services\HtmlSanitiser;

/**
 * A single review with its comment thread.
 */
final class ReviewController extends Controller
{
    private const MAX_COMMENT_LENGTH = 2000;

    public function show(string $id): void
    {
        $userBooks = new UserBookRepository($this->app->db());
        $review = $this->findReview($userBooks, $id);

        $this->render('books/review.twig', [
            'review' => $review,
            'comments' => $userBooks->commentsFor($review['id']),
        ]);
    }

    public function comment(string $id): void
    {
        $user = $this->requireUser();
        $userBooks = new UserBookRepository($this->app->db());
        $review = $this->findReview($userBooks, $id);

        $text = mb_substr($this->input('body'), 0, self::MAX_COMMENT_LENGTH);
        $bodyHtml = (new HtmlSanitiser())->clean($text);

        if ($bodyHtml === null) {
            Session::flash('error', 'Your comment was empty.');
        } else {
            $userBooks->addComment($review['id'], $user['id'], $bodyHtml);
        }

        $this->redirect('/reviews/' . $review['id'] . '#comments');
    }

    private function findReview(UserBookRepository $userBooks, string $id): array
    {
        $review = $userBooks->findReview($this->idFrom($id));

        if ($review === null) {
            throw new HttpException(404, 'We couldn\'t find that review.');
        }

        return $review;
    }
}
