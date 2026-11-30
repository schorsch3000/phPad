-- The site's custom stylesheet (admin page /admin/style), one row per publish; the newest one is in use.
-- source: what the admin wrote, front matter (title) included; hash: of source, names the served file.
CREATE TABLE styles (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    source     TEXT    NOT NULL,
    hash       TEXT    NOT NULL,
    title      TEXT    NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX styles_hash ON styles (hash);
