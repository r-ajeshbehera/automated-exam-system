-- Migration: Tier 5 -- academic hierarchy (Department > Semester > Subject
-- > Chapter) for an existing database.
--
-- setup.sql already includes all of this for fresh installs. Run this once
-- against a database that predates it:
--
--   Get-Content migration_tier5.sql | mysql -u youruser -p automated_exam_portal
--
-- Safe to run more than once.
--
-- Design note: every link from an *existing* table (classes, exams,
-- questions) into this new hierarchy is a nullable column, not a required
-- one -- an exam with no subject_id, a class with no department_id, etc.
-- all keep working exactly as before. This hierarchy is additive
-- organization on top of the existing exam engine, not a replacement for
-- it.

USE automated_exam_portal;

CREATE TABLE IF NOT EXISTS `departments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL COMMENT 'e.g. "Computer Science"',
  `hod_id` int(11) DEFAULT NULL COMMENT 'users.id of the HOD role account heading this department; NULL if unassigned',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_name` (`name`),
  KEY `idx_hod_id` (`hod_id`),
  CONSTRAINT `departments_ibfk_1` FOREIGN KEY (`hod_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `semesters` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL COMMENT 'e.g. "6th Semester" -- generic, not department-scoped',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `semesters` (`name`, `sort_order`) VALUES
('1st Semester', 1), ('2nd Semester', 2), ('3rd Semester', 3), ('4th Semester', 4),
('5th Semester', 5), ('6th Semester', 6), ('7th Semester', 7), ('8th Semester', 8);

CREATE TABLE IF NOT EXISTS `subjects` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL COMMENT 'e.g. "Java Programming"',
  `code` varchar(20) DEFAULT NULL COMMENT 'e.g. "CS601", optional',
  `department_id` int(11) NOT NULL,
  `semester_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_department_id` (`department_id`),
  KEY `idx_semester_id` (`semester_id`),
  CONSTRAINT `subjects_ibfk_1` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `subjects_ibfk_2` FOREIGN KEY (`semester_id`) REFERENCES `semesters` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `chapters` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `subject_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL COMMENT 'e.g. "Collections Framework"',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_subject_id` (`subject_id`),
  CONSTRAINT `chapters_ibfk_1` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Link existing tables into the hierarchy -- all nullable, all additive.
SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'department_id');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE `classes` ADD COLUMN `department_id` int(11) DEFAULT NULL AFTER `academic_year`, ADD COLUMN `semester_id` int(11) DEFAULT NULL AFTER `department_id`, ADD KEY `idx_department_id` (`department_id`), ADD KEY `idx_semester_id` (`semester_id`), ADD CONSTRAINT `classes_ibfk_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL, ADD CONSTRAINT `classes_ibfk_sem` FOREIGN KEY (`semester_id`) REFERENCES `semesters` (`id`) ON DELETE SET NULL',
    'SELECT ''classes.department_id already exists, skipping'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams' AND COLUMN_NAME = 'subject_id');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE `exams` ADD COLUMN `subject_id` int(11) DEFAULT NULL AFTER `class_id`, ADD KEY `idx_subject_id` (`subject_id`), ADD CONSTRAINT `exams_ibfk_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON DELETE SET NULL',
    'SELECT ''exams.subject_id already exists, skipping'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'questions' AND COLUMN_NAME = 'chapter_id');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE `questions` ADD COLUMN `chapter_id` int(11) DEFAULT NULL AFTER `topic`, ADD KEY `idx_chapter_id` (`chapter_id`), ADD CONSTRAINT `questions_ibfk_chapter` FOREIGN KEY (`chapter_id`) REFERENCES `chapters` (`id`) ON DELETE SET NULL',
    'SELECT ''questions.chapter_id already exists, skipping'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
