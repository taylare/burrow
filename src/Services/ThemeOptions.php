<?php

declare(strict_types=1);

namespace Burrow\Services;

use Burrow\Core\Text;

/**
 * Tumblr-style theme options.
 *
 * A theme declares settings with meta tags at the top of its template:
 *
 *   <meta name="color:Background" content="#f6f3ea">
 *   <meta name="if:Show Reviews" content="1">
 *   <meta name="text:Tagline" content="Welcome to my nook">
 *   <meta name="image:Header Image" content="">
 *   <meta name="font:Heading Font" content="Fraunces">
 *
 * The editor builds a settings panel from these, and the template reads
 * the chosen values as options.color.background, options.if.show_reviews
 * and so on.
 */
final class ThemeOptions
{
    public const TYPES = ['color', 'if', 'text', 'image', 'font'];

    /**
     * Fonts a theme can offer. Fraunces and Nunito are served by Burrow
     * itself; the rest load from Google Fonts.
     */
    public const FONTS = [
        'Fraunces' => 'self',
        'Nunito' => 'self',
        'Lora' => 'Lora:ital,wght@0,400;0,600;1,400',
        'Playfair Display' => 'Playfair+Display:ital,wght@0,500;0,700;1,500',
        'Libre Baskerville' => 'Libre+Baskerville:ital,wght@0,400;0,700;1,400',
        'DM Serif Display' => 'DM+Serif+Display:ital@0;1',
        'Quicksand' => 'Quicksand:wght@400;600;700',
        'Caveat' => 'Caveat:wght@500;700',
        'Patrick Hand' => 'Patrick+Hand',
        'Space Mono' => 'Space+Mono:wght@400;700',
        // Pixel and retro
        'Press Start 2P' => 'Press+Start+2P',
        'VT323' => 'VT323',
        'Silkscreen' => 'Silkscreen:wght@400;700',
        'Pixelify Sans' => 'Pixelify+Sans:wght@400;600;700',
        // Y2K
        'Monoton' => 'Monoton',
        'Comfortaa' => 'Comfortaa:wght@400;600;700',
        'Bungee' => 'Bungee',
        // Fantasy and fairytale
        'Cinzel Decorative' => 'Cinzel+Decorative:wght@400;700',
        'Cinzel' => 'Cinzel:wght@400;600',
        'IM Fell English' => 'IM+Fell+English:ital@0;1',
    ];

    private const MAX_TEXT_LENGTH = 300;

    /**
     * Read every option meta tag out of a template.
     *
     * @return array<int, array{type: string, label: string, key: string, default: string}>
     */
    public static function parse(string $source): array
    {
        $definitions = [];
        $pattern = '/<meta\s+name\s*=\s*["\'](color|if|text|image|font):([^"\']{1,60})["\']\s+content\s*=\s*["\']([^"\']*)["\']\s*\/?>/i';

        preg_match_all($pattern, $source, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $type, $label, $default]) {
            $type = strtolower($type);
            $key = str_replace('-', '_', Text::slugify($label));

            if ($key === '') {
                continue;
            }

            // If a theme declares the same option twice, the first one wins
            $definitions[$type . ':' . $key] ??= [
                'type' => $type,
                'label' => trim($label),
                'key' => $key,
                'default' => html_entity_decode($default, ENT_QUOTES),
            ];
        }

        return array_values($definitions);
    }

    /**
     * Combine a theme's defaults with the reader's saved choices, checking
     * every value so a tampered form can't sneak anything odd into a page.
     *
     * @param array $savedValues keyed like "color:background"
     * @return array{color: array, if: array, text: array, image: array, font: array}
     */
    public static function resolve(array $definitions, array $savedValues): array
    {
        $resolved = array_fill_keys(self::TYPES, []);

        foreach ($definitions as $definition) {
            $savedKey = $definition['type'] . ':' . $definition['key'];
            $value = $savedValues[$savedKey] ?? $definition['default'];

            $resolved[$definition['type']][$definition['key']] = self::clean($definition['type'], (string) $value, $definition['default']);
        }

        return $resolved;
    }

    /**
     * Pull option values out of a submitted editor form (option[color:background]).
     */
    public static function valuesFromForm(array $definitions, array $submitted): array
    {
        $values = [];

        foreach ($definitions as $definition) {
            $savedKey = $definition['type'] . ':' . $definition['key'];

            if ($definition['type'] === 'if') {
                // Unticked checkboxes aren't sent at all, so missing means off
                $values[$savedKey] = isset($submitted[$savedKey]) ? '1' : '0';
            } elseif (isset($submitted[$savedKey]) && is_string($submitted[$savedKey])) {
                $values[$savedKey] = self::clean($definition['type'], $submitted[$savedKey], $definition['default']);
            }
        }

        return $values;
    }

    /**
     * <link> and <style> tags that load whichever fonts the reader picked.
     * Themes print it in their <head> with {{ font_links|raw }}.
     */
    public static function fontLinks(array $resolvedOptions): string
    {
        $googleFamilies = [];
        $html = '';

        foreach (array_unique($resolvedOptions['font']) as $fontName) {
            $source = self::FONTS[$fontName] ?? null;

            if ($source === 'self') {
                $file = $fontName === 'Fraunces' ? 'Fraunces' : 'Nunito';
                $html .= '<style>@font-face{font-family:"' . $fontName . '";src:url("/assets/fonts/' . $file . '.woff2") format("woff2");font-weight:300 900;font-display:swap;}</style>';
            } elseif ($source !== null) {
                $googleFamilies[] = 'family=' . $source;
            }
        }

        if ($googleFamilies !== []) {
            $html .= '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?' . implode('&', $googleFamilies) . '&display=swap">';
        }

        return $html;
    }

    private static function clean(string $type, string $value, string $default): string|bool
    {
        $value = trim($value);

        return match ($type) {
            'color' => preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value) === 1 ? strtolower($value) : $default,
            'if' => $value === '1' || $value === 'true',
            'image' => $value === '' || (str_starts_with($value, 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false) ? $value : '',
            'font' => array_key_exists($value, self::FONTS) ? $value : (array_key_exists($default, self::FONTS) ? $default : 'Nunito'),
            default => mb_substr(strip_tags($value), 0, self::MAX_TEXT_LENGTH),
        };
    }
}
