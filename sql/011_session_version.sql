-- Session version per user. A password change increases it, so old sessions stop.
-- Applied by `siteanvil db:migrate`.

ALTER TABLE users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 0;
