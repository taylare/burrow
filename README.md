# Burrow

A cosy book tracking site, like Goodreads, where every reader can design their own page, like old-school Tumblr.

- **A vast library** built on [Open Library](https://openlibrary.org)'s free monthly data dumps (tens of millions of editions), with live lookups for anything missing.
- **Shelves, ratings, reviews and read dates**, custom shelves, comments, follows and a friends feed.
- **Custom profile pages** written in HTML/CSS with Twig tags, with Tumblr-style `<meta>` settings that become colour pickers and toggles in the editor.
- **Goodreads import** from the CSV export, matching by ISBN, then Open Library, then a fuzzy title + author search, with a review screen for anything uncertain.

Built with plain PHP 8.2+, MySQL 8 (or MariaDB 10.6+), MySQLi prepared statements, Twig and vanilla JavaScript. No framework, no build step.

## Getting started

```bash
composer install
cp config/config.example.php config/config.php    # then fill in your database details and app_key

mysql -u root -p -e "CREATE DATABASE burrow CHARACTER SET utf8mb4"
mysql -u root -p burrow < database/schema.sql

php scripts/install-themes.php      # loads the built-in profile themes
php scripts/seed-demo.php           # optional: demo books and two readers (tayla / milo, password123)

composer serve                      # http://localhost:8080
```

Profile pages are served at `http://{username}.profiles.localhost:8080`. Browsers send any `*.localhost` address to your own machine, so this works with no extra setup.

## Filling the library from Open Library

Download the authors, works and editions dumps from <https://openlibrary.org/developers/dumps> into `storage/dumps/`, then load them in this order:

```bash
php scripts/import-openlibrary.php authors  storage/dumps/ol_dump_authors_latest.txt.gz
php scripts/import-openlibrary.php works    storage/dumps/ol_dump_works_latest.txt.gz
php scripts/import-openlibrary.php editions storage/dumps/ol_dump_editions_latest.txt.gz
```

Add `--limit=50000` to try a small slice first. The full catalogue takes hours and a lot of disk space (allow 250 GB while loading). Re-running updates rows in place, so you can refresh monthly.

## How custom pages stay safe

Readers write real HTML, so their pages are kept well away from everyone's accounts:

1. **Separate site.** Profile pages live on a different domain (`profile_url_pattern` in the config, e.g. `*.burrowpages.com` in production). Login cookies belong to the main site only, so they're never sent there.
2. **Twig sandbox.** Templates can only use an allow-list of tags, filters and functions (`src/Services/ThemeRenderer.php`) and only see plain arrays of the owner's public data (`src/Services/ProfileContextBuilder.php`).
3. **Strict Content-Security-Policy.** Profile pages can't run scripts, submit forms, embed frames or load plugins, and are sandboxed in their own origin (`src/Controllers/ProfilePageController.php`). CSS animations still work.
4. **Cleaned text.** Reviews, comments and bios go through HTML Purifier before they're saved (`src/Services/HtmlSanitiser.php`).

The editor's preview loads the draft from the profile domain using a signed, expiring link (`src/Services/PreviewToken.php`), so it gets exactly the same protection as the live page.

## Going live

- Point both the main domain and a wildcard profile domain (`*.burrowpages.com`) at `public/`. `public/.htaccess` handles Apache routing and font headers.
- Use HTTPS for both, and set `environment` to `production`.
- Optionally run `php scripts/process-imports.php` from cron every minute, so Goodreads imports finish even if someone closes the tab.

## Project layout

```
config/          settings (config.php is git-ignored)
database/        schema.sql
public/          web root: index.php, CSS, JS, fonts
scripts/         command-line tools: imports, themes, demo data
src/Core/        database, routing, sessions, CSRF, views
src/Controllers/ one class per area of the site
src/Repositories/ all the SQL, grouped by table
src/Services/    Open Library, Goodreads import, themes, sanitising
templates/       the main site's Twig templates
themes/          built-in profile themes (Meadow, Pressed Flowers, Firefly Pond)
```

## Ideas for later

- Meilisearch or Typesense for faster, typo-tolerant search once the full catalogue is loaded
- Email verification, password reset and login rate limiting
- Reading challenges and yearly stats pages
- Optional JavaScript on profile pages (already isolated, so it's a policy change rather than a rebuild)

Fonts: Fraunces and Nunito, both under the SIL Open Font License (see `public/assets/fonts/`).
