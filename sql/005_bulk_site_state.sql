-- Bulk start and stop of sites. Applied by `siteanvil db:migrate`. Do not edit after release.

ALTER TABLE bulk_runs MODIFY kind ENUM('plugin','theme','site') NOT NULL;
