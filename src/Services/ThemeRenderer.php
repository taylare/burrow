<?php

declare(strict_types=1);

namespace Burrow\Services;

use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityPolicy;
use Twig\TwigFilter;

/**
 * Renders a reader's own theme template safely.
 *
 * Themes are Twig templates written by readers, so they run in Twig's
 * sandbox: only the tags, filters and functions listed below work, and
 * there's no way to reach PHP objects, files or other people's data.
 * Everything a theme can show is passed in as plain arrays.
 *
 * On top of that, theme pages are served from a separate domain with a
 * strict Content-Security-Policy (see ProfilePageController), so even
 * hand-written <script> tags won't run.
 */
final class ThemeRenderer
{
    // Big enough for any reasonable theme, small enough to stop abuse
    public const MAX_TEMPLATE_BYTES = 200000;

    private const ALLOWED_TAGS = ['if', 'for', 'set', 'apply', 'with', 'verbatim'];

    private const ALLOWED_FILTERS = [
        'abs', 'batch', 'capitalize', 'date', 'default', 'e', 'escape', 'first', 'format',
        'join', 'keys', 'last', 'length', 'lower', 'nl2br', 'number_format', 'raw', 'replace',
        'reverse', 'round', 'slice', 'sort', 'split', 'striptags', 'title', 'trim', 'upper',
        'url_encode', 'stars',
    ];

    // range() is left out on purpose: range(1, 999999999) would hang the page
    private const ALLOWED_FUNCTIONS = ['cycle', 'date', 'max', 'min'];

    private Environment $twig;
    private ArrayLoader $loader;

    public function __construct()
    {
        $this->loader = new ArrayLoader();
        $this->twig = new Environment($this->loader, [
            'autoescape' => 'html',
            'strict_variables' => false,
            'cache' => false,
        ]);

        $policy = new SecurityPolicy(self::ALLOWED_TAGS, self::ALLOWED_FILTERS, [], [], self::ALLOWED_FUNCTIONS);

        // true = sandbox every template, not just ones that opt in
        $this->twig->addExtension(new SandboxExtension($policy, true));

        // {{ book.rating|stars }} -> ★★★★☆
        $this->twig->addFilter(new TwigFilter('stars', function (mixed $rating): string {
            if (!is_numeric($rating) || $rating <= 0) {
                return '';
            }

            $fullStars = (int) floor($rating);
            $hasHalf = $rating - $fullStars >= 0.5;

            return str_repeat('★', $fullStars) . ($hasHalf ? '⯪' : '') . str_repeat('☆', 5 - $fullStars - ($hasHalf ? 1 : 0));
        }));
    }

    /**
     * Check a template compiles. Returns null when it's fine, or a
     * friendly error message (with line number) when it isn't.
     */
    public function validate(string $source): ?string
    {
        if (strlen($source) > self::MAX_TEMPLATE_BYTES) {
            return 'Your theme is too big. Please keep it under 200 KB.';
        }

        try {
            $this->twig->createTemplate($source);

            return null;
        } catch (TwigError $error) {
            return $this->describe($error);
        }
    }

    /**
     * @throws ThemeRenderException when the template has a mistake in it
     */
    public function render(string $source, array $context): string
    {
        try {
            $html = $this->twig->createTemplate($source)->render($context);
        } catch (TwigError $error) {
            throw new ThemeRenderException($this->describe($error), 0, $error);
        }

        return $this->stripDangerousTags($html);
    }

    /**
     * Remove <meta http-equiv="refresh"> (which could quietly send visitors
     * to another site) and <base> (which could repoint every link).
     */
    private function stripDangerousTags(string $html): string
    {
        $html = preg_replace('/<meta[^>]+http-equiv[^>]*>/i', '', $html);

        return preg_replace('/<base\b[^>]*>/i', '', $html);
    }

    private function describe(TwigError $error): string
    {
        $message = $error->getRawMessage();

        // Make sandbox errors understandable for people new to Twig
        if (str_contains($message, 'is not allowed')) {
            $message .= ' Themes can only use the tags and filters listed in the editor\'s reference.';
        }

        $line = $error->getTemplateLine();

        return $line > 0 ? 'Line ' . $line . ': ' . $message : $message;
    }
}
