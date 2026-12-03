-- =====================================================================
-- Burrow: database schema (MySQL 8.0+)
--
-- Sections:
--   1. Catalogue     Open Library data: works, editions, authors, subjects
--   2. Users         accounts and follows
--   3. Reading data  shelves, statuses, ratings, reviews, re-reads
--   4. Themes        Tumblr-style profile templates and per-user options
--   5. Imports       Goodreads CSV import jobs and their row-by-row matches
--
-- Conventions:
--   - utf8mb4 everywhere so emoji and non-Latin titles store correctly
--   - ol_key holds the Open Library key (e.g. "OL27258W") so monthly
--     dump imports can upsert rows instead of duplicating them
--   - Dates from Open Library are free text ("c. 1965", "May 2001"),
--     so they are stored as VARCHAR plus a parsed year where useful
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- 1. CATALOGUE
-- ---------------------------------------------------------------------

-- An author as Open Library knows them.
CREATE TABLE authors (
    id              INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    ol_key          VARCHAR(20)      NOT NULL,              -- e.g. OL23919A
    name            VARCHAR(255)     NOT NULL,
    bio             TEXT             NULL,
    birth_date      VARCHAR(50)      NULL,                  -- free text from OL
    death_date      VARCHAR(50)      NULL,
    photo_id        INT UNSIGNED     NULL,                  -- OL covers API photo id
    created_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_authors_ol_key (ol_key),
    KEY idx_authors_name (name),
    FULLTEXT KEY ft_authors_name (name)                      -- lets search find books by author
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A work is the book itself ("Dune"), independent of any printing.
-- Shelves, ratings and reviews attach here so all editions share them.
CREATE TABLE works (
    id                  INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    ol_key              VARCHAR(20)       NOT NULL,          -- e.g. OL893415W
    title               VARCHAR(500)      NOT NULL,
    subtitle            VARCHAR(500)      NULL,
    description         TEXT              NULL,
    first_publish_year  SMALLINT          NULL,
    cover_id            INT UNSIGNED      NULL,              -- OL covers API id
    -- Cached aggregates, recalculated by a job so book pages stay fast
    ratings_count       INT UNSIGNED      NOT NULL DEFAULT 0,
    ratings_average     DECIMAL(3, 2)     NULL,
    created_at          DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_works_ol_key (ol_key),
    -- Fallback search only; the main search runs through Meilisearch/Typesense
    FULLTEXT KEY ft_works_title (title, subtitle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Many-to-many: a work can have several authors, in credited order.
CREATE TABLE work_authors (
    work_id     INT UNSIGNED     NOT NULL,
    author_id   INT UNSIGNED     NOT NULL,
    position    TINYINT UNSIGNED NOT NULL DEFAULT 1,           -- 1 = first credited
    PRIMARY KEY (work_id, author_id),
    KEY idx_work_authors_author (author_id),
    CONSTRAINT fk_work_authors_work   FOREIGN KEY (work_id)   REFERENCES works (id)   ON DELETE CASCADE,
    CONSTRAINT fk_work_authors_author FOREIGN KEY (author_id) REFERENCES authors (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An edition is one specific printing: paperback, ebook, translation, etc.
-- ISBNs live here, which is what the Goodreads importer matches against.
CREATE TABLE editions (
    id              INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    ol_key          VARCHAR(20)      NOT NULL,               -- e.g. OL7353617M
    work_id         INT UNSIGNED     NOT NULL,
    title           VARCHAR(500)     NOT NULL,
    isbn_10         CHAR(10)         NULL,
    isbn_13         CHAR(13)         NULL,
    publisher       VARCHAR(255)     NULL,
    publish_date    VARCHAR(50)      NULL,                   -- free text from OL
    page_count      SMALLINT UNSIGNED NULL,
    physical_format VARCHAR(50)      NULL,                   -- Paperback, Hardcover, ebook
    language_code   CHAR(3)          NULL,                   -- MARC code, e.g. eng
    cover_id        INT UNSIGNED     NULL,
    created_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_editions_ol_key (ol_key),
    KEY idx_editions_work (work_id),
    KEY idx_editions_isbn_13 (isbn_13),
    KEY idx_editions_isbn_10 (isbn_10),
    CONSTRAINT fk_editions_work FOREIGN KEY (work_id) REFERENCES works (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Genres/topics from Open Library, used for browsing and recommendations.
CREATE TABLE subjects (
    id      INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    name    VARCHAR(255)  NOT NULL,
    slug    VARCHAR(255)  NOT NULL,                          -- URL-safe version of name
    PRIMARY KEY (id),
    UNIQUE KEY uq_subjects_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE work_subjects (
    work_id     INT UNSIGNED NOT NULL,
    subject_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (work_id, subject_id),
    KEY idx_work_subjects_subject (subject_id),
    CONSTRAINT fk_work_subjects_work    FOREIGN KEY (work_id)    REFERENCES works (id)    ON DELETE CASCADE,
    CONSTRAINT fk_work_subjects_subject FOREIGN KEY (subject_id) REFERENCES subjects (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Log of each monthly Open Library dump import, for debugging and resuming.
CREATE TABLE catalogue_sync_runs (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    dump_type       ENUM('authors', 'works', 'editions') NOT NULL,
    dump_date       DATE          NOT NULL,                  -- date printed on the dump file
    status          ENUM('running', 'done', 'failed') NOT NULL DEFAULT 'running',
    rows_processed  INT UNSIGNED  NOT NULL DEFAULT 0,
    error_message   TEXT          NULL,
    started_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at     DATETIME      NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. USERS
-- ---------------------------------------------------------------------

CREATE TABLE users (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    username            VARCHAR(30)   NOT NULL,              -- also the profile subdomain
    email               VARCHAR(255)  NOT NULL,
    password_hash       VARCHAR(255)  NOT NULL,              -- password_hash() output
    display_name        VARCHAR(100)  NULL,
    bio                 TEXT          NULL,                  -- run through HTML Purifier on save
    avatar_path         VARCHAR(255)  NULL,
    email_verified_at   DATETIME      NULL,
    created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per "A follows B".
CREATE TABLE follows (
    follower_id     INT UNSIGNED NOT NULL,
    followee_id     INT UNSIGNED NOT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (follower_id, followee_id),
    KEY idx_follows_followee (followee_id),                  -- "who follows me" lookups
    CONSTRAINT fk_follows_follower FOREIGN KEY (follower_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_follows_followee FOREIGN KEY (followee_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. READING DATA
-- ---------------------------------------------------------------------

-- A user's relationship with one work: status, rating and review.
-- One row per user per work, matching Goodreads' "exclusive shelf" idea.
CREATE TABLE user_books (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    user_id             INT UNSIGNED  NOT NULL,
    work_id             INT UNSIGNED  NOT NULL,
    edition_id          INT UNSIGNED  NULL,                  -- the copy they own/read, optional
    status              ENUM('want_to_read', 'currently_reading', 'read', 'did_not_finish')
                                      NOT NULL DEFAULT 'want_to_read',
    -- Stored as half-stars x2 (1 to 10) so 3.5 stars is possible later
    rating_half_stars   TINYINT UNSIGNED NULL,
    is_owned            TINYINT(1)    NOT NULL DEFAULT 0,
    review_body         TEXT          NULL,                  -- sanitised HTML
    review_has_spoilers TINYINT(1)    NOT NULL DEFAULT 0,
    review_updated_at   DATETIME      NULL,
    created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_books_user_work (user_id, work_id),
    KEY idx_user_books_work (work_id),                       -- "who has read this" lookups
    KEY idx_user_books_user_status (user_id, status),        -- profile shelf queries
    CONSTRAINT fk_user_books_user    FOREIGN KEY (user_id)    REFERENCES users (id)    ON DELETE CASCADE,
    CONSTRAINT fk_user_books_work    FOREIGN KEY (work_id)    REFERENCES works (id)    ON DELETE CASCADE,
    CONSTRAINT fk_user_books_edition FOREIGN KEY (edition_id) REFERENCES editions (id) ON DELETE SET NULL,
    CONSTRAINT chk_user_books_rating CHECK (rating_half_stars IS NULL OR rating_half_stars BETWEEN 1 AND 10)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each time a user reads a book, so re-reads keep their own dates.
CREATE TABLE user_book_reads (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_book_id    INT UNSIGNED NOT NULL,
    started_on      DATE         NULL,
    finished_on     DATE         NULL,
    PRIMARY KEY (id),
    KEY idx_user_book_reads_user_book (user_book_id),
    KEY idx_user_book_reads_finished (finished_on),          -- yearly reading challenge counts
    CONSTRAINT fk_user_book_reads_user_book FOREIGN KEY (user_book_id) REFERENCES user_books (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom shelves ("favourites", "beach reads"). Work like tags:
-- a book can sit on many custom shelves alongside its status.
CREATE TABLE shelves (
    id          INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED      NOT NULL,
    name        VARCHAR(100)      NOT NULL,
    slug        VARCHAR(100)      NOT NULL,                  -- used in theme tags: shelves.favourites
    position    SMALLINT UNSIGNED NOT NULL DEFAULT 0,        -- display order on profile
    created_at  DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_shelves_user_slug (user_id, slug),
    CONSTRAINT fk_shelves_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_book_shelves (
    user_book_id    INT UNSIGNED NOT NULL,
    shelf_id        INT UNSIGNED NOT NULL,
    added_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_book_id, shelf_id),
    KEY idx_user_book_shelves_shelf (shelf_id),
    CONSTRAINT fk_ubs_user_book FOREIGN KEY (user_book_id) REFERENCES user_books (id) ON DELETE CASCADE,
    CONSTRAINT fk_ubs_shelf     FOREIGN KEY (shelf_id)     REFERENCES shelves (id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Comments left on someone's review.
CREATE TABLE review_comments (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_book_id    INT UNSIGNED NOT NULL,                   -- the review being commented on
    user_id         INT UNSIGNED NOT NULL,                   -- the commenter
    body            TEXT         NOT NULL,                   -- sanitised HTML
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_review_comments_user_book (user_book_id),
    CONSTRAINT fk_review_comments_user_book FOREIGN KEY (user_book_id) REFERENCES user_books (id) ON DELETE CASCADE,
    CONSTRAINT fk_review_comments_user      FOREIGN KEY (user_id)      REFERENCES users (id)      ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 4. THEMES
-- ---------------------------------------------------------------------

-- A Twig template a user wrote. Public themes appear in the theme gallery
-- and can be installed by anyone.
CREATE TABLE themes (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    author_user_id      INT UNSIGNED  NULL,                  -- NULL = built-in starter theme
    name                VARCHAR(100)  NOT NULL,
    description         VARCHAR(500)  NULL,
    slug                VARCHAR(100)  NULL,                  -- set for built-in themes, e.g. 'meadow'
    forked_from_id      INT UNSIGNED  NULL,                  -- the theme this copy started from
    template_source     MEDIUMTEXT    NOT NULL,              -- published Twig + HTML + <meta> options
    draft_source        MEDIUMTEXT    NULL,                  -- unpublished edits shown in the preview
    -- <meta name="color:..."> etc. parsed out on save, so the settings
    -- panel can be built without re-parsing the template each time
    option_definitions  JSON          NULL,
    is_public           TINYINT(1)    NOT NULL DEFAULT 0,
    install_count       INT UNSIGNED  NOT NULL DEFAULT 0,
    created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_themes_slug (slug),
    KEY idx_themes_public (is_public, install_count),        -- gallery sorted by popularity
    CONSTRAINT fk_themes_author FOREIGN KEY (author_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which theme a user's profile uses, plus their chosen option values.
CREATE TABLE user_theme_settings (
    user_id         INT UNSIGNED NOT NULL,
    theme_id        INT UNSIGNED NOT NULL,
    option_values   JSON         NULL,                       -- {"color:Background": "#f6efe4", ...}
    custom_css      MEDIUMTEXT   NULL,                       -- extra CSS layered on top
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    KEY idx_user_theme_settings_theme (theme_id),
    CONSTRAINT fk_uts_user  FOREIGN KEY (user_id)  REFERENCES users (id)  ON DELETE CASCADE,
    CONSTRAINT fk_uts_theme FOREIGN KEY (theme_id) REFERENCES themes (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. GOODREADS IMPORTS
-- ---------------------------------------------------------------------

-- One uploaded goodreads_library_export.csv and its progress.
CREATE TABLE goodreads_imports (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED  NOT NULL,
    original_name   VARCHAR(255)  NOT NULL,
    status          ENUM('queued', 'processing', 'needs_review', 'done', 'failed')
                                  NOT NULL DEFAULT 'queued',
    total_rows      INT UNSIGNED  NOT NULL DEFAULT 0,
    matched_rows    INT UNSIGNED  NOT NULL DEFAULT 0,
    unmatched_rows  INT UNSIGNED  NOT NULL DEFAULT 0,
    error_message   TEXT          NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at     DATETIME      NULL,
    PRIMARY KEY (id),
    KEY idx_goodreads_imports_user (user_id),
    CONSTRAINT fk_goodreads_imports_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every CSV row, kept until the user finishes the review screen.
-- Columns mirror the Goodreads export so nothing is lost before matching.
CREATE TABLE goodreads_import_rows (
    id                  INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    import_id           INT UNSIGNED  NOT NULL,
    csv_line            INT UNSIGNED  NOT NULL,              -- line in the CSV (ROW_NUMBER is reserved in MySQL 8)
    goodreads_book_id   VARCHAR(20)   NULL,
    title               VARCHAR(500)  NOT NULL,
    author              VARCHAR(255)  NULL,
    isbn_10             CHAR(10)      NULL,                  -- cleaned of Goodreads' ="..." wrapping
    isbn_13             CHAR(13)      NULL,
    exclusive_shelf     VARCHAR(50)   NULL,                  -- read / currently-reading / to-read
    bookshelves         VARCHAR(1000) NULL,                  -- comma-separated custom shelves
    my_rating           TINYINT UNSIGNED NULL,               -- 0 in the CSV means unrated
    date_read           DATE          NULL,
    date_added          DATE          NULL,
    my_review           TEXT          NULL,
    read_count          TINYINT UNSIGNED NULL,
    owned_copies        TINYINT UNSIGNED NULL,
    -- Matching outcome
    match_status        ENUM('pending', 'matched_isbn', 'matched_fuzzy', 'unmatched', 'confirmed', 'skipped')
                                      NOT NULL DEFAULT 'pending',
    match_confidence    DECIMAL(4, 3) NULL,                  -- 0.000 to 1.000 for fuzzy matches
    matched_work_id     INT UNSIGNED  NULL,
    matched_edition_id  INT UNSIGNED  NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gir_import_line (import_id, csv_line),
    KEY idx_gir_import_status (import_id, match_status),     -- review screen query
    CONSTRAINT fk_gir_import  FOREIGN KEY (import_id)          REFERENCES goodreads_imports (id) ON DELETE CASCADE,
    CONSTRAINT fk_gir_work    FOREIGN KEY (matched_work_id)    REFERENCES works (id)    ON DELETE SET NULL,
    CONSTRAINT fk_gir_edition FOREIGN KEY (matched_edition_id) REFERENCES editions (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
