<?php

declare(strict_types=1);

/**
 * Loads Open Library's monthly data dumps into the catalogue.
 *
 * Download the three files from https://openlibrary.org/developers/dumps
 * into storage/dumps/, then run them in this order (authors first, so
 * works can link to them, then works, so editions can link to those):
 *
 *   php scripts/import-openlibrary.php authors  storage/dumps/ol_dump_authors_latest.txt.gz
 *   php scripts/import-openlibrary.php works    storage/dumps/ol_dump_works_latest.txt.gz
 *   php scripts/import-openlibrary.php editions storage/dumps/ol_dump_editions_latest.txt.gz
 *
 * Add --limit=50000 to try it out on a small slice first. The full
 * catalogue is tens of millions of rows, so a complete run takes hours
 * and needs a lot of disk space; re-running it later updates rows in
 * place rather than duplicating them.
 *
 * Each line of a dump is: type <tab> key <tab> revision <tab> last_modified <tab> JSON
 */

use Burrow\Core\Database;
use Burrow\Repositories\BookRepository;
use Burrow\Services\OpenLibraryMapper;

require dirname(__DIR__) . '/vendor/autoload.php';

// Rows written per database transaction; bigger is faster but uses more memory
const BATCH_SIZE = 1000;

$type = $argv[1] ?? '';
$path = $argv[2] ?? '';
$limit = null;

foreach (array_slice($argv, 3) as $option) {
    if (preg_match('/^--limit=(\d+)$/', $option, $matches) === 1) {
        $limit = (int) $matches[1];
    }
}

if (!in_array($type, ['authors', 'works', 'editions'], true) || !is_file($path)) {
    fwrite(STDERR, "Usage: php scripts/import-openlibrary.php authors|works|editions <dump file> [--limit=N]\n");
    exit(1);
}

$config = require dirname(__DIR__) . '/config/config.php';
$database = new Database($config['database']);
$books = new BookRepository($database);

// Log the run so it's easy to see what was imported and when
$dumpDate = preg_match('/(\d{4}-\d{2}-\d{2})/', basename($path), $dateMatch) === 1 ? $dateMatch[1] : date('Y-m-d');
$database->execute('INSERT INTO catalogue_sync_runs (dump_type, dump_date) VALUES (?, ?)', [$type, $dumpDate]);
$runId = $database->lastInsertId();

// gzopen reads .gz files line by line without unpacking them to disk first
$handle = str_ends_with($path, '.gz') ? gzopen($path, 'rb') : fopen($path, 'rb');
$readLine = str_ends_with($path, '.gz') ? 'gzgets' : 'fgets';

$batch = [];
$processed = 0;
$startedAt = microtime(true);

try {
    while (($line = $readLine($handle)) !== false) {
        $columns = explode("\t", $line, 5);

        if (count($columns) < 5) {
            continue;
        }

        $record = json_decode($columns[4], true);

        if (!is_array($record) || !isset($record['key'])) {
            continue;
        }

        $batch[] = $record;
        $processed++;

        if (count($batch) >= BATCH_SIZE) {
            saveBatch($type, $batch, $database, $books);
            $batch = [];
            reportProgress($processed, $startedAt);
        }

        if ($limit !== null && $processed >= $limit) {
            break;
        }
    }

    if ($batch !== []) {
        saveBatch($type, $batch, $database, $books);
    }

    $database->execute(
        'UPDATE catalogue_sync_runs SET status = \'done\', rows_processed = ?, finished_at = NOW() WHERE id = ?',
        [$processed, $runId]
    );

    echo "\nFinished: {$processed} {$type}.\n";
} catch (Throwable $error) {
    $database->execute(
        'UPDATE catalogue_sync_runs SET status = \'failed\', rows_processed = ?, error_message = ?, finished_at = NOW() WHERE id = ?',
        [$processed, $error->getMessage(), $runId]
    );

    fwrite(STDERR, "\nStopped after {$processed} rows: {$error->getMessage()}\n");
    exit(1);
}

/**
 * Save one batch inside a transaction (much faster than one commit per row).
 */
function saveBatch(string $type, array $records, Database $database, BookRepository $books): void
{
    $database->transaction(function () use ($type, $records, $database, $books): void {
        if ($type === 'authors') {
            foreach ($records as $record) {
                $books->upsertAuthor(OpenLibraryMapper::author($record));
            }

            return;
        }

        if ($type === 'works') {
            // Look up every author this batch mentions in one query
            $authorKeys = [];

            foreach ($records as $record) {
                array_push($authorKeys, ...OpenLibraryMapper::workAuthorKeys($record));
            }

            $authorIds = idsByKey($database, 'authors', array_unique($authorKeys));

            foreach ($records as $record) {
                $workId = $books->upsertWork(OpenLibraryMapper::work($record));

                foreach (OpenLibraryMapper::workAuthorKeys($record) as $position => $authorKey) {
                    if (isset($authorIds[$authorKey])) {
                        $books->linkAuthor($workId, $authorIds[$authorKey], $position + 1);
                    }
                }

                $books->linkSubjects($workId, OpenLibraryMapper::subjects($record));
            }

            return;
        }

        // Editions: find each one's work in a single query, skip any whose work we don't have
        $workKeys = array_filter(array_map([OpenLibraryMapper::class, 'editionWorkKey'], $records));
        $workIds = idsByKey($database, 'works', array_unique($workKeys));

        foreach ($records as $record) {
            $workKey = OpenLibraryMapper::editionWorkKey($record);

            if ($workKey !== null && isset($workIds[$workKey])) {
                $edition = OpenLibraryMapper::edition($record);
                $books->upsertEdition($workIds[$workKey], $edition);

                // Give works without a cover the first edition cover we see
                if ($edition['cover_id'] !== null) {
                    $database->execute(
                        'UPDATE works SET cover_id = ? WHERE id = ? AND cover_id IS NULL',
                        [$edition['cover_id'], $workIds[$workKey]]
                    );
                }
            }
        }
    });
}

/**
 * Map Open Library keys to our ids for one table: ['OL1A' => 42, ...]
 */
function idsByKey(Database $database, string $table, array $keys): array
{
    if ($keys === []) {
        return [];
    }

    // $table is only ever 'authors' or 'works', never user input
    $rows = $database->fetchAll(
        'SELECT id, ol_key FROM ' . $table . ' WHERE ol_key IN (' . Database::placeholders(count($keys)) . ')',
        array_values($keys)
    );

    return array_column($rows, 'id', 'ol_key');
}

function reportProgress(int $processed, float $startedAt): void
{
    $perSecond = (int) ($processed / max(1, microtime(true) - $startedAt));
    echo "\r" . number_format($processed) . ' rows (' . number_format($perSecond) . '/s)   ';
}
