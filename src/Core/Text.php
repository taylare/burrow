<?php

declare(strict_types=1);

namespace Burrow\Core;

/**
 * Small string helpers shared by controllers, importers and themes.
 */
final class Text
{
    /**
     * "Beach Reads!" -> "beach-reads"
     */
    public static function slugify(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/[^\p{L}\p{N}]+/u', '-', $text);

        return trim($text, '-');
    }

    /**
     * Lowercase, strip punctuation and leading articles so two spellings of
     * the same title compare as equal: "The Hobbit: or There and Back Again"
     * becomes "hobbit".
     */
    public static function normaliseTitle(string $title): string
    {
        $title = mb_strtolower($title);

        // Goodreads often adds the series: "Dune (Dune, #1)"
        $title = preg_replace('/\s*\(.*?\)\s*$/u', '', $title);

        // Drop subtitles after a colon
        $title = preg_replace('/:.*$/u', '', $title);
        $title = preg_replace('/^(the|a|an)\s+/u', '', $title);
        $title = preg_replace('/[^\p{L}\p{N}\s]/u', '', $title);

        return trim(preg_replace('/\s+/u', ' ', $title));
    }

    /**
     * Lowercase an author name and drop punctuation and middle initials,
     * so "J.R.R. Tolkien" and "J. R. R. Tolkien" match.
     */
    public static function normaliseAuthor(string $name): string
    {
        $name = mb_strtolower($name);
        $name = preg_replace('/[^\p{L}\s]/u', ' ', $name);

        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * How alike two strings are, from 0 (nothing alike) to 1 (identical).
     */
    public static function similarity(string $first, string $second): float
    {
        if ($first === '' || $second === '') {
            return 0.0;
        }

        similar_text($first, $second, $percent);

        return $percent / 100;
    }
}
