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
    'pixel-pond' => ['Pixel Pond', '8-bit and cute: pixel fonts, chunky game-menu borders and a hopping pixel frog.'],
    'y2k-dream' => ['Y2K Dream', 'Holographic shimmer, chrome lettering, glossy bubbles and a scrolling ticker.'],
    'mythical-grove' => ['Mythical Grove', 'An enchanted library at night: parchment scrolls, gilded tomes and fairy lights.'],
    'strawberry-milk' => ['Strawberry Milk', 'Kawaii picnic: pink gingham, doily cards, a bouncing strawberry and floating hearts.'],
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
