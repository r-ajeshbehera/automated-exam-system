# Changelog

All notable changes to Automated Exam System (AES) are documented here,
grouped by development pass in reverse chronological order (most recent
first). This project doesn't use semantic version tags yet, so passes are
used as the unit of change instead of version numbers -- see `README.md`
for the full, detailed writeup behind each entry below.

## Rebranding + GitHub-readiness pass

### Changed
- Renamed the project from "Automated Exam Portal (AEP)" to "Automated
  Exam System (AES)" throughout the codebase: page titles, README,
  in-app footers, mailer sender name, certificate/ID card text, and
  internal code identifiers (`AES_AJAX_ENDPOINTS`, `aes_is_ajax_request()`,
  `.aes-toast-*` CSS/JS classes).
- The technical database name (`automated_exam_portal`) and the default
  Docker MySQL username (`aep_user`) were deliberately left unchanged --
  both are live infrastructure identifiers, not display branding, and
  renaming them requires a real database-side migration rather than a
  text edit.

### Added
- `LICENSE` (MIT), `CONTRIBUTING.md`, and this `CHANGELOG.md`.

## Twelfth pass -- demo dataset + a real sitewide layout bug

### Added
- `seed_dummy_data.php`: seeds 1 Super Admin, 1 Admin, 5 HODs, 3
  Examiners, 10 Teachers, and 100 Students across 5 departments/10
  classes, so every dashboard has real data instead of an empty state.
- `seed_cse_department.php`: a smaller, single-department seeder (1
  Super Admin, 1 Admin, 1 HOD, 3 Teachers, one Computer Science
  department with 6 semesters and 30 subjects).

### Fixed
- A sitewide double-`<footer>` bug: ~15 pages wrapped `includes/footer.php`'s
  own `<footer>` element in a second, redundant `<footer>` tag, producing
  invalid nested HTML and a visibly doubled border/padding on every
  affected page.
- Notification bell now present and consistent across every role
  dashboard (previously missing on the Examiner and Parent dashboards).
- Removed two duplicate CSS rule blocks in `assets/css/style.css`.

## Eleventh pass -- UI/UX bug-fixing

### Fixed
- Root-vs-subfolder back-link bug on `2fa_setup.php` (404'd because it
  lived outside the role subfolders the shared header partial assumes).
- Malformed HTML in `hod/approve_exams.php`'s early-exit branches (a
  stray `footer.php` include executing before `<!DOCTYPE html>`).
- Flash-message popups now center correctly instead of rendering
  off-screen (a CSS cascade-order bug).

### Added
- Per-notification-type icons and colors instead of one generic bell
  icon for every notification.
- Small-screen CSS tuning for report cards, certificates, ID cards, and
  dashboard chart cards.

## Tenth pass -- analytics, settings, 2FA, and bulk import

### Added
- Real Chart.js analytics: pass-rate trend and weakest-topics charts on
  the Admin and HOD dashboards, a grading-activity chart on the Examiner
  dashboard.
- Admin system settings page (maintenance mode, default pass percentage,
  site name/support email).
- One-click logical database backup, generated entirely in PHP (no
  `mysqldump` dependency).
- TOTP-based two-factor authentication for staff roles, implemented from
  scratch against RFC 6238 (no third-party package).
- Bulk `.xlsx` roster import alongside the existing CSV import.

## Ninth pass -- approval workflows

### Added
- HOD exam-approval workflow: a teacher tags an exam with a subject;
  publishing holds for HOD approval if that subject's department has an
  assigned HOD.
- Examiner result-review workflow: a per-exam opt-in that holds a graded
  submission's result from the student until an examiner signs off.
- Certificates of achievement and a printable student ID card.
- Extended student profile fields (blood group, emergency contact).

## Eighth pass -- role-based access control and academic hierarchy

### Added
- Formal RBAC (`roles`/`permissions`/`role_permissions` tables) with HOD
  and Examiner as first-class roles alongside Super Admin/Admin/Teacher/
  Student/Parent.
- Academic hierarchy: Department > Semester > Subject > Chapter.
- Extended student/teacher profile fields.
- Question difficulty tags, negative marking, and a true/false question
  type.
- A smart exam auto-builder (pick a subject/chapter/difficulty mix and
  generate a draft exam from the existing question bank).

### Security
- Idle session timeout, login rate limiting, and secure cookie flags.

## Seventh pass -- question soft-delete and notification polish

### Added
- Soft-delete for questions, preserving exam/answer history for students
  who already attempted an exam containing a since-removed question.
- Notification bell: mark all read, clear all, dismiss a single item.
- Standardized flash-message popup styling sitewide.

## Sixth pass -- robustness and Tier 2 features

### Added
- CSV export of results (teacher) and the user list (admin).
- Admin audit log for accountability-relevant actions.
- Announcements/notice board, school-wide or per class.

### Fixed
- Various error-handling gaps found during a full codebase audit.

## Fifth pass -- Tier 1 production-readiness

### Added
- Manual grading UI for free-text/subjective answers.
- Classes/sections with bulk CSV roster import and auto-generated
  credentials.
- Parent accounts with read-only access to their own child's results.
- Exam integrity: autosave, question/option randomization, tab-switch
  detection.
- Real email delivery for password reset, exam-published, and
  results-ready notifications.
- Printable PDF-style report cards via print-CSS (no PDF library
  dependency).

## Fourth pass -- grading and results UX

### Added
- Dedicated results pages instead of a single dropdown-driven page.
- A real letter-grade / pass-fail concept.
- Standalone Profile and Change Password pages for every role.

## Third pass -- security hardening and de-duplication

### Security
- Consolidated duplicated logic that had drifted between similar pages.
- Closed several XSS/output-escaping gaps found during review.

## Second pass -- code organization and CSS

### Changed
- Consolidated scattered inline styles into a single shared stylesheet.
- Reorganized page structure for consistency across role dashboards.

## First pass -- initial hardening of the original codebase

### Fixed
- Replaced raw/unescaped SQL string concatenation with prepared
  statements throughout.
- Added password hashing (the original codebase stored passwords in
  plain text).
- Fixed several broken HTML documents (duplicate `<html>`/`<body>`
  tags from copy-pasted page headers).

### Added
- Docker Compose setup (PHP/Apache, MySQL, phpMyAdmin) so the project
  runs identically on any machine without manual environment setup.
