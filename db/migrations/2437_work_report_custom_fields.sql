-- MyÚčto.cz - vlastní textová pole řádků výkazu práce
-- Stabilní identifikátory hodnot, definice firmy a historický snímek popisků.
-- Migrace je idempotentní (IF NOT EXISTS).
SET NAMES utf8mb4;
ALTER TABLE work_report_items
  ADD COLUMN IF NOT EXISTS custom_text_1 VARCHAR(255) NULL DEFAULT NULL COMMENT 'Vlastní pole výkazu 1 (hodnota)',
  ADD COLUMN IF NOT EXISTS custom_text_2 VARCHAR(255) NULL DEFAULT NULL COMMENT 'Vlastní pole výkazu 2 (hodnota)',
  ADD COLUMN IF NOT EXISTS custom_text_3 VARCHAR(255) NULL DEFAULT NULL COMMENT 'Vlastní pole výkazu 3 (hodnota)';
ALTER TABLE supplier
  ADD COLUMN IF NOT EXISTS work_report_custom_fields JSON NULL COMMENT 'Definice vlastních textových polí výkazu';
ALTER TABLE work_reports
  ADD COLUMN IF NOT EXISTS custom_fields JSON NULL COMMENT 'Snímek definic vlastních polí vystaveného výkazu';
