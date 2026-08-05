-- Migration: add pass/fail grading support to an existing database.
--
-- setup.sql already includes this column for fresh installs. Run this file
-- once against an existing database that was created before grading (My
-- Results / view_results grade + pass-fail badges) was added:
--
--   mysql -u youruser -p automated_exam_portal < migration_pass_percentage.sql
--
-- Safe to run more than once -- the column add is guarded by a check
-- against information_schema so it won't error on a second run.

USE automated_exam_portal;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'exams'
      AND COLUMN_NAME = 'pass_percentage'
);

SET @sql = IF(
    @col_exists = 0,
    'ALTER TABLE exams ADD COLUMN pass_percentage TINYINT UNSIGNED NOT NULL DEFAULT 40 COMMENT ''Minimum score % a student needs to be marked Pass on results pages'' AFTER duration_minutes',
    'SELECT ''pass_percentage already exists, skipping'' AS status'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
