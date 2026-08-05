-- Migration: Tier 4 -- formal RBAC (roles/permissions) + two new roles
-- (HOD, Examiner) for an existing database.
--
-- setup.sql already includes all of this for fresh installs. Run this once
-- against a database that predates it:
--
--   Get-Content migration_tier4.sql | mysql -u youruser -p automated_exam_portal
--
-- Safe to run more than once.
--
-- Design note: `users.role` (an ENUM) stays the source of truth for the
-- coarse "which pages can this account reach" checks throughout the app
-- (require_admin(), require_teacher(), etc. in includes/auth.php) -- that
-- code is exercised on every request and rewriting it to join out to a
-- roles table would be a much bigger, riskier change for little practical
-- benefit at this app's scale. What's added here is a *parallel*,
-- additive fine-grained permission system (roles/permissions/
-- role_permissions, joined by role name) used by the new user_can() helper
-- (includes/functions.php) for finer checks than "is this an admin"
-- (e.g. "can this admin configure security settings"), without touching
-- any of the existing route guards.

USE automated_exam_portal;

-- 1. Extend the role enum with the two new roles. MODIFY COLUMN keeps every
--    existing row's value (enum widening is safe; the enum ordinal for
--    'admin','teacher','student','parent' rows doesn't change).
ALTER TABLE `users`
  MODIFY COLUMN `role` ENUM('super_admin','admin','hod','teacher','examiner','student','parent') NOT NULL;

CREATE TABLE IF NOT EXISTS `roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(30) NOT NULL COMMENT 'Matches a users.role enum value',
  `description` varchar(150) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL COMMENT 'e.g. manage_departments, create_exams',
  `description` varchar(150) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `role_permissions` (
  `role_id` int(11) NOT NULL,
  `permission_id` int(11) NOT NULL,
  PRIMARY KEY (`role_id`,`permission_id`),
  CONSTRAINT `role_permissions_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `role_permissions_ibfk_2` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `roles` (`name`, `description`) VALUES
('super_admin', 'Full system control, including creating other admins and security configuration'),
('admin',       'Manages departments, users, academic sessions, backups'),
('hod',         'Head of Department -- department-scoped oversight and analytics'),
('teacher',     'Creates exams, uploads questions, publishes results'),
('examiner',    'Grades/verifies submissions across exams, without exam-authoring rights'),
('student',     'Takes exams, views own results'),
('parent',      'Views their linked children''s results');

INSERT IGNORE INTO `permissions` (`name`, `description`) VALUES
('manage_departments',       'Create/edit/delete departments, semesters, subjects, chapters'),
('manage_users',             'Create/edit/delete user accounts of any role'),
('manage_academic_sessions', 'Manage classes/sections and academic-year setup'),
('backup_database',          'Trigger/download a database backup'),
('configure_security',       'Change security-relevant settings'),
('create_admins',            'Create other admin/super_admin accounts'),
('view_all_analytics',       'View system-wide analytics across every department'),
('view_department_analytics','View analytics scoped to one department'),
('manage_classes',           'Create/edit classes, assign teachers'),
('manage_parents',           'Create parent accounts, link/unlink students'),
('create_exams',             'Create and publish exams'),
('upload_questions',         'Add questions to the question bank'),
('publish_results',          'Publish/republish exam results'),
('grade_submissions',        'Manually grade student submissions'),
('take_exams',               'Attempt assigned exams'),
('view_own_results',         'View one''s own (or, for parents, linked children''s) results'),
('update_profile',           'Edit one''s own profile');

-- Role -> permission assignments. super_admin gets everything; the rest
-- get the subset relevant to that role.
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p WHERE r.name = 'super_admin';

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'admin' AND p.name IN (
  'manage_departments','manage_users','manage_academic_sessions','backup_database',
  'view_all_analytics','manage_classes','manage_parents','update_profile'
);

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'hod' AND p.name IN ('view_department_analytics','manage_classes','update_profile');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'teacher' AND p.name IN ('create_exams','upload_questions','publish_results','grade_submissions','update_profile');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'examiner' AND p.name IN ('grade_submissions','view_department_analytics','update_profile');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'student' AND p.name IN ('take_exams','view_own_results','update_profile');

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'parent' AND p.name IN ('view_own_results','update_profile');
