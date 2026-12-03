<?php

declare(strict_types=1);

namespace Burrow\Repositories;

use Burrow\Core\Database;

/**
 * Profile themes and which one each reader uses.
 *
 * Built-in themes have a slug and no author. When a reader edits a theme
 * they don't own, they get their own copy (a "fork") so their changes
 * never affect anyone else.
 */
final class ThemeRepository
{
    public const DEFAULT_SLUG = 'meadow';

    public function __construct(private Database $database)
    {
    }

    public function find(int $themeId): ?array
    {
        return $this->decode($this->database->fetchOne('SELECT * FROM themes WHERE id = ?', [$themeId]));
    }

    /**
     * Built-in themes first, then the most installed community themes.
     */
    public function gallery(int $limit = 60): array
    {
        $themes = $this->database->fetchAll(
            'SELECT t.id, t.name, t.description, t.slug, t.option_definitions, t.install_count,
                    t.author_user_id, u.username AS author_username
             FROM themes t
             LEFT JOIN users u ON u.id = t.author_user_id
             WHERE t.slug IS NOT NULL OR t.is_public = 1
             ORDER BY t.slug IS NULL, t.install_count DESC, t.name
             LIMIT ?',
            [$limit]
        );

        return array_map([$this, 'decode'], $themes);
    }

    /**
     * The reader's chosen theme joined with their saved option values.
     */
    public function settingsFor(int $userId): ?array
    {
        $settings = $this->database->fetchOne(
            'SELECT uts.user_id, uts.option_values, uts.custom_css, t.*
             FROM user_theme_settings uts
             JOIN themes t ON t.id = uts.theme_id
             WHERE uts.user_id = ?',
            [$userId]
        );

        if ($settings === null) {
            return null;
        }

        $settings = $this->decode($settings);
        $settings['option_values'] = json_decode($settings['option_values'] ?? '[]', true) ?: [];

        return $settings;
    }

    public function assignDefault(int $userId): void
    {
        $defaultId = $this->database->fetchValue('SELECT id FROM themes WHERE slug = ?', [self::DEFAULT_SLUG]);

        if ($defaultId !== null) {
            $this->useTheme($userId, $defaultId);
        }
    }

    /**
     * Switch a reader to a theme, starting from that theme's default options.
     */
    public function useTheme(int $userId, int $themeId): void
    {
        $this->database->execute(
            'INSERT INTO user_theme_settings (user_id, theme_id, option_values)
             VALUES (?, ?, NULL)
             ON DUPLICATE KEY UPDATE theme_id = VALUES(theme_id), option_values = NULL',
            [$userId, $themeId]
        );
        $this->database->execute('UPDATE themes SET install_count = install_count + 1 WHERE id = ?', [$themeId]);
    }

    /**
     * Copy a theme so the reader can edit it, and switch them to the copy.
     * Keeps their option values so colours they picked survive.
     */
    public function forkForUser(int $userId, array $theme): int
    {
        $this->database->execute(
            'INSERT INTO themes (author_user_id, name, description, forked_from_id, template_source, draft_source, option_definitions)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $userId,
                $theme['name'] . ' (my version)',
                $theme['description'],
                $theme['id'],
                $theme['template_source'],
                $theme['draft_source'],
                json_encode($theme['option_definitions']),
            ]
        );
        $newThemeId = $this->database->lastInsertId();

        $this->database->execute(
            'UPDATE user_theme_settings SET theme_id = ? WHERE user_id = ?',
            [$newThemeId, $userId]
        );

        return $newThemeId;
    }

    public function saveDraft(int $themeId, string $source, array $optionDefinitions): void
    {
        $this->database->execute(
            'UPDATE themes SET draft_source = ?, option_definitions = ? WHERE id = ?',
            [$source, json_encode($optionDefinitions), $themeId]
        );
    }

    /**
     * Make the draft live: copy it over the published template.
     */
    public function publish(int $themeId, bool $isPublic): void
    {
        $this->database->execute(
            'UPDATE themes
             SET template_source = COALESCE(draft_source, template_source), draft_source = NULL, is_public = ?
             WHERE id = ?',
            [$isPublic, $themeId]
        );
    }

    public function discardDraft(int $themeId): void
    {
        $this->database->execute('UPDATE themes SET draft_source = NULL WHERE id = ?', [$themeId]);
    }

    public function saveOptionValues(int $userId, array $values): void
    {
        $this->database->execute(
            'UPDATE user_theme_settings SET option_values = ? WHERE user_id = ?',
            [json_encode($values), $userId]
        );
    }

    /**
     * Insert or refresh a built-in theme from the themes/ folder.
     */
    public function upsertBuiltIn(string $slug, string $name, string $description, string $source, array $optionDefinitions): void
    {
        $this->database->execute(
            'INSERT INTO themes (slug, name, description, template_source, option_definitions, is_public)
             VALUES (?, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE
                name = VALUES(name), description = VALUES(description),
                template_source = VALUES(template_source), option_definitions = VALUES(option_definitions)',
            [$slug, $name, $description, $source, json_encode($optionDefinitions)]
        );
    }

    /**
     * Turn the JSON column back into an array.
     */
    private function decode(?array $theme): ?array
    {
        if ($theme === null) {
            return null;
        }

        $theme['option_definitions'] = json_decode($theme['option_definitions'] ?? '[]', true) ?: [];

        return $theme;
    }
}
