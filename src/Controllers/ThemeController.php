<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Core\HttpException;
use Burrow\Core\Session;
use Burrow\Repositories\ThemeRepository;
use Burrow\Services\PreviewToken;
use Burrow\Services\ThemeOptions;
use Burrow\Services\ThemeRenderer;

/**
 * The theme gallery and the editor where readers design their page.
 *
 * Changes to the HTML are saved as a draft and only appear on the live
 * page when published. Option values (colours, toggles) apply straight
 * away, so readers who never touch code still get instant results.
 */
final class ThemeController extends Controller
{
    public function gallery(): void
    {
        $themes = new ThemeRepository($this->app->db());
        $user = $this->app->auth()->user();
        $current = $user === null ? null : $themes->settingsFor($user['id']);

        $this->render('themes/gallery.twig', [
            'themes' => array_map([$this, 'withSwatches'], $themes->gallery()),
            'current_theme_id' => $current['id'] ?? null,
        ]);
    }

    public function useTheme(string $id): void
    {
        $user = $this->requireUser();
        $themes = new ThemeRepository($this->app->db());
        $theme = $themes->find($this->idFrom($id));

        // Only built-in themes, shared community themes, or your own
        $isAllowed = $theme !== null
            && ($theme['slug'] !== null || $theme['is_public'] || $theme['author_user_id'] === $user['id']);

        if (!$isAllowed) {
            throw new HttpException(404, 'We couldn\'t find that theme.');
        }

        $themes->useTheme($user['id'], $theme['id']);
        Session::flash('success', 'Your page now uses ' . $theme['name'] . '. Tweak it below!');
        $this->redirect('/theme/editor');
    }

    public function editor(): void
    {
        $user = $this->requireUser();
        $settings = $this->settingsFor($user['id']);
        $source = $settings['draft_source'] ?? $settings['template_source'];
        $definitions = ThemeOptions::parse($source);

        $this->render('themes/editor.twig', [
            'theme' => $settings,
            'source' => $source,
            'definitions' => $definitions,
            'values' => ThemeOptions::resolve($definitions, $settings['option_values']),
            'fonts' => array_keys(ThemeOptions::FONTS),
            'has_draft' => $settings['draft_source'] !== null,
            'is_own_copy' => $settings['author_user_id'] === $user['id'],
            'preview_url' => $this->previewUrl($user),
            'live_url' => $this->app->profileUrl($user['username']),
        ]);
    }

    /**
     * Save the HTML as a draft and the option values. Called by fetch() from
     * the editor (answers in JSON), or as a plain form post without JS.
     */
    public function saveDraft(): void
    {
        $user = $this->requireUser();
        $result = $this->storeDraft($user);

        if ($this->wantsJson()) {
            $this->json($result, $result['ok'] ? 200 : 422);
        }

        Session::flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Draft saved.' : $result['error']);
        $this->redirect('/theme/editor');
    }

    public function publish(): void
    {
        $user = $this->requireUser();
        $result = $this->storeDraft($user);

        if (!$result['ok']) {
            Session::flash('error', 'Not published yet: ' . $result['error']);
            $this->redirect('/theme/editor');
        }

        $settings = $this->settingsFor($user['id']);
        (new ThemeRepository($this->app->db()))->publish($settings['id'], isset($_POST['share']));

        Session::flash('success', 'Published! Your page is live.');
        $this->redirect('/theme/editor');
    }

    public function discardDraft(): void
    {
        $user = $this->requireUser();
        $settings = $this->settingsFor($user['id']);

        if ($settings['author_user_id'] === $user['id']) {
            (new ThemeRepository($this->app->db()))->discardDraft($settings['id']);
        }

        Session::flash('success', 'Draft thrown away. You\'re back to your live version.');
        $this->redirect('/theme/editor');
    }

    /**
     * Validate and save the submitted template and options.
     *
     * @return array{ok: bool, error?: string, preview_url?: string, options_changed?: bool}
     */
    private function storeDraft(array $user): array
    {
        $themes = new ThemeRepository($this->app->db());
        $settings = $this->settingsFor($user['id']);

        // Keep the author's line breaks exactly, so no trim() here
        $source = $_POST['source'] ?? '';

        if (!is_string($source) || trim($source) === '') {
            return ['ok' => false, 'error' => 'Your theme is empty.'];
        }

        $source = str_replace("\r\n", "\n", $source);
        $error = (new ThemeRenderer())->validate($source);

        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }

        $definitions = ThemeOptions::parse($source);
        $currentSource = $settings['draft_source'] ?? $settings['template_source'];
        $sourceChanged = $source !== $currentSource;

        // Editing a theme you don't own? Make a personal copy first.
        $themeId = $settings['id'];

        if ($sourceChanged && $settings['author_user_id'] !== $user['id']) {
            $themeId = $themes->forkForUser($user['id'], $settings);
        }

        if ($sourceChanged) {
            $themes->saveDraft($themeId, $source, $definitions);
        }

        $submittedOptions = is_array($_POST['option'] ?? null) ? $_POST['option'] : [];
        $themes->saveOptionValues($user['id'], ThemeOptions::valuesFromForm($definitions, $submittedOptions));

        return [
            'ok' => true,
            'preview_url' => $this->previewUrl($user),
            // New or removed <meta> options mean the settings panel needs rebuilding
            'options_changed' => $definitions !== ThemeOptions::parse($currentSource),
        ];
    }

    private function settingsFor(int $userId): array
    {
        $themes = new ThemeRepository($this->app->db());
        $settings = $themes->settingsFor($userId);

        if ($settings === null) {
            $themes->assignDefault($userId);
            $settings = $themes->settingsFor($userId);
        }

        if ($settings === null) {
            throw new HttpException(500, 'No themes are installed yet. Run: php scripts/install-themes.php');
        }

        return $settings;
    }

    /**
     * A signed link to the reader's page that shows their draft.
     */
    private function previewUrl(array $user): string
    {
        $token = (new PreviewToken($this->app->config['app_key']))->create($user['id']);

        return $this->app->profileUrl($user['username'])
            . '/?preview=' . $token['token'] . '&expires=' . $token['expires'];
    }

    private function wantsJson(): bool
    {
        return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    }

    /**
     * Pick up to five default colours from a theme for its gallery card.
     */
    private function withSwatches(array $theme): array
    {
        $colours = array_column(array_filter($theme['option_definitions'], fn (array $option) => $option['type'] === 'color'), 'default');
        $theme['swatches'] = array_slice($colours, 0, 5);

        // Built-in themes have a preview picture in public/assets/img/themes/
        $previewPath = '/assets/img/themes/' . $theme['slug'] . '.webp';
        $theme['preview_image'] = $theme['slug'] !== null && is_file(dirname(__DIR__, 2) . '/public' . $previewPath) ? $previewPath : null;

        return $theme;
    }
}
