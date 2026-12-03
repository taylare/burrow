<?php

declare(strict_types=1);

/**
 * Fills a fresh local database with a handful of books, two readers,
 * shelves, ratings and reviews, so every page has something to show
 * while you develop. Never run this on the live site.
 *
 * Usage: php scripts/seed-demo.php
 * Then log in as "tayla" or "milo" with the password "password123".
 */

use Burrow\Core\Database;
use Burrow\Core\Text;
use Burrow\Repositories\BookRepository;
use Burrow\Repositories\ShelfRepository;
use Burrow\Repositories\ThemeRepository;
use Burrow\Repositories\UserBookRepository;
use Burrow\Repositories\UserRepository;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = require dirname(__DIR__) . '/config/config.php';
$database = new Database($config['database']);
$books = new BookRepository($database);

// title, author, year, subjects, description
$demoBooks = [
    ['The Wind in the Willows', 'Kenneth Grahame', 1908, ['Animals', 'Friendship'], 'Mole, Ratty, Badger and the irrepressible Mr Toad mess about in boats along the riverbank.'],
    ['Anne of Green Gables', 'L. M. Montgomery', 1908, ['Coming of age', 'Orphans'], 'A chatty, imaginative orphan arrives at Green Gables and changes everyone around her.'],
    ['The Secret Garden', 'Frances Hodgson Burnett', 1911, ['Gardens', 'Friendship'], 'A lonely girl finds a locked, forgotten garden and brings it back to life.'],
    ['Pride and Prejudice', 'Jane Austen', 1813, ['Romance', 'Classics'], 'Elizabeth Bennet and Mr Darcy misjudge each other spectacularly.'],
    ['Little Women', 'Louisa May Alcott', 1868, ['Family', 'Sisters'], 'Four sisters grow up during and after the American Civil War.'],
    ['Emma', 'Jane Austen', 1815, ['Romance', 'Classics'], 'A well-meaning matchmaker learns to mind her own heart.'],
    ['Persuasion', 'Jane Austen', 1817, ['Romance', 'Second chances'], 'Anne Elliot meets the man she was persuaded to refuse eight years ago.'],
    ['Jane Eyre', 'Charlotte Brontë', 1847, ['Gothic', 'Romance'], 'A governess with a fierce sense of self and a mysterious employer.'],
    ['Wuthering Heights', 'Emily Brontë', 1847, ['Gothic', 'Moors'], 'Wild love and long revenge on the Yorkshire moors.'],
    ['Middlemarch', 'George Eliot', 1871, ['Village life', 'Classics'], 'A whole provincial town, and the quiet heroism of ordinary lives.'],
    ['The Hobbit', 'J. R. R. Tolkien', 1937, ['Fantasy', 'Adventure'], 'Bilbo Baggins is swept off on an unexpected journey with thirteen dwarves.'],
    ['Alice\'s Adventures in Wonderland', 'Lewis Carroll', 1865, ['Fantasy', 'Nonsense'], 'Down the rabbit hole and into delightful nonsense.'],
    ['Peter Pan', 'J. M. Barrie', 1911, ['Fantasy', 'Childhood'], 'The boy who wouldn\'t grow up whisks the Darling children away to Neverland.'],
    ['Heidi', 'Johanna Spyri', 1881, ['Mountains', 'Family'], 'A girl sent to live with her grandfather in the Swiss Alps.'],
    ['Black Beauty', 'Anna Sewell', 1877, ['Animals', 'Horses'], 'A horse tells the story of his life, kind owners and cruel ones.'],
    ['A Little Princess', 'Frances Hodgson Burnett', 1905, ['Boarding school', 'Kindness'], 'Sara Crewe keeps her kindness when she loses everything.'],
    ['The Railway Children', 'E. Nesbit', 1906, ['Family', 'Trains'], 'Three children move to the countryside and watch the trains go by.'],
    ['North and South', 'Elizabeth Gaskell', 1855, ['Industry', 'Romance'], 'A southern woman moves to a northern mill town and clashes with its master.'],
];

$workIds = [];

foreach ($demoBooks as $index => [$title, $authorName, $year, $subjects, $description]) {
    $authorId = $books->upsertAuthor([
        'ol_key' => 'DEMO' . substr(md5($authorName), 0, 8) . 'A',
        'name' => $authorName,
        'bio' => null,
        'birth_date' => null,
        'death_date' => null,
        'photo_id' => null,
    ]);

    $workId = $books->upsertWork([
        'ol_key' => 'DEMO' . ($index + 1) . 'W',
        'title' => $title,
        'subtitle' => null,
        'description' => $description,
        'first_publish_year' => $year,
        'cover_id' => null,
    ]);

    $books->linkAuthor($workId, $authorId, 1);
    $books->linkSubjects($workId, array_map(fn (string $name) => ['name' => $name, 'slug' => Text::slugify($name)], $subjects));
    $books->upsertEdition($workId, [
        'ol_key' => 'DEMO' . ($index + 1) . 'M',
        'title' => $title,
        'isbn_10' => null,
        'isbn_13' => '97800000' . str_pad((string) ($index + 1), 5, '0', STR_PAD_LEFT),
        'publisher' => 'Burrow Demo Press',
        'publish_date' => (string) $year,
        'page_count' => 180 + $index * 17,
        'physical_format' => 'Paperback',
        'language_code' => 'eng',
        'cover_id' => null,
    ]);

    $workIds[] = $workId;
}

echo 'Added ' . count($workIds) . " demo books.\n";

// Two readers who follow each other
$users = new UserRepository($database);
$shelves = new ShelfRepository($database);
$themes = new ThemeRepository($database);
$userBooks = new UserBookRepository($database);

$readerIds = [];

foreach (['tayla' => 'Tayla', 'milo' => 'Milo'] as $username => $displayName) {
    if ($users->usernameExists($username)) {
        $readerIds[$username] = $users->findByUsername($username)['id'];
        continue;
    }

    $userId = $users->create($username, $username . '@example.com', 'password123', $displayName);
    $users->updateProfile($userId, $displayName, '<p>Tea, cardigans and old books. Currently re-reading everything with a garden in it.</p>');
    $shelves->createDefaults($userId);
    $themes->assignDefault($userId);
    $readerIds[$username] = $userId;
}

$database->execute('INSERT IGNORE INTO follows (follower_id, followee_id) VALUES (?, ?), (?, ?)', [
    $readerIds['tayla'], $readerIds['milo'], $readerIds['milo'], $readerIds['tayla'],
]);

// [work index, status, rating in half-stars, review]
$shelfPlan = [
    'tayla' => [
        [2, 'currently_reading', null, null],
        [12, 'currently_reading', null, null],
        [0, 'read', 10, '<p>Pure comfort. Every chapter feels like a picnic by the river. Toad is chaos and I love him.</p>'],
        [1, 'read', 10, '<p>Anne is my kindred spirit. I want to live in Avonlea forever.</p>'],
        [3, 'read', 9, null],
        [6, 'read', 9, '<p>The letter. That\'s it, that\'s the review.</p>'],
        [13, 'read', 8, null],
        [4, 'want_to_read', null, null],
        [9, 'want_to_read', null, null],
        [17, 'want_to_read', null, null],
        [15, 'want_to_read', null, null],
    ],
    'milo' => [
        [10, 'currently_reading', null, null],
        [7, 'read', 9, '<p>Gothic, moody and somehow very cosy on a rainy afternoon.</p>'],
        [8, 'did_not_finish', 4, null],
        [11, 'read', 8, null],
        [2, 'want_to_read', null, null],
    ],
];

foreach ($shelfPlan as $username => $entries) {
    $userId = $readerIds[$username];
    $favouritesId = $shelves->findOrCreate($userId, 'Favourites');

    foreach ($entries as [$bookIndex, $status, $rating, $review]) {
        $workId = $workIds[$bookIndex];
        $userBookId = $userBooks->saveStatus($userId, $workId, $status, $rating, $bookIndex % 3 === 0);

        if ($status === 'read') {
            $userBooks->saveLatestRead($userBookId, date('Y-m-d', strtotime('-' . ($bookIndex + 20) . ' days')), date('Y-m-d', strtotime('-' . $bookIndex . ' days')));
        }

        if ($review !== null) {
            $userBooks->saveReview($userBookId, $review, false);
        }

        if ($rating === 10) {
            $userBooks->setShelves($userBookId, [$favouritesId]);
        }

        $books->refreshRatings($workId);
    }
}

echo "Added demo readers: log in as tayla or milo with password123\n";
