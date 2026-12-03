<?php

/**
 * Copy this file to config/config.php and fill in your own values.
 * config.php is git-ignored so real passwords never get committed.
 */

return [
    // 'development' shows full error pages; anything else shows a friendly error
    'environment' => 'development',

    // Used for "today" on the dashboard and yearly reading counts
    'timezone' => 'Australia/Sydney',

    // Long random string used to sign theme preview links.
    // Generate one with: php -r "echo bin2hex(random_bytes(32));"
    'app_key' => 'change-me-to-a-long-random-string',

    // Where the main site lives (logins, shelves, settings)
    'app_url' => 'http://localhost:8080',

    /*
     * Where custom profile pages live. This MUST be a different site from
     * app_url so code in a user's theme can never read login cookies.
     *
     * Use {username} where the username goes. For local development,
     * browsers send anything ending in .localhost to your own machine,
     * so no hosts-file changes are needed.
     *
     * Production example: 'https://{username}.burrowpages.com'
     */
    'profile_url_pattern' => 'http://{username}.profiles.localhost:8080',

    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'burrow',
        'user' => 'burrow',
        'password' => 'secret',
    ],

    'open_library' => [
        // When a book isn't in the local catalogue, look it up on the live
        // Open Library API and save it. Turn off to stay fully offline.
        'api_enabled' => true,

        // Open Library asks API users to identify themselves with contact info
        'user_agent' => 'Burrow/0.1 (you@example.com)',
    ],
];
