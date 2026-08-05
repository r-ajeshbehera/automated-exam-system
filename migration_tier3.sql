-- Migration: Tier 3 additions for an existing database.
--
-- setup.sql already includes this for fresh installs. Run this once against
-- a database that predates it:
--
--   mysql -u youruser -p automated_exam_portal < migration_tier3.sql
--
-- On Windows PowerShell, use:
--   Get-Content migration_tier3.sql | mysql -u youruser -p automated_exam_portal
--
-- Safe to run more than once (checks INFORMATION_SCHEMA before altering).

USE automated_exam_portal;

-- questions.deleted_at: soft-delete flag.
--
-- Previously, deleting a question via teacher/delete_question.php ran a hard
-- `DELETE FROM questions ...`. Because exam_questions.question_id and
-- student_answers.question_id both have ON DELETE CASCADE back to
-- `questions`, that silently deleted the question from any exam it was
-- assigned to as well -- including exams students had already taken and
-- been graded on, destroying their recorded answers/marks along with it.
--
-- Fix: a question that has ever been assigned to an exam (exam_id set,
-- present in exam_questions, or has any student_answers rows) is now
-- soft-deleted instead -- `deleted_at` is set, and it disappears from the
-- teacher's question bank / "assign more questions" list, but the row
-- itself and everything that references it is left completely alone, so
-- exams and already-graded results are unaffected. A question that was
-- never used anywhere is still hard-deleted, since nothing depends on it.
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'questions' AND COLUMN_NAME = 'deleted_at'
);
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE `questions` ADD COLUMN `deleted_at` TIMESTAMP NULL DEFAULT NULL COMMENT ''Soft-delete: hidden from the question bank but kept intact for any exam/answer that already references it'' AFTER `max_marks`, ADD KEY `idx_deleted_at` (`deleted_at`)',
    'SELECT ''questions.deleted_at already exists, skipping'''
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
