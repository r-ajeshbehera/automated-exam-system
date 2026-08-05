-- Migration: Tier 8 -- HOD exam-approval workflow, examiner result-approval
-- workflow, and extended student profile fields, for an existing database.
--
-- setup.sql already includes all of this for fresh installs. Run this once
-- against a database that predates it:
--
--   Get-Content migration_tier8.sql | docker compose exec -T db mysql -u root -p"yourpassword" automated_exam_portal
--
-- Safe to run more than once (every change is guarded by an
-- information_schema check).
--
-- Design notes:
-- - Every new column defaults to the value that reproduces today's
--   behavior exactly (approval_status='not_required',
--   requires_examiner_review=0, result_approval_status='not_required') --
--   an un-migrated *feature* (HOD/examiner approval simply never
--   triggering) is a much smaller problem than a migration that changes
--   behavior for exams/results that already exist.
-- - HOD exam approval is gated on a subject having a department with an
--   assigned HOD (see admin/manage_departments.php, migration_tier5.sql) --
--   there's no separate opt-in flag for it, unlike examiner review, because
--   a subject/department is either HOD-owned or it isn't.
-- - Examiner result review is opt-in per exam (`requires_examiner_review`)
--   since there's no equivalent "owning examiner" concept in the academic
--   hierarchy -- a teacher explicitly asks for a second look before
--   students see their marks.

USE automated_exam_portal;

-- --------------------------------------------------------
-- exams: HOD approval-before-publish gate
-- --------------------------------------------------------
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams' AND COLUMN_NAME = 'approval_status'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `exams` ADD COLUMN `approval_status` ENUM('not_required','pending','approved','rejected') NOT NULL DEFAULT 'not_required' COMMENT 'Set to pending when the exam''s subject has an assigned HOD; publishing then waits on hod/approve_exams.php' AFTER `status`, ADD KEY `idx_approval_status` (`approval_status`)",
    "SELECT 'exams.approval_status already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams' AND COLUMN_NAME = 'approved_by'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `exams` ADD COLUMN `approved_by` INT(11) DEFAULT NULL AFTER `approval_status`, ADD CONSTRAINT `exams_ibfk_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL",
    "SELECT 'exams.approved_by already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams' AND COLUMN_NAME = 'approved_at'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `exams` ADD COLUMN `approved_at` TIMESTAMP NULL DEFAULT NULL AFTER `approved_by`",
    "SELECT 'exams.approved_at already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams' AND COLUMN_NAME = 'rejection_reason'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `exams` ADD COLUMN `rejection_reason` VARCHAR(255) DEFAULT NULL AFTER `approved_at`",
    "SELECT 'exams.rejection_reason already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- --------------------------------------------------------
-- exams: opt-in examiner review-before-visible gate
-- --------------------------------------------------------
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams' AND COLUMN_NAME = 'requires_examiner_review'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `exams` ADD COLUMN `requires_examiner_review` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Teacher opt-in: a graded submission is hidden from the student until an examiner approves it on examiner/review_results.php' AFTER `rejection_reason`",
    "SELECT 'exams.requires_examiner_review already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- --------------------------------------------------------
-- exam_submissions: examiner result-approval status
-- --------------------------------------------------------
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_submissions' AND COLUMN_NAME = 'result_approval_status'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `exam_submissions` ADD COLUMN `result_approval_status` ENUM('not_required','pending','approved','rejected') NOT NULL DEFAULT 'not_required' AFTER `status`, ADD KEY `idx_result_approval_status` (`result_approval_status`)",
    "SELECT 'exam_submissions.result_approval_status already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_submissions' AND COLUMN_NAME = 'result_approved_by'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `exam_submissions` ADD COLUMN `result_approved_by` INT(11) DEFAULT NULL AFTER `result_approval_status`, ADD CONSTRAINT `exam_submissions_ibfk_approved_by` FOREIGN KEY (`result_approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL",
    "SELECT 'exam_submissions.result_approved_by already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_submissions' AND COLUMN_NAME = 'result_approved_at'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `exam_submissions` ADD COLUMN `result_approved_at` TIMESTAMP NULL DEFAULT NULL AFTER `result_approved_by`",
    "SELECT 'exam_submissions.result_approved_at already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_submissions' AND COLUMN_NAME = 'result_rejection_reason'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `exam_submissions` ADD COLUMN `result_rejection_reason` VARCHAR(255) DEFAULT NULL AFTER `result_approved_at`",
    "SELECT 'exam_submissions.result_rejection_reason already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- --------------------------------------------------------
-- student_profiles: blood group + emergency contact
-- --------------------------------------------------------
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_profiles' AND COLUMN_NAME = 'blood_group'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `student_profiles` ADD COLUMN `blood_group` VARCHAR(5) DEFAULT NULL AFTER `guardian_phone`",
    "SELECT 'student_profiles.blood_group already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_profiles' AND COLUMN_NAME = 'emergency_contact_name'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `student_profiles` ADD COLUMN `emergency_contact_name` VARCHAR(100) DEFAULT NULL AFTER `blood_group`",
    "SELECT 'student_profiles.emergency_contact_name already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_profiles' AND COLUMN_NAME = 'emergency_contact_phone'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE `student_profiles` ADD COLUMN `emergency_contact_phone` VARCHAR(20) DEFAULT NULL AFTER `emergency_contact_name`",
    "SELECT 'student_profiles.emergency_contact_phone already exists, skipping'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Note: this file requires `subjects`/`departments` (migration_tier5.sql)
-- and `student_profiles` (migration_tier7.sql) to already exist for the
-- HOD-approval join and the profile columns respectively. Run those first
-- if you haven't already.
