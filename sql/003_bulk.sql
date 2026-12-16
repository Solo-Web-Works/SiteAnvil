-- Bulk plugin and theme runs. Applied by `siteanvil db:migrate`. Do not edit after release.

CREATE TABLE IF NOT EXISTS bulk_runs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('plugin','theme') NOT NULL,
    action VARCHAR(16) NOT NULL,
    items JSON NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bulk_results (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    run_id INT UNSIGNED NOT NULL,
    instance_id INT UNSIGNED NULL,
    site_slug VARCHAR(64) NOT NULL,
    job_id INT UNSIGNED NULL,
    item VARCHAR(100) NOT NULL,
    status ENUM('queued','ok','error') NOT NULL DEFAULT 'queued',
    error TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_run (run_id),
    KEY idx_run_site (run_id, site_slug),
    CONSTRAINT fk_bulk_results_run FOREIGN KEY (run_id) REFERENCES bulk_runs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
