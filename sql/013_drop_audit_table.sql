-- The audit trail now lives in a root-owned append-only file (paths.logs/audit.log).
-- Drop the old state-database table. See sql/010_audit_log.sql for its history.
DROP TABLE IF EXISTS audit_log;
