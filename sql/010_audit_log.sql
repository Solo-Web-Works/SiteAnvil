-- Append-only audit trail for sign-in, account, plugin, job and Adminer events.
-- Applied by `siteanvil db:migrate`. The web database login can only INSERT rows.

CREATE TABLE IF NOT EXISTS audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actor VARCHAR(128) NOT NULL DEFAULT '',
    ip VARCHAR(45) NOT NULL DEFAULT '',
    action VARCHAR(64) NOT NULL,
    target VARCHAR(191) NOT NULL DEFAULT '',
    result VARCHAR(16) NOT NULL DEFAULT 'ok',
    detail VARCHAR(255) NOT NULL DEFAULT '',
    KEY idx_audit_time (created_at),
    KEY idx_audit_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
