<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Repositories\ThemeRepository;
use Burrow\Repositories\UserRepository;
use Burrow\Services\PreviewToken;
use Burrow\Services\ProfileContextBuilder;
use Burrow\Services\ThemeRenderer;
use Burrow\Services\ThemeRenderException;

/**
 * Serves readers' custom-designed pages on the profile domain,
 * e.g. tayla.profiles.localhost:8080.
 *
 * Safety comes in layers:
 *   1. This is a different site from the main app, so login cookies are
 *      never sent here and no session is started.
 *   2. Templates run in Twig's sandbox (Services\ThemeRenderer).
 *   3. The Content-Security-Policy below blocks all scripts, forms,
 *      plugins and frames, and sandboxes the page in its own origin.
 */
final class ProfilePageController extends Controller
{
    public function show(string $username): void
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

        // Theme pages are a single page; anything else is a missing file
        if ($path !== '/') {
            $this->sendPlain(404, 'Not found');

            return;
        }

        $user = (new UserRepository($this->app->db()))->findByUsername($username);
        $settings = $user === null ? null : (new ThemeRepository($this->app->db()))->settingsFor($user['id']);

        if ($user === null || $settings === null) {
            $this->sendPlain(404, 'There\'s no Burrow page here yet.');

            return;
        }

        // A valid signed preview link shows the unpublished draft
        $isPreview = $this->isValidPreview($user['id']);
        $source = $isPreview && $settings['draft_source'] !== null ? $settings['draft_source'] : $settings['template_source'];

        $this->sendSecurityHeaders($isPreview);

        try {
            $context = (new ProfileContextBuilder($this->app))->build($user, $settings, $settings['option_definitions']);
            echo (new ThemeRenderer())->render($source, $context);
        } catch (ThemeRenderException $error) {
            http_response_code($isPreview ? 200 : 500);
            echo $this->errorPage($user, $isPreview ? $error->getMessage() : null);
        }
    }

    private function isValidPreview(int $userId): bool
    {
        $token = $_GET['preview'] ?? '';
        $expires = $_GET['expires'] ?? '';

        return is_string($token) && is_string($expires) && $token !== ''
            && (new PreviewToken($this->app->config['app_key']))->isValid($userId, $token, $expires);
    }

    private function sendSecurityHeaders(bool $isPreview): void
    {
        $appOrigin = $this->app->config['app_url'];

        header('Content-Type: text/html; charset=utf-8');
        header(
            "Content-Security-Policy: default-src 'none'; "
            . "img-src https: data: 'self'; "
            . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
            . "font-src 'self' https://fonts.gstatic.com data:; "
            . "media-src https:; "
            . "base-uri 'none'; form-action 'none'; "
            // Only the main site's theme editor may show this page in a frame
            . "frame-ancestors " . $appOrigin . "; "
            // A sandboxed page gets its own throwaway origin and can't run scripts
            . "sandbox allow-popups allow-popups-to-escape-sandbox allow-top-navigation-by-user-activation"
        );
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');

        if ($isPreview) {
            header('Cache-Control: no-store');
        }
    }

    /**
     * A plain fallback page for when a theme has a mistake in it.
     */
    private function errorPage(array $user, ?string $errorMessage): string
    {
        $name = htmlspecialchars($user['display_name'] ?: $user['username'], ENT_QUOTES);
        $profileLink = htmlspecialchars($this->app->config['app_url'] . '/people/' . rawurlencode($user['username']), ENT_QUOTES);
        $details = $errorMessage === null
            ? '<p>This page\'s theme has a small mistake in it. Its owner can fix it in the theme editor.</p>'
            : '<p><strong>Your theme has a mistake:</strong></p><pre>' . htmlspecialchars($errorMessage, ENT_QUOTES) . '</pre>';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . $name . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;background:#fbf8f1;color:#2e392c;max-width:40rem;margin:4rem auto;padding:0 1.5rem;line-height:1.6}'
            . 'pre{white-space:pre-wrap;background:#f6ddd5;padding:1rem;border-radius:12px}a{color:#4f6a4a}</style></head>'
            . '<body><h1>' . $name . '</h1>' . $details . '<p><a href="' . $profileLink . '">See ' . $name . ' on Burrow</a></p></body></html>';
    }

    private function sendPlain(int $status, string $message): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    }
}
