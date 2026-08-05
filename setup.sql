-- Automated Exam System - database schema
-- Enhanced version: adds columns the application code already relies on but
-- the original dump was missing (email, profile_photo, category, duration_minutes),
-- and fixes table creation order so foreign keys resolve on import.
-- (The original ordering put exam_questions, which references questions,
-- before the questions table was created -- that fails outright in MySQL.)

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";

CREATE DATABASE IF NOT EXISTS automated_exam_portal CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE automated_exam_portal;

-- --------------------------------------------------------
-- users
-- --------------------------------------------------------
-- `class_id` has no inline FK constraint here because `classes` (below)
-- references `users.id` for `created_by` -- the FK is added via ALTER TABLE
-- once both tables exist, to avoid a chicken-and-egg creation order.
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('super_admin','admin','hod','teacher','examiner','student','parent') NOT NULL,
  `email` varchar(150) DEFAULT NULL,
  `profile_photo` varchar(255) DEFAULT NULL,
  `class_id` int(11) DEFAULT NULL COMMENT 'Student''s enrolled class/section. NULL for admin/teacher/parent.',
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Set for bulk-imported roster accounts; forces a password change on next login.',
  `totp_secret` varchar(32) DEFAULT NULL COMMENT 'Base32 TOTP secret; set once a staff member enables 2FA on 2fa_setup.php',
  `totp_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  KEY `idx_role` (`role`),
  KEY `idx_class_id` (`class_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Demo accounts: rows exist so the sample exams/questions below (which
-- reference teacher_id/student_id 1 and 2) satisfy their foreign keys, but
-- the password column is left empty on purpose -- a hand-typed bcrypt hash
-- can't be verified without running PHP, and a wrong one would silently
-- break login. Run `php seed.php` (see project root) once after import;
-- it UPDATEs these same rows with correctly generated password_hash()
-- values for:
--   admin1   / Admin@123
--   teacher1 / Teacher@123
--   student1 / Student@123
INSERT INTO `users` (`id`, `username`, `password`, `role`, `email`, `created_at`) VALUES
(1, 'teacher1', '', 'teacher', 'teacher1@example.com', '2025-06-12 00:00:00'),
(2, 'student1', '', 'student', 'student1@example.com', '2025-06-12 00:05:00'),
(3, 'admin1', '', 'admin', 'admin1@example.com', '2025-06-12 00:10:00');

-- --------------------------------------------------------
-- departments / semesters / subjects / chapters: the academic hierarchy
-- (Department > Semester > Subject > Chapter). Created before `classes`
-- since classes.department_id/semester_id reference these.
-- --------------------------------------------------------
CREATE TABLE `departments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL COMMENT 'e.g. "Computer Science"',
  `hod_id` int(11) DEFAULT NULL COMMENT 'users.id of the HOD role account heading this department; NULL if unassigned',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_name` (`name`),
  KEY `idx_hod_id` (`hod_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `semesters` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL COMMENT 'e.g. "6th Semester" -- generic, not department-scoped',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `semesters` (`name`, `sort_order`) VALUES
('1st Semester', 1), ('2nd Semester', 2), ('3rd Semester', 3), ('4th Semester', 4),
('5th Semester', 5), ('6th Semester', 6), ('7th Semester', 7), ('8th Semester', 8);

CREATE TABLE `subjects` (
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

CREATE TABLE `chapters` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `subject_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL COMMENT 'e.g. "Collections Framework"',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_subject_id` (`subject_id`),
  CONSTRAINT `chapters_ibfk_1` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- student_profiles / teacher_profiles: one companion table per role for
-- the fields most role-specific accounts need, instead of bloating `users`
-- with columns that only apply to one role. See migration_tier7.sql for
-- the full design note.
-- --------------------------------------------------------
CREATE TABLE `student_profiles` (
  `user_id` int(11) NOT NULL,
  `roll_number` varchar(30) DEFAULT NULL,
  `registration_number` varchar(30) DEFAULT NULL,
  `batch` varchar(30) DEFAULT NULL COMMENT 'e.g. "2023-2027"',
  `admission_year` year(4) DEFAULT NULL,
  `gender` enum('male','female','other','prefer_not_to_say') DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `guardian_name` varchar(100) DEFAULT NULL,
  `guardian_phone` varchar(20) DEFAULT NULL,
  `blood_group` varchar(5) DEFAULT NULL,
  `emergency_contact_name` varchar(100) DEFAULT NULL,
  `emergency_contact_phone` varchar(20) DEFAULT NULL,
  `current_status` enum('active','on_leave','graduated','suspended') NOT NULL DEFAULT 'active',
  PRIMARY KEY (`user_id`),
  CONSTRAINT `student_profiles_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `teacher_profiles` (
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

-- --------------------------------------------------------
-- classes: sections/grades that students are enrolled into and exams can
-- be scoped to. An exam with class_id = NULL stays visible to every
-- student (old, pre-classes behavior), so this is backward compatible.
-- department_id/semester_id are optional context, not required.
-- --------------------------------------------------------
CREATE TABLE `classes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL COMMENT 'e.g. "Grade 10 - A"',
  `academic_year` varchar(20) DEFAULT NULL,
  `department_id` int(11) DEFAULT NULL,
  `semester_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_created_by` (`created_by`),
  KEY `idx_department_id` (`department_id`),
  KEY `idx_semester_id` (`semester_id`),
  CONSTRAINT `classes_ibfk_1` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `classes_ibfk_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `classes_ibfk_sem` FOREIGN KEY (`semester_id`) REFERENCES `semesters` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- class_teachers: which teachers are assigned to which class (many-to-many
-- -- a teacher can teach several classes, a class can have several
-- teachers for different subjects).
-- --------------------------------------------------------
CREATE TABLE `class_teachers` (
  `class_id` int(11) NOT NULL,
  `teacher_id` int(11) NOT NULL,
  `assigned_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`class_id`,`teacher_id`),
  KEY `idx_teacher_id` (`teacher_id`),
  CONSTRAINT `class_teachers_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `class_teachers_ibfk_2` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Now that `classes` exists, wire up the users.class_id FK left dangling above.
ALTER TABLE `users`
  ADD CONSTRAINT `users_ibfk_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE SET NULL;

-- --------------------------------------------------------
-- exams
-- --------------------------------------------------------
CREATE TABLE `exams` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `teacher_id` int(11) NOT NULL,
  `status` enum('draft','published','republished') NOT NULL DEFAULT 'draft',
  `category` varchar(50) DEFAULT 'General',
  `duration_minutes` int(11) DEFAULT NULL COMMENT 'Optional teacher-set exam length; falls back to 1 min/question if NULL',
  `pass_percentage` tinyint(3) unsigned NOT NULL DEFAULT 40 COMMENT 'Minimum score % a student needs to be marked Pass on results pages',
  `class_id` int(11) DEFAULT NULL COMMENT 'NULL = visible to all students (legacy behavior); otherwise scoped to one class',
  `subject_id` int(11) DEFAULT NULL COMMENT 'Optional link into the academic hierarchy (departments/subjects)',
  `approval_status` enum('not_required','pending','approved','rejected') NOT NULL DEFAULT 'not_required' COMMENT 'Set to pending when the exam''s subject has an assigned HOD; publishing then waits on hod/approve_exams.php',
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `rejection_reason` varchar(255) DEFAULT NULL,
  `requires_examiner_review` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Teacher opt-in: a graded submission is hidden from the student until an examiner approves it on examiner/review_results.php',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `published_at` timestamp NULL DEFAULT NULL,
  `start_at` timestamp NULL DEFAULT NULL,
  `deadline` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_teacher_id` (`teacher_id`),
  KEY `idx_class_id` (`class_id`),
  KEY `idx_subject_id` (`subject_id`),
  KEY `idx_approval_status` (`approval_status`),
  CONSTRAINT `exams_ibfk_1` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `exams_ibfk_2` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `exams_ibfk_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`) ON DELETE SET NULL,
  CONSTRAINT `exams_ibfk_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `exams` (`id`, `title`, `teacher_id`, `status`, `category`, `created_at`, `published_at`, `start_at`, `deadline`) VALUES
(1, 'Sample Math Exam', 1, 'published', 'Math', '2025-06-12 00:00:00', '2025-06-12 00:05:00', '2025-06-12 01:00:00', '2025-06-12 02:00:00'),
(2, 'Sample Science Exam', 1, 'published', 'Science', '2025-06-12 00:10:00', '2025-06-12 00:15:00', '2025-06-12 01:30:00', '2025-06-12 02:30:00');

-- --------------------------------------------------------
-- questions (must exist before exam_questions, which FKs into it)
-- --------------------------------------------------------
CREATE TABLE `questions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_id` int(11) NOT NULL,
  `topic` varchar(100) DEFAULT NULL,
  `chapter_id` int(11) DEFAULT NULL COMMENT 'Optional link into the academic hierarchy (subjects/chapters)',
  `question_text` text NOT NULL,
  `exam_id` int(11) DEFAULT NULL,
  `question_type` enum('text','mcq','true_false') NOT NULL DEFAULT 'text',
  `difficulty` enum('easy','medium','hard') NOT NULL DEFAULT 'medium',
  `max_marks` decimal(6,2) NOT NULL DEFAULT 1.00 COMMENT 'Marks this question is worth; used for both MCQ auto-scoring and manual text grading',
  `negative_marks` decimal(6,2) NOT NULL DEFAULT 0.00 COMMENT 'Marks deducted for an incorrect MCQ/true-false answer; 0 = no negative marking',
  `explanation` text DEFAULT NULL COMMENT 'Optional -- shown to the student alongside a graded result',
  `deleted_at` timestamp NULL DEFAULT NULL COMMENT 'Soft-delete: hidden from the question bank but kept intact for any exam/answer that already references it',
  PRIMARY KEY (`id`),
  KEY `idx_teacher_id` (`teacher_id`),
  KEY `idx_exam_id` (`exam_id`),
  KEY `idx_deleted_at` (`deleted_at`),
  KEY `idx_chapter_id` (`chapter_id`),
  CONSTRAINT `questions_ibfk_1` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `questions_ibfk_2` FOREIGN KEY (`exam_id`) REFERENCES `exams` (`id`) ON DELETE SET NULL,
  CONSTRAINT `questions_ibfk_chapter` FOREIGN KEY (`chapter_id`) REFERENCES `chapters` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `questions` (`id`, `teacher_id`, `topic`, `question_text`, `exam_id`, `question_type`) VALUES
(1, 1, 'Mathematics', 'What is the value of 2 + 2?', 1, 'mcq'),
(2, 1, 'Mathematics', 'Solve: 3x + 5 = 11', 1, 'mcq'),
(3, 1, 'Science', 'What is the primary source of energy for Earth?', 2, 'mcq');

-- --------------------------------------------------------
-- exam_questions (many-to-many link, used alongside questions.exam_id
-- by several teacher-side queries; kept as-is from the original design)
-- --------------------------------------------------------
CREATE TABLE `exam_questions` (
  `exam_id` int(11) NOT NULL,
  `question_id` int(11) NOT NULL,
  PRIMARY KEY (`exam_id`,`question_id`),
  KEY `idx_exam_id` (`exam_id`),
  KEY `idx_question_id` (`question_id`),
  CONSTRAINT `exam_questions_ibfk_1` FOREIGN KEY (`exam_id`) REFERENCES `exams` (`id`) ON DELETE CASCADE,
  CONSTRAINT `exam_questions_ibfk_2` FOREIGN KEY (`question_id`) REFERENCES `questions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- question_options
-- --------------------------------------------------------
CREATE TABLE `question_options` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `question_id` int(11) NOT NULL,
  `option_text` text NOT NULL,
  `is_correct` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_question_id` (`question_id`),
  CONSTRAINT `question_options_ibfk_1` FOREIGN KEY (`question_id`) REFERENCES `questions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `question_options` (`id`, `question_id`, `option_text`, `is_correct`) VALUES
(1, 1, '3', 0), (2, 1, '4', 1), (3, 1, '5', 0), (4, 1, '6', 0),
(5, 2, 'x = 1', 0), (6, 2, 'x = 2', 1), (7, 2, 'x = 3', 0), (8, 2, 'x = 4', 0),
(9, 3, 'Sun', 1), (10, 3, 'Moon', 0), (11, 3, 'Wind', 0), (12, 3, 'Geothermal', 0);

-- --------------------------------------------------------
-- exam_submissions
--
-- A row is now created the moment a student opens an exam (status =
-- in_progress, submitted_at = NULL), not just at final submit -- this is
-- what lets autosave attach partial answers to something. `question_order`
-- stores the JSON-encoded per-student randomized question (and, per
-- question, option) order so a shuffled exam looks the same across page
-- reloads instead of re-shuffling.
-- --------------------------------------------------------
CREATE TABLE `exam_submissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `exam_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `status` enum('in_progress','submitted','graded') NOT NULL DEFAULT 'submitted',
  `result_approval_status` enum('not_required','pending','approved','rejected') NOT NULL DEFAULT 'not_required' COMMENT 'Only used when the exam has requires_examiner_review=1; gates when the graded result becomes visible to the student',
  `result_approved_by` int(11) DEFAULT NULL,
  `result_approved_at` timestamp NULL DEFAULT NULL,
  `result_rejection_reason` varchar(255) DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `submitted_at` timestamp NULL DEFAULT NULL,
  `question_order` text DEFAULT NULL COMMENT 'JSON: randomized question/option order shown to this student',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_exam_student` (`exam_id`,`student_id`) COMMENT 'Enforces one attempt per student per exam at the DB level, not just in app code',
  KEY `idx_exam_id` (`exam_id`),
  KEY `idx_student_id` (`student_id`),
  KEY `idx_result_approval_status` (`result_approval_status`),
  CONSTRAINT `exam_submissions_ibfk_1` FOREIGN KEY (`exam_id`) REFERENCES `exams` (`id`) ON DELETE CASCADE,
  CONSTRAINT `exam_submissions_ibfk_2` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `exam_submissions_ibfk_approved_by` FOREIGN KEY (`result_approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- student_answers
--
-- `selected_option_id` is now nullable (a text-question answer has no
-- option), and `answer_text` stores the free-text response. The manual
-- grading columns hold a teacher's marks/feedback for text answers only --
-- MCQ answers are still auto-scored on the fly from is_correct and don't
-- need marks_obtained populated. The unique key makes autosave an upsert
-- (one row per question per submission) instead of accumulating duplicates
-- every time a student edits an answer before submitting.
-- --------------------------------------------------------
CREATE TABLE `student_answers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `submission_id` int(11) NOT NULL,
  `question_id` int(11) NOT NULL,
  `selected_option_id` int(11) DEFAULT NULL,
  `answer_text` text DEFAULT NULL,
  `marks_obtained` decimal(6,2) DEFAULT NULL COMMENT 'Manually graded marks for a text answer; NULL = not graded yet',
  `teacher_feedback` text DEFAULT NULL,
  `graded_by` int(11) DEFAULT NULL,
  `graded_at` timestamp NULL DEFAULT NULL,
  `answered_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_submission_question` (`submission_id`,`question_id`),
  KEY `selected_option_id` (`selected_option_id`),
  KEY `idx_submission_id` (`submission_id`),
  KEY `idx_question_id` (`question_id`),
  KEY `idx_graded_by` (`graded_by`),
  CONSTRAINT `student_answers_ibfk_1` FOREIGN KEY (`submission_id`) REFERENCES `exam_submissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `student_answers_ibfk_2` FOREIGN KEY (`question_id`) REFERENCES `questions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `student_answers_ibfk_3` FOREIGN KEY (`selected_option_id`) REFERENCES `question_options` (`id`) ON DELETE CASCADE,
  CONSTRAINT `student_answers_ibfk_4` FOREIGN KEY (`graded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- exam_integrity_events: tab-switch / window-blur log during a timed exam,
-- so a teacher can see if a student left the exam window mid-attempt.
-- Written via student/log_integrity_event.php (navigator.sendBeacon, so it
-- fires even as the tab is being hidden/closed).
-- --------------------------------------------------------
CREATE TABLE `exam_integrity_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `submission_id` int(11) NOT NULL,
  `event_type` varchar(50) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_submission_id` (`submission_id`),
  CONSTRAINT `exam_integrity_events_ibfk_1` FOREIGN KEY (`submission_id`) REFERENCES `exam_submissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- parent_student_links: which parent accounts can view which students.
-- Many-to-many so a parent with multiple children (or a child with two
-- registered guardians) both work.
-- --------------------------------------------------------
CREATE TABLE `parent_student_links` (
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

-- --------------------------------------------------------
-- password_reset_tokens: supports the forgot-password email flow. Only a
-- hash of the token is stored (never the raw token), the same way
-- passwords themselves are hashed rather than stored in plaintext.
-- --------------------------------------------------------
CREATE TABLE `password_reset_tokens` (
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

-- --------------------------------------------------------
-- notifications: persisted in-app notification feed (exam published,
-- results ready, graded, parent linked, etc.). Mirrored by an email send
-- attempt at creation time where the user has an email on file -- see
-- notify_user() in includes/functions.php.
-- --------------------------------------------------------
CREATE TABLE `notifications` (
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
-- announcements: school-wide (class_id NULL) or per-class notice board.
-- Posted by admins (any scope) or teachers (their own assigned classes
-- only -- enforced in admin/manage_announcements.php /
-- teacher/post_announcement.php, not just hidden in the UI).
-- --------------------------------------------------------
CREATE TABLE `announcements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(150) NOT NULL,
  `message` text NOT NULL,
  `class_id` int(11) DEFAULT NULL COMMENT 'NULL = school-wide, visible to everyone',
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_class_id` (`class_id`),
  KEY `idx_created_at` (`created_at`),
  CONSTRAINT `announcements_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `announcements_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- audit_log: who did what, when (Tier 2 accountability item). Append-only
-- from the app's perspective -- nothing in the codebase ever UPDATEs or
-- DELETEs a row here. `actor_id` has no FK-cascade-delete on purpose: an
-- admin/teacher account being later deleted shouldn't erase the historical
-- record of what they did.
-- --------------------------------------------------------
CREATE TABLE `audit_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `actor_id` int(11) DEFAULT NULL,
  `actor_name` varchar(50) DEFAULT NULL COMMENT 'Denormalized snapshot of the username at the time of the action, so the log still reads sensibly after a user is deleted/renamed',
  `action` varchar(100) NOT NULL,
  `details` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_actor_id` (`actor_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- roles / permissions / role_permissions: additive fine-grained RBAC layer.
-- users.role (the enum above) remains the source of truth for the coarse
-- route guards (require_admin() etc. in includes/auth.php); this layer is
-- for finer checks via user_can() in includes/functions.php -- see
-- migration_tier4.sql for the full design note.
-- --------------------------------------------------------
CREATE TABLE `roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(30) NOT NULL COMMENT 'Matches a users.role enum value',
  `description` varchar(150) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL COMMENT 'e.g. manage_departments, create_exams',
  `description` varchar(150) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `role_permissions` (
  `role_id` int(11) NOT NULL,
  `permission_id` int(11) NOT NULL,
  PRIMARY KEY (`role_id`,`permission_id`),
  CONSTRAINT `role_permissions_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `role_permissions_ibfk_2` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `roles` (`name`, `description`) VALUES
('super_admin', 'Full system control, including creating other admins and security configuration'),
('admin',       'Manages departments, users, academic sessions, backups'),
('hod',         'Head of Department -- department-scoped oversight and analytics'),
('teacher',     'Creates exams, uploads questions, publishes results'),
('examiner',    'Grades/verifies submissions across exams, without exam-authoring rights'),
('student',     'Takes exams, views own results'),
('parent',      'Views their linked children''s results');

INSERT INTO `permissions` (`name`, `description`) VALUES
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

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p WHERE r.name = 'super_admin';

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'admin' AND p.name IN (
  'manage_departments','manage_users','manage_academic_sessions','backup_database',
  'view_all_analytics','manage_classes','manage_parents','update_profile'
);

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'hod' AND p.name IN ('view_department_analytics','manage_classes','update_profile');

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'teacher' AND p.name IN ('create_exams','upload_questions','publish_results','grade_submissions','update_profile');

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'examiner' AND p.name IN ('grade_submissions','view_department_analytics','update_profile');

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'student' AND p.name IN ('take_exams','view_own_results','update_profile');

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id FROM `roles` r JOIN `permissions` p
WHERE r.name = 'parent' AND p.name IN ('view_own_results','update_profile');

-- --------------------------------------------------------
-- settings: simple key/value system settings (migration_tier9.sql).
-- Only a handful of keys are wired into actual behavior -- see
-- admin/system_settings.php.
-- --------------------------------------------------------
CREATE TABLE `settings` (
  `setting_key` varchar(64) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES
('site_name', 'Automated Exam System'),
('support_email', ''),
('maintenance_mode', '0'),
('default_pass_percentage', '40');

COMMIT;
