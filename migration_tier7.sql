-- Migration: Tier 7 -- extended student/teacher profile fields for an
-- existing database.
--
-- setup.sql already includes both for fresh installs. Run this once
-- against a database that predates them:
--
--   Get-Content migration_tier7.sql | mysql -u youruser -p automated_exam_portal
--
-- Safe to run more than once.
--
-- Design note: one companion table per role instead of bloating `users`
-- with a dozen mostly-role-specific nullable columns (a parent/admin row
-- would never use roll_number, a student row would never use employee_id,
-- etc.). `user_id` is both the primary key and the FK, enforcing the 1:1
-- relationship at the schema level.
--
-- Requires migration_tier5.sql (departments) to have been run first --
-- teacher_profiles.department_id references it.

USE automated_exam_portal;

CREATE TABLE IF NOT EXISTS `student_profiles` (
  `user_id` int(11) NOT NULL,
  `roll_number` varchar(30) DEFAULT NULL,
  `registration_number` varchar(30) DEFAULT NULL,
  `batch` varchar(30) DEFAULT NULL COMMENT 'e.g. "2023-2027"',
  `admission_year` year(4) DEFAULT NULL,
  `gender` enum('male','female','other','prefer_not_to_say') DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `guardian_name` varchar(100) DEFAULT NULL,
  `guardian_phone` varchar(20) DEFAULT NULL,
  `current_status` enum('active','on_leave','graduated','suspended') NOT NULL DEFAULT 'active',
  PRIMARY KEY (`user_id`),
  CONSTRAINT `student_profiles_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `teacher_profiles` (
  `user_id` int(11) NOT NULL,
  `employee_id` varchar(30) DEFAULT NULL,
  `designation` varchar(100) DEFAULT NULL COMMENT 'e.g. "Assistant Professor"',
  `department_id` int(11) DEFAULT NULL,
  `office_hours` varchar(150) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  KEY `idx_department_id` (`department_id`),
  CONSTRAINT `teacher_profiles_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `teacher_profiles_ibfk_2` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
