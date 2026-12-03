<?php

declare(strict_types=1);

/**
 * Matches waiting Goodreads imports from the command line.
 *
 * The import page normally does this itself while the reader watches.
 * Run this from cron as a backup, so imports still finish if someone
 * closes the tab halfway:
 *
 *   * * * * * php /path/to/burrow/scripts/process-imports.php
 */

use Burrow\Core\App;
use Burrow\Repositories\ImportRepository;
use Burrow\Services\GoodreadsImporter;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(require dirname(__DIR__) . '/config/config.php');
date_default_timezone_set($app->config['timezone'] ?? 'UTC');

$imports = new ImportRepository($app->db());
$importer = new GoodreadsImporter($app->db(), $app->openLibrary());

foreach ($imports->unfinished(5) as $import) {
    $imports->setStatus($import['id'], 'processing');

    // Keep going until every row has been looked at
    while ($importer->processBatch($import['id'], 50) > 0) {
        echo '.';
    }

    $imports->setStatus($import['id'], 'needs_review');
    echo "\nImport #{$import['id']} is ready for review.\n";
}
