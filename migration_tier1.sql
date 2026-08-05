-- Migration: Tier 1 features for an existing database.
--
-- setup.sql already includes all of this for fresh installs. Run this file
-- once against an existing database that predates Tier 1 (manual grading of
-- text answers, classes/sections + roster import, parent accounts, exam
-- integrity autosave/randomization, notifications, password reset):
--
--   mysql -u youruser -p automated_exam_portal < migration_tier1.sql
--
-- Safe to run more than once -- every change is guarded by an
-- information_schema check (same pattern as migration_pass_percentage.sql)
-- so re-running it just prints "already exists, skipping" for anything
-- already applied.

USE automated_exam_portal;

-- --------------------------------------------------------
-- classes
-- --------------------------------------------------------
CREATE TABLE IF NOT EXISTS `classes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL COMMENT 'e.g. "Grade 10 - A"',
  `academic_year` varchar(20) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_created_by` (`created_by`),
  CONSTRAINT `classes_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `class_teachers` (
  `class_id` int(11) NOT NULL,
  `teacher_id` int(11) NOT NULL,
  `assigned_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`class_id`,`teacher_id`),
  KEY `idx_teacher_id` (`teacher_id`),
  CONSTRAINT `class_teachers_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `class_teachers_ibfk_2` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `exam_integrity_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `submission_id` int(11) NOT NULL,
  `event_type` varchar(50) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_submission_id` (`submission_id`),
  CONSTRAINT `exam_integrity_events_ibfk_1` FOREIGN KEY (`submission_id`) REFERENCES `exam_submissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `parent_student_links` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `parent_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_parent_student` (`parent_id`,`student_id`),
  KEY `idx_student_id` (`student_id`),
  CONSTRAINT `parent_student_links_ibfk_1` FOREIGN KEY (`parent_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `parent_student_links_ibfk_2` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token_hash` varchar(255) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  CONSTRAINT `password_reset_tokens_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `type` varchar(50) NOT NULL,
  `message` varchar(255) NOT NULL,
  `link` varchar(255) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user_unread` (`user_id`,`is_read`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- users: role enum + class_id + must_change_password
-- --------------------------------------------------------
SET @role_has_parent = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'
      AND COLUMN_TYPE = "enum('admin','teacher','student','parent')"
);
SET @sql = IF(@role_has_parent = 0,
    "ALTER TABLE users MODIFY COLUMN role enum('admin','teacher','student','parent') NOT NULL",
    "SELECT 'users.role already includes parent, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'class_id'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE users ADD COLUMN class_id int(11) DEFAULT NULL COMMENT 'Student''s enrolled class/section' AFTER profile_photo, ADD KEY idx_class_id (class_id)",
    "SELECT 'users.class_id already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @fk_exists = (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND CONSTRAINT_NAME = 'users_ibfk_class'
);
SET @sql = IF(@fk_exists = 0,
    "ALTER TABLE users ADD CONSTRAINT users_ibfk_class FOREIGN KEY (class_id) REFERENCES classes (id) ON DELETE SET NULL",
    "SELECT 'users.class_id FK already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'must_change_password'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE users ADD COLUMN must_change_password tinyint(1) NOT NULL DEFAULT 0 AFTER class_id",
    "SELECT 'users.must_change_password already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- --------------------------------------------------------
-- exams: class_id
-- --------------------------------------------------------
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams' AND COLUMN_NAME = 'class_id'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE exams ADD COLUMN class_id int(11) DEFAULT NULL COMMENT 'NULL = visible to all students' AFTER pass_percentage, ADD KEY idx_class_id (class_id), ADD CONSTRAINT exams_ibfk_2 FOREIGN KEY (class_id) REFERENCES classes (id) ON DELETE SET NULL",
    "SELECT 'exams.class_id already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- --------------------------------------------------------
-- questions: max_marks
-- --------------------------------------------------------
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'questions' AND COLUMN_NAME = 'max_marks'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE questions ADD COLUMN max_marks decimal(6,2) NOT NULL DEFAULT 1.00 AFTER question_type",
    "SELECT 'questions.max_marks already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- --------------------------------------------------------
-- exam_submissions: status, started_at, question_order, nullable submitted_at
-- --------------------------------------------------------
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_submissions' AND COLUMN_NAME = 'status'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE exam_submissions ADD COLUMN status enum('in_progress','submitted','graded') NOT NULL DEFAULT 'submitted' AFTER student_id",
    "SELECT 'exam_submissions.status already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_submissions' AND COLUMN_NAME = 'started_at'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE exam_submissions ADD COLUMN started_at timestamp NULL DEFAULT NULL AFTER status",
    "SELECT 'exam_submissions.started_at already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_submissions' AND COLUMN_NAME = 'question_order'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE exam_submissions ADD COLUMN question_order text DEFAULT NULL AFTER submitted_at",
    "SELECT 'exam_submissions.question_order already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @submitted_at_nullable = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_submissions' AND COLUMN_NAME = 'submitted_at'
      AND IS_NULLABLE = 'YES'
);
SET @sql = IF(@submitted_at_nullable = 0,
    "ALTER TABLE exam_submissions MODIFY COLUMN submitted_at timestamp NULL DEFAULT NULL",
    "SELECT 'exam_submissions.submitted_at already nullable, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Enforces one attempt per student per exam at the DB level. NOTE: if any
-- existing installation somehow already has duplicate (exam_id, student_id)
-- rows, this ALTER will fail with a duplicate-key error -- resolve those
-- rows manually first (they'd indicate a pre-existing double-submission
-- bug worth investigating anyway).
SET @uq_exists = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_submissions' AND INDEX_NAME = 'uq_exam_student'
);
SET @sql = IF(@uq_exists = 0,
    "ALTER TABLE exam_submissions ADD UNIQUE KEY uq_exam_student (exam_id, student_id)",
    "SELECT 'exam_submissions unique key already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- --------------------------------------------------------
-- student_answers: text-answer + manual grading support
-- --------------------------------------------------------
SET @option_nullable = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_answers' AND COLUMN_NAME = 'selected_option_id'
      AND IS_NULLABLE = 'YES'
);
SET @sql = IF(@option_nullable = 0,
    "ALTER TABLE student_answers MODIFY COLUMN selected_option_id int(11) DEFAULT NULL",
    "SELECT 'student_answers.selected_option_id already nullable, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_answers' AND COLUMN_NAME = 'answer_text'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE student_answers ADD COLUMN answer_text text DEFAULT NULL AFTER selected_option_id",
    "SELECT 'student_answers.answer_text already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_answers' AND COLUMN_NAME = 'marks_obtained'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE student_answers ADD COLUMN marks_obtained decimal(6,2) DEFAULT NULL AFTER answer_text",
    "SELECT 'student_answers.marks_obtained already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_answers' AND COLUMN_NAME = 'teacher_feedback'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE student_answers ADD COLUMN teacher_feedback text DEFAULT NULL AFTER marks_obtained",
    "SELECT 'student_answers.teacher_feedback already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_answers' AND COLUMN_NAME = 'graded_by'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE student_answers ADD COLUMN graded_by int(11) DEFAULT NULL AFTER teacher_feedback, ADD KEY idx_graded_by (graded_by), ADD CONSTRAINT student_answers_ibfk_4 FOREIGN KEY (graded_by) REFERENCES users (id) ON DELETE SET NULL",
    "SELECT 'student_answers.graded_by already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_answers' AND COLUMN_NAME = 'graded_at'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE student_answers ADD COLUMN graded_at timestamp NULL DEFAULT NULL AFTER graded_by",
    "SELECT 'student_answers.graded_at already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_answers' AND COLUMN_NAME = 'answered_at'
);
SET @sql = IF(@col_exists = 0,
    "ALTER TABLE student_answers ADD COLUMN answered_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp() AFTER graded_at",
    "SELECT 'student_answers.answered_at already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @uq_exists = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_answers' AND INDEX_NAME = 'uq_submission_question'
);
SET @sql = IF(@uq_exists = 0,
    "ALTER TABLE student_answers ADD UNIQUE KEY uq_submission_question (submission_id, question_id)",
    "SELECT 'student_answers unique key already exists, skipping' AS status"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
