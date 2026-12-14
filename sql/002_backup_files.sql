-- M3: keep both backup files (file archive and database dump) and an optional label.

ALTER TABLE backups ADD COLUMN files_path VARCHAR(255) NOT NULL DEFAULT '' AFTER path;
ALTER TABLE backups ADD COLUMN db_path VARCHAR(255) NOT NULL DEFAULT '' AFTER files_path;
ALTER TABLE backups ADD COLUMN label VARCHAR(64) NOT NULL DEFAULT '' AFTER size_bytes;
