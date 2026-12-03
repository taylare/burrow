<?php

declare(strict_types=1);

/**
 * Loads the built-in themes from the themes/ folder into the database.
 * Safe to run again after editing a theme file: it updates in place.
 *
 * Usage: php scripts/install-themes.php
 */

use Burrow\Core\Database;
use Burrow\Repositories\ThemeRepository;
use Burrow\Services\ThemeOptions;
use Burrow\Services\ThemeRenderer;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = require dirname(__DIR__) . '/config/config.php';
$themes = new ThemeRepository(new Database($config['database']));
$renderer = new ThemeRenderer();

// slug => [name, description]. The slug matches the file name in themes/.
$builtInThemes = [
    'meadow' => ['Meadow', 'Soft sage and cream with rounded cards. The cosy default.'],
    'pressed-flowers' => ['Pressed Flowers', 'Polaroid covers taped to ruled paper, with handwritten headings.'],
    'firefly-pond' => ['Firefly Pond', 'A dusky pond with drifting fireflies and glowing lily-pad shelves.'],
];

foreach ($builtInThemes as $slug => [$name, $description]) {
    $source = file_get_contents(dirname(__DIR__) . '/themes/' . $slug . '.twig');
    $error = $renderer->validate($source);

    if ($error !== null) {
        echo "Skipped {$name}: {$error}\n";
        continue;
    }

    $themes->upsertBuiltIn($slug, $name, $description, $source, ThemeOptions::parse($source));
    echo "Installed {$name}\n";
}
