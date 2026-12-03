<?php

declare(strict_types=1);

namespace Burrow\Core;

use DateTimeImmutable;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Markup;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Renders the main site's own templates (templates/).
 *
 * These templates are written by us and trusted. User-written profile
 * themes use a completely separate, sandboxed Twig setup in
 * Services\ThemeRenderer, so nothing here is exposed to them.
 */
final class View
{
    private Environment $twig;

    public function __construct(private App $app)
    {
        $loader = new FilesystemLoader(dirname(__DIR__, 2) . '/templates');

        $this->twig = new Environment($loader, [
            // Escape every {{ value }} by default so user content can't inject HTML
            'autoescape' => 'html',
            'cache' => $app->isDevelopment() ? false : dirname(__DIR__, 2) . '/storage/cache/twig',
            'strict_variables' => false,
        ]);

        $this->registerHelpers();
    }

    public function render(string $template, array $data = []): string
    {
        $data['current_user'] = $this->app->auth()->user();
        $data['flashes'] = Session::takeFlashes();
        $data['current_path'] = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

        return $this->twig->render($template, $data);
    }

    private function registerHelpers(): void
    {
        // {{ csrf_field() }} inside every POST form
        $this->twig->addFunction(new TwigFunction('csrf_field', function (): Markup {
            $token = htmlspecialchars(Csrf::token(), ENT_QUOTES);

            return new Markup('<input type="hidden" name="_csrf" value="' . $token . '">', 'UTF-8');
        }));

        $this->twig->addFunction(new TwigFunction('csrf_token', [Csrf::class, 'token']));

        // Open Library serves covers by id in three sizes: S, M, L
        $this->twig->addFunction(new TwigFunction('cover_url', function (?int $coverId, string $size = 'M'): ?string {
            return $coverId === null ? null : 'https://covers.openlibrary.org/b/id/' . $coverId . '-' . $size . '.jpg';
        }));

        $this->twig->addFunction(new TwigFunction('profile_url', [$this->app, 'profileUrl']));

        // Ratings are stored as half-stars (1 to 10). 7 -> "3.5"
        $this->twig->addFilter(new TwigFilter('stars_number', function (?int $halfStars): string {
            return $halfStars === null ? '' : rtrim(rtrim(number_format($halfStars / 2, 1), '0'), '.');
        }));

        // Draws filled, half and empty stars as text: ★★★⯪☆
        $this->twig->addFilter(new TwigFilter('stars', function (?int $halfStars): string {
            if ($halfStars === null) {
                return '';
            }

            $fullStars = intdiv($halfStars, 2);
            $hasHalf = $halfStars % 2 === 1;
            $emptyStars = 5 - $fullStars - ($hasHalf ? 1 : 0);

            return str_repeat('★', $fullStars) . ($hasHalf ? '⯪' : '') . str_repeat('☆', $emptyStars);
        }));

        // "3 days ago" style dates for feeds and reviews
        $this->twig->addFilter(new TwigFilter('time_ago', function (?string $dateTime): string {
            if ($dateTime === null) {
                return '';
            }

            $seconds = time() - (new DateTimeImmutable($dateTime))->getTimestamp();

            if ($seconds < 60) {
                return 'just now';
            }

            $units = [
                31536000 => 'year',
                2592000 => 'month',
                604800 => 'week',
                86400 => 'day',
                3600 => 'hour',
                60 => 'minute',
            ];

            foreach ($units as $unitSeconds => $unitName) {
                if ($seconds >= $unitSeconds) {
                    $count = intdiv($seconds, $unitSeconds);

                    return $count . ' ' . $unitName . ($count === 1 ? '' : 's') . ' ago';
                }
            }

            return '';
        }));

        // Friendly labels for the reading status enum
        $this->twig->addFilter(new TwigFilter('status_label', function (?string $status): string {
            $labels = [
                'want_to_read' => 'Want to read',
                'currently_reading' => 'Reading',
                'read' => 'Read',
                'did_not_finish' => 'Did not finish',
            ];

            return $labels[$status] ?? '';
        }));
    }
}
