<?php

declare(strict_types=1);

namespace Burrow\Services;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Cleans text people type (reviews, comments, bios) before it's saved.
 *
 * People can use a little formatting (bold, italics, links, lists), and
 * blank lines become paragraphs. Anything that could run code, such as
 * <script>, onclick="" or javascript: links, is removed.
 */
final class HtmlSanitiser
{
    private HTMLPurifier $purifier;

    public function __construct()
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed', 'p,br,strong,b,em,i,u,s,blockquote,ul,ol,li,a[href]');
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);

        // Turn blank lines into <p> and bare URLs into links
        $config->set('AutoFormat.AutoParagraph', true);
        $config->set('AutoFormat.Linkify', true);
        $config->set('AutoFormat.RemoveEmpty', true);

        // Links to other sites open in a new tab and don't pass on SEO credit
        $config->set('HTML.TargetBlank', true);
        $config->set('HTML.Nofollow', true);

        $cacheDirectory = dirname(__DIR__, 2) . '/storage/cache/htmlpurifier';

        if (!is_dir($cacheDirectory)) {
            mkdir($cacheDirectory, 0775, true);
        }

        $config->set('Cache.SerializerPath', $cacheDirectory);

        $this->purifier = new HTMLPurifier($config);
    }

    /**
     * Clean the HTML. Returns null for empty input so "no review" is
     * stored as NULL rather than an empty string.
     */
    public function clean(string $html): ?string
    {
        $cleaned = trim($this->purifier->purify($html));

        return $cleaned === '' ? null : $cleaned;
    }

    /**
     * Turn saved HTML back into plain text with line breaks, for putting
     * back into a textarea when someone edits their review.
     */
    public static function toEditableText(?string $html): string
    {
        if ($html === null) {
            return '';
        }

        $text = preg_replace('#</p>\s*<p>#', "\n\n", $html);
        $text = preg_replace('#<br\s*/?>#', "\n", $text);
        $text = strip_tags($text, '<strong><b><em><i><u><s><a><ul><ol><li><blockquote>');

        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5));
    }
}
