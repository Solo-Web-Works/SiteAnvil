-- Per-site PHP settings. Applied by `siteanvil db:migrate`. Do not edit after release.

ALTER TABLE instances ADD COLUMN php_settings JSON NULL AFTER notes;
