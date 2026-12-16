-- Stored plugin and theme lists and a cache of wordpress.org versions. Applied by `siteanvil db:migrate`. Do not edit after release.

CREATE TABLE IF NOT EXISTS site_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    instance_id INT UNSIGNED NOT NULL,
    site_slug VARCHAR(64) NOT NULL,
    kind ENUM('plugin','theme') NOT NULL,
    name VARCHAR(100) NOT NULL,
    title VARCHAR(190) NOT NULL DEFAULT '',
    status VARCHAR(32) NOT NULL DEFAULT '',
    installed_version VARCHAR(64) NOT NULL DEFAULT '',
    latest_version VARCHAR(64) NULL,
    update_available TINYINT(1) NOT NULL DEFAULT 0,
    scanned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_site_item (instance_id, kind, name),
    KEY idx_kind_name (kind, name),
    CONSTRAINT fk_site_items_instance FOREIGN KEY (instance_id) REFERENCES instances (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS repo_versions (
    kind ENUM('plugin','theme') NOT NULL,
    name VARCHAR(100) NOT NULL,
    version VARCHAR(64) NULL,
    checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (kind, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
