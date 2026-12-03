<?php

declare(strict_types=1);

/**
 * Every request comes through this file.
 *
 * It decides whether the request is for a custom profile page (on the
 * separate profile domain) or for the main site, then hands it to the
 * right controller.
 */

use Burrow\Controllers\AuthController;
use Burrow\Controllers\BookController;
use Burrow\Controllers\FeedController;
use Burrow\Controllers\HomeController;
use Burrow\Controllers\ImportController;
use Burrow\Controllers\PeopleController;
use Burrow\Controllers\ProfilePageController;
use Burrow\Controllers\ReviewController;
use Burrow\Controllers\SettingsController;
use Burrow\Controllers\ShelfController;
use Burrow\Controllers\ThemeController;
use Burrow\Core\App;
use Burrow\Core\Csrf;
use Burrow\Core\HttpException;
use Burrow\Core\Router;
use Burrow\Core\Session;

$rootDirectory = dirname(__DIR__);

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// Fonts need an Access-Control-Allow-Origin header: profile pages run in a
// sandboxed (opaque) origin, and browsers only load fonts across origins
// when the server says it's allowed. On Apache, public/.htaccess does this
// instead; this covers PHP's built-in development server.
if (PHP_SAPI === 'cli-server' && preg_match('#^/assets/fonts/[A-Za-z0-9-]+\.woff2$#', $requestPath) === 1) {
    $fontFile = __DIR__ . $requestPath;

    if (is_file($fontFile)) {
        header('Content-Type: font/woff2');
        header('Access-Control-Allow-Origin: *');
        header('Cache-Control: public, max-age=31536000');
        readfile($fontFile);
        exit;
    }
}

// When using PHP's built-in server, let it serve other real files (CSS, images) directly
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . $requestPath)) {
    return false;
}

require $rootDirectory . '/vendor/autoload.php';

if (!is_file($rootDirectory . '/config/config.php')) {
    http_response_code(500);
    echo 'Copy config/config.example.php to config/config.php and fill it in.';
    exit;
}

$app = new App(require $rootDirectory . '/config/config.php');
date_default_timezone_set($app->config['timezone'] ?? 'UTC');

if ($app->isDevelopment()) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$isHttps = ($_SERVER['HTTPS'] ?? '') === 'on';

// ---------------------------------------------------------------------
// Profile domain: user-designed pages. No session is started here, so
// these pages never see who is logged in.
// ---------------------------------------------------------------------

$profileUsername = $app->profileUsernameFromHost($_SERVER['HTTP_HOST'] ?? '');

if ($profileUsername !== null) {
    (new ProfilePageController($app))->show($profileUsername);
    exit;
}

// ---------------------------------------------------------------------
// Main site
// ---------------------------------------------------------------------

Session::start($isHttps);

// Only load scripts, styles and fonts from our own site. Book covers come
// from Open Library, and the theme preview iframe from the profile domain.
header(
    "Content-Security-Policy: default-src 'self'; "
    . "img-src 'self' data: https://covers.openlibrary.org https://*.archive.org; "
    // style="" attributes are allowed for small things like progress bar widths
    . "style-src 'self'; style-src-attr 'unsafe-inline'; "
    . "frame-src " . $app->profileOriginWildcard() . "; "
    . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'"
);
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

$router = new Router();

$router->get('/', [HomeController::class, 'index']);

$router->get('/register', [AuthController::class, 'showRegister']);
$router->post('/register', [AuthController::class, 'register']);
$router->get('/login', [AuthController::class, 'showLogin']);
$router->post('/login', [AuthController::class, 'login']);
$router->post('/logout', [AuthController::class, 'logout']);

$router->get('/search', [BookController::class, 'search']);
$router->get('/search.json', [BookController::class, 'searchJson']);
$router->post('/books/open-library', [BookController::class, 'addFromOpenLibrary']);
$router->get('/books/{id}', [BookController::class, 'show']);
$router->post('/books/{id}/shelf', [ShelfController::class, 'saveBook']);
$router->post('/books/{id}/review', [ShelfController::class, 'saveReview']);
$router->post('/books/{id}/remove', [ShelfController::class, 'removeBook']);

$router->get('/my-books', [ShelfController::class, 'myBooks']);
$router->get('/shelves', [ShelfController::class, 'manage']);
$router->post('/shelves', [ShelfController::class, 'create']);
$router->post('/shelves/{id}/rename', [ShelfController::class, 'rename']);
$router->post('/shelves/{id}/delete', [ShelfController::class, 'delete']);

$router->get('/reviews/{id}', [ReviewController::class, 'show']);
$router->post('/reviews/{id}/comments', [ReviewController::class, 'comment']);

$router->get('/people/{username}', [PeopleController::class, 'show']);
$router->post('/people/{username}/follow', [PeopleController::class, 'follow']);
$router->post('/people/{username}/unfollow', [PeopleController::class, 'unfollow']);
$router->get('/feed', [FeedController::class, 'index']);

$router->get('/settings', [SettingsController::class, 'show']);
$router->post('/settings', [SettingsController::class, 'save']);

$router->get('/themes', [ThemeController::class, 'gallery']);
$router->post('/themes/{id}/use', [ThemeController::class, 'useTheme']);
$router->get('/theme/editor', [ThemeController::class, 'editor']);
$router->post('/theme/editor/draft', [ThemeController::class, 'saveDraft']);
$router->post('/theme/editor/publish', [ThemeController::class, 'publish']);
$router->post('/theme/editor/discard', [ThemeController::class, 'discardDraft']);

$router->get('/import', [ImportController::class, 'start']);
$router->post('/import', [ImportController::class, 'upload']);
$router->get('/import/{id}', [ImportController::class, 'status']);
$router->post('/import/{id}/process', [ImportController::class, 'process']);
$router->get('/import/{id}/review', [ImportController::class, 'review']);
$router->post('/import/{id}/rows/{row}', [ImportController::class, 'resolveRow']);
$router->post('/import/{id}/finish', [ImportController::class, 'finish']);

try {
    // Every form and fetch() POST must carry our CSRF token
    if ($method === 'POST' && !Csrf::isValid()) {
        throw new HttpException(419, 'This form has expired. Please go back, refresh the page and try again.');
    }

    $route = $router->match($method, $path);

    if ($route === null) {
        throw new HttpException(404, 'We couldn\'t find that page.');
    }

    [$controllerClass, $action] = $route['handler'];
    (new $controllerClass($app))->$action(...$route['params']);
} catch (HttpException $error) {
    http_response_code($error->status);
    echo $app->view()->render('errors/error.twig', [
        'status' => $error->status,
        'message' => $error->getMessage(),
    ]);
} catch (Throwable $error) {
    http_response_code(500);
    error_log((string) $error);

    echo $app->view()->render('errors/error.twig', [
        'status' => 500,
        'message' => 'Something went wrong on our end.',
        // Only show the technical details on a developer's own machine
        'details' => $app->isDevelopment() ? (string) $error : null,
    ]);
}
