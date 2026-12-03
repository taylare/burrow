<?php

declare(strict_types=1);

namespace Burrow\Services;

use Burrow\Core\Text;

/**
 * Turns Open Library JSON records into rows for our tables.
 *
 * The same record shape comes from the live API and from the monthly
 * dump files, so both importers share these functions.
 */
final class OpenLibraryMapper
{
    // Open Library subjects can run to hundreds per book; keep the most useful few
    private const MAX_SUBJECTS = 10;

    public static function author(array $record): array
    {
        return [
            'ol_key' => self::keyFromPath($record['key']),
            'name' => mb_substr($record['name'] ?? $record['personal_name'] ?? 'Unknown author', 0, 255),
            'bio' => self::textValue($record['bio'] ?? null),
            'birth_date' => self::shortText($record['birth_date'] ?? null, 50),
            'death_date' => self::shortText($record['death_date'] ?? null, 50),
            'photo_id' => self::firstPositiveId($record['photos'] ?? []),
        ];
    }

    public static function work(array $record): array
    {
        return [
            'ol_key' => self::keyFromPath($record['key']),
            'title' => mb_substr($record['title'] ?? 'Untitled', 0, 500),
            'subtitle' => self::shortText($record['subtitle'] ?? null, 500),
            'description' => self::textValue($record['description'] ?? null),
            'first_publish_year' => self::yearFrom($record['first_publish_date'] ?? null),
            'cover_id' => self::firstPositiveId($record['covers'] ?? []),
        ];
    }

    /**
     * Author keys for a work, in credited order: ['OL23919A', ...]
     */
    public static function workAuthorKeys(array $record): array
    {
        $keys = [];

        foreach ($record['authors'] ?? [] as $entry) {
            // Works list authors as {"author": {"key": "/authors/OL1A"}}
            $path = $entry['author']['key'] ?? $entry['key'] ?? null;

            if (is_string($path)) {
                $keys[] = self::keyFromPath($path);
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return array<int, array{name: string, slug: string}>
     */
    public static function subjects(array $record): array
    {
        $subjects = [];

        foreach (array_slice($record['subjects'] ?? [], 0, self::MAX_SUBJECTS) as $name) {
            $slug = is_string($name) ? Text::slugify($name) : '';

            if ($slug !== '' && mb_strlen($name) <= 255) {
                $subjects[$slug] = ['name' => $name, 'slug' => mb_substr($slug, 0, 255)];
            }
        }

        return array_values($subjects);
    }

    public static function edition(array $record): array
    {
        $languagePath = $record['languages'][0]['key'] ?? null;

        return [
            'ol_key' => self::keyFromPath($record['key']),
            'title' => mb_substr($record['title'] ?? 'Untitled', 0, 500),
            'isbn_10' => self::cleanIsbn($record['isbn_10'][0] ?? null, 10),
            'isbn_13' => self::cleanIsbn($record['isbn_13'][0] ?? null, 13),
            'publisher' => self::shortText($record['publishers'][0] ?? null, 255),
            'publish_date' => self::shortText($record['publish_date'] ?? null, 50),
            'page_count' => self::pageCount($record['number_of_pages'] ?? null),
            'physical_format' => self::shortText($record['physical_format'] ?? null, 50),
            // "/languages/eng" -> "eng"
            'language_code' => is_string($languagePath) ? substr(self::keyFromPath($languagePath), 0, 3) : null,
            'cover_id' => self::firstPositiveId($record['covers'] ?? []),
        ];
    }

    /**
     * The work an edition belongs to, e.g. "OL45883W", or null.
     */
    public static function editionWorkKey(array $record): ?string
    {
        $path = $record['works'][0]['key'] ?? null;

        return is_string($path) ? self::keyFromPath($path) : null;
    }

    /**
     * "/works/OL45883W" -> "OL45883W"
     */
    public static function keyFromPath(string $path): string
    {
        return basename($path);
    }

    /**
     * Keep only digits (and X for ISBN-10), and only if the length is right.
     */
    public static function cleanIsbn(mixed $isbn, int $length): ?string
    {
        if (!is_string($isbn)) {
            return null;
        }

        $cleaned = strtoupper(preg_replace('/[^0-9Xx]/', '', $isbn));

        return strlen($cleaned) === $length ? $cleaned : null;
    }

    /**
     * Descriptions and bios are sometimes a string and sometimes
     * {"type": "/type/text", "value": "..."}.
     */
    private static function textValue(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['value'] ?? null;
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        // Some descriptions end with a long block of source links; cut it off
        $value = preg_split('/\n-{3,}\n/', $value)[0];

        return mb_substr(trim($value), 0, 20000);
    }

    private static function shortText(mixed $value, int $maxLength): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $maxLength) : null;
    }

    /**
     * Pull a four-digit year out of free-text dates like "May 1965".
     */
    private static function yearFrom(mixed $date): ?int
    {
        if (is_string($date) && preg_match('/\b(\d{4})\b/', $date, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Cover lists sometimes start with -1 meaning "no cover".
     */
    private static function firstPositiveId(array $ids): ?int
    {
        foreach ($ids as $id) {
            if (is_int($id) && $id > 0) {
                return $id;
            }
        }

        return null;
    }

    private static function pageCount(mixed $pages): ?int
    {
        return is_int($pages) && $pages > 0 && $pages < 65535 ? $pages : null;
    }
}
