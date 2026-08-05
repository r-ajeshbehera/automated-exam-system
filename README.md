# Automated Exam System (Enhanced)

A PHP/MySQL exam management system for teachers and students, based on
[r-ajeshbehera/dev-projects/Automated-exam-portal-PHP](https://github.com/r-ajeshbehera/dev-projects/tree/main/Automated-exam-portal-PHP),
with the fixes and hardening described below applied, and packaged to run in
Docker.

## Quick start (Docker)

```bash
cp .env.example .env      # edit passwords/SITE_URL if needed
docker compose up --build
```

Then, once the containers are up:

```bash
docker compose exec app php seed.php
```

This creates the demo accounts (setup.sql intentionally ships without
hardcoded password hashes -- see "What changed" below):

- Admin: `admin1` / `Admin@123`
- Teacher: `teacher1` / `Teacher@123`
- Student: `student1` / `Student@123`

Visit `http://localhost:8095`. phpMyAdmin is on `http://localhost:8096`
(user `root`, password from `.env`).

**Want a full demo dataset instead of just 3 accounts** (one of every
role, with departments/subjects/classes wired up so every dashboard has
real data to show, not an empty state)? Run:

```bash
docker compose exec app php seed_dummy_data.php
```

This creates 1 Super Admin, 1 Admin, 5 HODs (one per department), 3
Examiners, 10 Teachers (2 per department), and 100 Students (10 per
class, 2 classes per department) -- see `seed_dummy_data.php`'s docblock
for the full username/password list. It's safe to run after `seed.php`
or on its own; both are idempotent and won't create duplicate accounts.

**Want just one department instead of the full multi-department set?**
Run:

```bash
docker compose exec app php seed_cse_department.php
```

This creates 1 Super Admin, 1 Admin, 1 HOD, and 3 Teachers, all under a
single "Computer Science" department, with all 6 of its first six
semesters and 5 subjects under each (30 subjects total) -- see
`seed_cse_department.php`'s docblock for the full username/password
list. Safe to run alongside either of the other two seed scripts.

Question auto-generation needs a large template file that isn't checked into
git (it's ~1.8MB of JSON). Generate it once:

```bash
docker compose exec app php generate_large_dataset.php
```

### Manual (non-Docker) setup

1. `mysql -u youruser -p automated_exam_portal < setup.sql`
2. `php seed.php`
3. `composer install` (optional -- only needed if you plan to wire up real AI question generation; the app runs fine without `vendor/`)
4. Point Apache/PHP-FPM at the project root, PHP 8.1+.
5. Copy `.env.example` to `.env` or export the same variables in your web server config.

## What changed vs. the original repository

This started as a review-and-fix pass, then went further based on feedback:
the CSS and file organization below were genuinely restructured, not just
patched in place.

**Bugs that would break the app outright:**

- `setup.sql`'s `users` table was missing `email` and `profile_photo`
  columns that `student/dashboard.php` and `teacher/dashboard.php` both
  `SELECT`. Every dashboard load would have fatal-errored with "Unknown
  column 'email'". Added both columns.
- `exams` was missing a `category` column that `teacher/manage_questions.php`
  reads and writes. Added it.
- `teacher/publish_exam.php` had `error_reportinG(E_ALL)` (capital G) --
  calling an undefined function, which is a fatal error on every request to
  that file. Publishing and republishing exams was completely broken.
  Fixed the typo.
- `auth/login.php`, `index.php`, and `auth/register.php` each included
  `includes/header.php` (which renders a full `<html>...</html>` document)
  and then rendered a second, separate `<html>` document of their own --
  two nested documents in one response. Removed the redundant include on
  those three pages; they already build their own full page.
- `setup.sql` created tables in the wrong order relative to their foreign
  keys (`exam_questions`, which references `questions`, was created
  *before* `questions` existed). MySQL's docker-entrypoint import aborts on
  the first error, so that one bad `CREATE TABLE` silently skipped
  `questions` and everything after it -- symptom was `Table
  'automated_exam_portal.questions' doesn't exist` on every dashboard
  load. Reordered to `users -> exams -> questions -> exam_questions ->
  question_options -> exam_submissions -> student_answers`.

**Security / correctness:**

- `login.php` now calls `session_regenerate_id(true)` after a successful
  login, closing a session-fixation gap.
- `publish_exam.php` used `FILTER_SANITIZE_STRING`, which is deprecated
  since PHP 8.1. Replaced with a plain `trim()` since the value is checked
  against an exact whitelist immediately after anyway.
- `error_reporting(E_ALL)` + `ini_set('display_errors', 1)` were hardcoded
  in nearly every entry file, meaning stack traces and file paths would be
  shown to visitors in production. Centralized into `config/config.php`,
  gated on an `APP_ENV` environment variable (defaults to production/off).
- `config/database.php` now sets `mysqli_report(MYSQLI_REPORT_ERROR |
  MYSQLI_REPORT_STRICT)` and `utf8mb4` explicitly instead of relying on
  PHP 8.1's implicit default, and reads credentials from environment
  variables instead of hardcoded placeholders.
- `teacher/delete_exam.php` used to `DELETE` the teacher's *questions* when
  a draft exam was deleted -- silently destroying reusable questions that
  happened to be attached to that exam. Changed to detach
  (`exam_id = NULL`) instead, matching what "delete exam" should mean.
- Session cookies are now set `httponly` + `SameSite=Lax` (and `secure`
  automatically over HTTPS).
- `auth/register.php` now enforces a minimum password length server-side
  (previously only enforced by the HTML `required` attribute, which is
  trivially bypassed).
- `assets/uploads/` gets a `.htaccess` blocking script execution, so an
  uploaded file can never run as PHP.

**Removed dead code:**

- `includes/functions.php` contained `generate_questions()` /
  `parse_openai_response()`, calling OpenAI's retired `text-davinci-003`
  completions endpoint. Nothing in the app called these functions --
  question generation runs entirely off `question_templates.json` -- and
  the `OPENAI_API_KEY` constant was always the literal placeholder string.
  Removed; `composer.json` still lists `openai-php/client` if you want to
  wire up real generation later against the current Chat Completions API.
- The duplicate `OPENAI_API_KEY` constant (it was defined in both
  `config/config.php` and `config/database.php`) is gone now that the dead
  code is gone.

**Code organization and CSS (second pass):**

- Every page used to carry its own copy-pasted `<style>` block (~19 of them
  across the app, several hundred lines each, mostly duplicating the same
  navbar/card/button/table rules with tiny variations). Replaced all of
  them with one shared stylesheet, `assets/css/style.css`, built around
  `:root` CSS variables (colors, spacing, shadows) so the look is defined
  once and pages opt into it with a single `<link>` tag. Sections cover the
  navbar, buttons, cards, forms, tables, alerts, footer, auth pages, the
  landing page, the dashboard shell (header/sidebar/content area), the
  exam-taking UI (timer, question box), results/performance views, profile
  forms, and the question-builder blocks -- plus responsive breakpoints.
  `includes/header.php` and `includes/footer.php` now link this stylesheet
  instead of embedding their own copies of the same rules.
- A handful of pages kept small, genuinely page-specific `<style>` blocks
  (a few lines each) where the override doesn't belong in a shared file --
  e.g. `index.php`'s different heading font, `teacher/manage_exam.php`'s
  read-only-field styling, `teacher/generate_questions.php`'s fixed navbar
  spacing. Everything else moved into the shared stylesheet.
- `teacher/manage_questions.php` was a dead, unlinked duplicate of
  `teacher/manage_exam.php` -- same job (assign questions to a draft exam),
  slightly different implementation, and nothing in the app links to it
  (confirmed with a full-project search; only this README mentioned it).
  Rather than maintaining two versions of the same feature, it's now a
  thin redirect to `manage_exam.php` (kept as a redirect instead of deleted,
  in case something external still links to the old URL).

**New: Administrator role and dashboard.**

- The system referenced an "admin" user throughout the plan but had no such
  role. Added it end to end: `users.role` now allows `admin`, and there's a
  seeded `admin1 / Admin@123` account.
- New `admin/` section (all behind `require_admin()`): a dashboard with
  platform-wide stats (users by role, exams, published exams, questions,
  submissions) plus recent sign-ups, and a user-management page with search,
  role filter, and delete. Deletion is CSRF-protected and guarded so an
  admin can't delete their own account or the last remaining admin.
- Login routing is now centralized in one `dashboard_url_for_role()` helper
  (in `includes/auth.php`) that login, the "already logged in" guard, and
  every access-denied redirect all share, so admins land on the admin
  dashboard and role mismatches redirect to the right home.
- Public registration still only offers teacher/student (whitelisted
  server-side) -- admin accounts are seeded or created by another admin,
  never self-registered.
- Both admin pages share one `admin/partials.php` layout (header + sidebar)
  rather than copy-pasting the dashboard shell, and reuse the same shared
  stylesheet as the rest of the app.

**New feature (as requested, not just a fix):**

- Exams now have an optional `duration_minutes` column. Teachers can set an
  explicit exam length in Create Exam / Manage Exam / Generate Questions ->
  New Exam. If left blank, the original behavior (1 minute per question) is
  unchanged -- `student/take_exam.php` falls back to it automatically.

**Docker packaging** (the project had none): `docker-compose.yml` (PHP 8.2
+ Apache, MySQL 8, phpMyAdmin), `docker/php/Dockerfile` with `mysqli`/`gd`/`zip`
extensions, `docker/apache/000-default.conf` locking down `config/`,
`includes/`, `logs/`, and `docker/` from direct web access, and `.env.example`
for credentials.

**Security hardening and further de-duplication (third pass):**

- **CSRF protection, added everywhere it was missing (it was missing
  everywhere).** `includes/csrf.php` adds `csrf_token()` / `csrf_field()` /
  `csrf_verify()`. Every one of the app's 16 POST forms now includes a
  hidden token and verifies it server-side before doing anything, and the
  three GET-based action links that used to delete or publish something
  from a plain `<a href>` (`delete_exam.php`, `delete_question.php`,
  `publish_exam.php`) now carry and check the same token. Before this, any
  external page could have silently triggered "delete this exam" or
  "change this password" for a logged-in user just by getting them to load
  the right URL or auto-submit a form -- textbook CSRF, and there was
  nothing stopping it.
- **Profile photo upload now checks the actual file content, not just the
  filename extension.** The old check only looked at
  `pathinfo($file['name'], PATHINFO_EXTENSION)` -- a file named
  `shell.php.jpg` passed that check. `handle_profile_photo_upload()` in
  `includes/functions.php` additionally sniffs the real MIME type with
  `finfo` and confirms `getimagesize()` can parse it as an actual image
  before accepting it. (`assets/uploads/` already blocks script execution
  via `.htaccess` as a second layer, but content shouldn't be trusted
  based on its filename in the first place.)
- **Login throttling.** `auth/login.php` now locks out further attempts
  for 5 minutes after 5 failed logins in the same session. It's
  session-based (no schema change, resets if cookies are cleared), so it's
  not a substitute for real rate limiting at the network layer, but it
  stops the cheapest scripted password-guessing attempts, which the app
  had zero protection against before.
- **Baseline security headers** (`X-Content-Type-Options: nosniff`,
  `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy:
  strict-origin-when-cross-origin`) are now set centrally in
  `config/config.php`, so every page gets them automatically. Deliberately
  did *not* add a Content-Security-Policy: the app relies on inline
  `<script>` blocks and `onclick=""` attributes throughout, and a real CSP
  would need a nonce pass across every page to avoid breaking them --
  flagging that as a known gap rather than a silent omission.
- **De-duplicated password-change and photo-upload logic.**
  `teacher/dashboard.php` and `student/dashboard.php` each used to
  hand-roll the same ~25-line password-change block and ~25-line
  photo-upload block independently -- two copies of the same logic that
  could quietly drift apart. Both now call shared `change_user_password()`
  and `handle_profile_photo_upload()` helpers in `includes/functions.php`.
- Stat cards on both dashboards got small icon labels and a color-coded
  left accent (via CSS `:has()`, no extra markup needed) so the numbers
  are easier to scan at a glance, and the dashboard sidebar is now
  persistent on desktop (always visible, no hamburger needed) instead of
  starting collapsed behind a toggle -- pure CSS/media-query change, the
  existing mobile drawer JS was left untouched.

## Things I did not change, on purpose

- The dual question-assignment mechanism (`questions.exam_id` direct column
  *and* a separate `exam_questions` many-to-many table, both checked via
  `OR ... IN (SELECT ...)` in most queries) is left as-is. It's redundant
  and is real technical debt, but a dozen files depend on the exact query
  pattern and I have no live database to test against here -- collapsing it
  to one mechanism should be its own change, tested end to end.
- The manual `+19800`-second IST offset arithmetic in `student/dashboard.php`,
  `student/take_exam.php`, and `teacher/dashboard.php` (as opposed to
  `DateTimeZone('Asia/Kolkata')`, which newer files in the same codebase
  already use correctly) still works -- India has no DST, so the fixed
  offset is safe -- but it's inconsistent style. Left alone rather than
  hand-editing large chunks of timezone math with no way to test the result.
  `teacher/manage_exam.php`, `teacher/create_exam.php`, and
  `teacher/publish_exam.php` already used `DateTimeZone` properly and were
  extended (for `duration_minutes`) without changing that pattern.

**Grading, results UX, and dashboard polish (fourth pass -- feature parity with
an earlier reference implementation, then further).**

This pass started by comparing this project against a separate, older
reference codebase (an earlier, unrelated implementation of the same idea --
not this project under a different name) that had a few genuinely nicer
pieces: dedicated results pages instead of a dropdown-driven single page, a
real letter-grade/pass-fail concept, and standalone Profile/Change Password
pages. Rather than a wholesale rewrite, those specific ideas were ported in
without touching or removing anything that already worked here (this
project's sidebar dashboard shell, notification bell, stat cards, and CSRF
hardening were already ahead of that reference codebase and are untouched).

- **Grading.** `exams` has a new `pass_percentage` column (default 40,
  teacher-settable in Create Exam / Manage Exam). `includes/functions.php`
  adds `exam_grade_letter()` (A+ through F off the existing percentage) and
  `exam_pass_status()` (Pass/Fail against that threshold). Both are computed
  at render time from data that already existed -- no new "results" table,
  nothing to keep in sync. Existing databases: run `migration_pass_percentage.sql`
  once (fresh installs get the column from `setup.sql` automatically).
- **Results: list -> detail, not a dropdown.** `student/view_exams.php` is
  now a "My Results" table (score, percentage, grade, Pass/Fail, one row per
  attempt) instead of a dropdown that revealed one exam's detail inline.
  Clicking a row opens the new `student/result_detail.php`, which has the
  full question-by-question review that used to live inline on the old
  page -- same logic, just its own URL now. `teacher/view_results.php`
  keeps its exam-picker but gained Highest/Lowest/Pass-count stat cards and
  a "Details" link per student into the new `teacher/view_result_detail.php`,
  which didn't exist before -- there was previously no way for a teacher to
  see one student's actual answers, only the aggregate score. Both new
  detail pages and the list page share one scoring function,
  `compute_mcq_score()` in `includes/functions.php`, instead of each having
  its own slightly-different copy of the same query.
  `student/take_exam.php`'s post-submit redirects were updated to point at
  `result_detail.php` (previously `view_exams.php?submission_id=...`, which
  would now just land on the list) so "submit -> immediately see your
  result" still works.
- **Profile & Change Password get real pages.** New root-level `profile.php`
  and `change_password.php` work for all three roles (admin included, which
  previously had no profile/password UI at all) off the shared `users`
  table and the existing `change_user_password()` /
  `handle_profile_photo_upload()` helpers. These are additive: the inline
  profile-edit sections already on the teacher/student dashboards are
  unchanged and still work, this just adds a second, bookmarkable way in.
- **Consistent header user-menu + notifications.** New
  `includes/user_menu.php` (avatar + Profile/Change Password/Logout
  dropdown) replaces the plain "Logout" link/button in the student,
  teacher, and admin dashboard headers. The notification bell -- previously
  student-only -- now also appears for teachers (draft-exam and
  new-submission reminders) and admins (new sign-ups today), reusing the
  existing `.notif-*` CSS rather than adding new ones.
- **Admin dashboard charts.** Two Chart.js charts (users-by-role donut,
  exams-by-status bar) on `admin/dashboard.php`, loaded from cdnjs and fed
  by the same counts the stat cards already compute.
- New CSS: grade/pass-fail badges, the header user-menu, and admin chart
  cards -- appended to the existing `assets/css/style.css` design-system
  file rather than introducing a second stylesheet.

**Tier 1 production-readiness pass (fifth pass -- see `ROADMAP.md`).**

After the fourth pass, a gap-analysis (`ROADMAP.md`) asked "what would a
real school need before relying on this for actual students and grades?"
The answer was tiered; this pass implements all of Tier 1, in the priority
order chosen: manual grading -> classes/roster -> parent accounts -> exam
integrity -> notifications -> report cards. As with the fourth pass,
nothing existing was removed -- these are additive features and schema
extensions, all covered by `migration_tier1.sql` for existing databases
(fresh installs get everything from `setup.sql` directly).

- **Manual grading for text/subjective answers.** The biggest gap: text
  questions were rendered as a disabled textarea with "not supported yet"
  and never stored anywhere. `student/take_exam.php` now actually captures
  text answers (`student_answers.answer_text`, with `selected_option_id`
  made nullable). `questions` gained a `max_marks` column (default 1, editable
  in Create Exam / Edit Question) so scoring can weight questions instead of
  treating everything as worth one point. New `teacher/grade_submission.php`
  lets a teacher enter marks + optional feedback per text answer; once every
  text answer in a submission is graded, its status flips from `submitted`
  to `graded` and the student is notified. `includes/functions.php` adds
  `compute_exam_score()` (MCQ auto-scoring + manually-graded text, unified),
  which every results page (`student/view_exams.php`, `result_detail.php`,
  `teacher/view_results.php`, `view_result_detail.php`) now uses instead of
  the older MCQ-only `compute_mcq_score()` (kept, unused by these pages now,
  in case anything else still calls it). Anything not yet graded shows
  "Pending grading" rather than a misleadingly-final score.
- **Classes/sections + roster import.** New `classes` and `class_teachers`
  tables. `exams` gained a nullable `class_id` (NULL = visible to everyone,
  the old behavior; set = scoped to one class) and `users` gained `class_id`
  (which class a student is enrolled in) and `must_change_password`. Admin
  gets `admin/manage_classes.php` (create classes, assign teachers) and
  `admin/manage_class_roster.php` (CSV bulk import -- `email` column
  required, optional `username` override -- auto-generates a username and a
  random temp password per row, emails it if possible, and shows it once
  on-screen since it's never stored in plaintext). Teachers pick one of
  their assigned classes (or "all students") when creating/editing an exam;
  `student/dashboard.php` and `student/take_exam.php` both enforce the
  class scope server-side, not just by hiding the exam from the list.
- **Parent accounts.** New `parent` role (added to the `users.role` enum)
  and `parent_student_links` (many-to-many). Admin creates parent accounts
  and links them to students in `admin/manage_parents.php`, same
  random-temp-password + forced-change pattern as roster import. New
  `parent/dashboard.php` (every linked child's results, read-only -- a
  parent account can't touch a single exam, grade, or submission, ever) and
  `parent/view_child_result.php` (per-question detail, guarded so a parent
  can only open a submission belonging to a student actually linked to
  them). `profile.php`, `change_password.php`, and `dashboard_url_for_role()`
  already worked generically across roles, so they needed no changes.
- **Exam integrity: autosave + randomization + one-attempt enforcement.**
  `exam_submissions` gained `status` (`in_progress`/`submitted`/`graded`),
  `started_at`, and `question_order`; a submission row is now created the
  moment a student opens an exam (not just at final Submit), which is what
  lets autosave (new `student/autosave_answer.php`, called from a JS
  listener on every answer change) attach partial answers to something.
  Reloading the exam page resumes the same in-progress attempt with
  whatever was autosaved, instead of losing everything on a crashed
  browser/dropped connection. Question order (and, per MCQ question, option
  order) is shuffled once per student and stored on their submission row,
  so it's randomized but stable across reloads. A new
  `UNIQUE(exam_id, student_id)` constraint on `exam_submissions` closes a
  double-submit-via-two-tabs race that only used to be guarded in app code.
  The exam timer is now anchored to `started_at` instead of resetting on
  every page reload (a real bug in the previous version -- reloading
  silently granted a fresh full-length timer). New `exam_integrity_events`
  table + `student/log_integrity_event.php` (via `navigator.sendBeacon`)
  logs tab-switch/window-blur events during a timed exam, visible to the
  teacher on `view_result_detail.php` / `grade_submission.php` as a count --
  passive logging, not a blocking popup.
- **Email + in-app notifications, forced password change.** New
  `includes/mailer.php` (`send_app_email()`, built on PHP's `mail()` --
  no SMTP library, since one can't be installed/exercised in this sandbox,
  but `mail()` works on most real hosting once sendmail/an SMTP relay is
  configured) and a persisted `notifications` table (`notify_user()` in
  `includes/functions.php` writes both an in-app row and attempts an
  email in one call). Wired into: exam published (every place an exam can
  go to `published` status), a submission needing manual grading, a result
  becoming ready, and a parent being linked to a student. The student and
  teacher dashboard notification bells (previously derived fresh on every
  load from dashboard data, no persistence) now also show these persisted,
  dismissible notifications ahead of the derived ones, with a "mark all as
  read" action (`mark_notifications_read.php`). New self-service password
  recovery: `auth/forgot_password.php` + `auth/reset_password.php` +
  `password_reset_tokens` (only a SHA-256 hash of the token is ever stored;
  single-use, 1-hour expiry) -- previously a locked-out user needed an admin
  to manually reset their password. Bulk-imported roster/parent accounts
  get `must_change_password = 1`; `require_login()` now gates every page
  except `change_password.php`/`logout.php` until that's cleared, rather
  than trusting the user to click through voluntarily.
- **Report cards.** No PDF library is used (can't be installed/verified
  here) -- `assets/css/style.css` gained a `@media print` block and
  `.report-card` styling, and "Save as PDF" is just the browser's own print
  dialog against that CSS, which needs no server dependency at all. Shared
  rendering logic lives in `includes/report_card_render.php`; three thin
  entry points call it with role-appropriate scope:
  `student/report_card.php` (their own, every subject),
  `teacher/report_card.php?student_id=` (one student, that teacher's exams
  only, linked from `view_results.php`), and
  `parent/report_card.php?student_id=` (one linked child, every subject,
  linked from the parent dashboard).

**A note on this pass's testing constraints.** This environment has no PHP
CLI and no MySQL client available (confirmed, and package installation
requires root which isn't available either), so none of the Tier 1 SQL or
PHP could be executed against a real server while writing it. Verification
here was: careful manual review, a Python script checking brace/paren/quote
balance across every touched file (all pass), and cross-checking every
`bind_param` type string against its parameter list by hand. This doesn't
replace running the migration and clicking through the new flows yourself
before trusting this with real students' data -- please do that.

**Robustness pass + a few Tier 2 items (sixth pass).** After the Tier 1
pass went live, running it against a real MySQL 8 database (rather than
just reviewing it, since this sandbox still can't execute PHP/SQL) surfaced
two real bugs the review missed, both now fixed:

- `teacher/manage_exam.php`'s "available questions" query grouped by
  `q.id` but also selected `e.title` from a joined table via an `OR`
  condition -- MySQL 8's default `sql_mode=only_full_group_by` rejects
  that (older MySQL/MariaDB defaults are more permissive, which is why
  this had been sitting there unnoticed). Fixed with `ANY_VALUE(e.title)`.
  Checked the rest of the codebase for the same pattern -- only one other
  `GROUP BY` query exists (`teacher/dashboard.php`), and it only selects
  the grouped column plus a proper aggregate, so it was already fine.
- Several places (`notify_user()`, the notification-bell queries on the
  student/teacher dashboards) would fatally crash the whole page if
  `migration_tier1.sql` hadn't been run yet, since a missing table is a
  SQL error and `mysqli_report(MYSQLI_REPORT_ERROR)` throws on any SQL
  error. These are now wrapped in `try/catch` so a not-yet-migrated
  database degrades to "no notifications shown" instead of a fatal error
  -- the same defensive pattern is now used everywhere a Tier 2 table
  might not exist yet either (see below).

On top of those fixes, two systemic changes and two smaller features:

- **Global exception/error handler** (`includes/error_handler.php`,
  wired in from `config.php`). Previously, any uncaught exception or fatal
  error crashed with PHP's raw "Fatal error: Uncaught ... Stack trace: ..."
  dump printed straight to the browser -- broken-looking, and an
  information-disclosure risk (internal file paths, table/column names,
  query fragments visible to anyone looking at the page). Every page now
  fails the same, safer way instead: the real error is always logged to
  `logs/php_errors.log`, and the visitor sees a short, generic "something
  went wrong" page (or a minimal plain-text response for the app's few
  AJAX/beacon endpoints). In `APP_ENV=development` only, the real error is
  also shown on that page, so local debugging isn't harder than before --
  `display_errors` itself is now always off, so PHP's own raw output
  doesn't also get printed alongside it.
- **CSV export of results**, called out as missing in ROADMAP.md's Tier 1
  "Exports" section: `teacher/export_results.php?exam_id=` (one exam's
  results, linked from `view_results.php`) and `admin/export_users.php`
  (the user list, respecting whatever role/search filter is active on
  `manage_users.php`). Both stream `text/csv` with a UTF-8 BOM so Excel
  opens them correctly instead of guessing the wrong encoding.
- **Tier 2: admin audit log.** New `audit_log` table + `log_audit_action()`
  (`includes/functions.php`, same fire-and-forget-on-failure pattern as
  `notify_user()`) records who did what for the actions most likely to
  need explaining after the fact: deleting a user, creating a class,
  assigning/removing a teacher from a class, creating a parent account,
  linking/unlinking a parent and student, and publishing/republishing an
  exam. Viewable (paginated) at `admin/audit_log.php`. This is
  deliberately not exhaustive logging of every click in the app, just the
  accountability-relevant actions.
- **Tier 2: announcements/notice board.** New `announcements` table,
  posted by an admin at `admin/manage_announcements.php` either
  school-wide or scoped to one class, shown via a shared
  `includes/announcements_widget.php` on the student dashboard (school-wide
  + their own class), the teacher dashboard (school-wide), and the parent
  dashboard (school-wide).

Both new tables are in `setup.sql` for fresh installs and in a new
`migration_tier2.sql` for existing databases (run `migration_tier1.sql`
first if you haven't -- `announcements.class_id` references the `classes`
table that migration adds).

**Question soft-delete + notification/popup polish (seventh pass).**
Reported directly by real classroom use: deleting a question from the
teacher's question bank was a hard `DELETE`, and `questions` has `ON
DELETE CASCADE` down to both `exam_questions` and `student_answers` --
so deleting a question that was already assigned to an exam (or already
answered/graded by a student) silently ripped it out of that exam and
destroyed the recorded answers along with it. Fixed in
`teacher/delete_question.php`: a question that's ever been assigned to an
exam or has any submitted answers is now soft-deleted (`questions.deleted_at`
is set) instead of hard-deleted -- it disappears from "my questions" /
"assign more questions" everywhere a teacher picks from the bank, but the
row and everything referencing it (the exam it's on, any student's
answers/marks) is left completely untouched. A question that was never
used anywhere is still hard-deleted, since nothing depends on it. New
`migration_tier3.sql` adds the column for existing databases; `setup.sql`
has it for fresh installs.

Also, two rounds of "make the popups behave" cleanup:

- **Notification dropdown** (teacher, student, and admin's bell icon):
  added "Clear all" alongside the existing "Mark all as read" (the former
  deletes every notification outright; the latter just flips them to
  read), a per-notification "x" to dismiss just one, and a close button in
  the dropdown's own header. All three actions are click-to-fetch (no
  full-page reload) via the new shared `assets/js/notifications.js`, with
  `dismiss_notification.php` and `clear_notifications.php` added alongside
  the existing `mark_notifications_read.php` (all three now also accept
  `ajax=1` for this in-place behavior, falling back to a normal redirect if
  JS is unavailable). Admin's bell has no persisted notifications (it's
  100% derived, e.g. "3 new sign-ups today"), so it only gets the close
  button -- there's nothing there to mark-read or clear.
- **Every flash message** (the green/red "Question deleted" /
  "Invalid password" style banners after a form submit, `id="alertMessage"`
  in the markup) is now handled by one shared script,
  `assets/js/alerts.js`, instead of ~8 different copy-pasted inline
  versions of the same idea (some auto-hid after 2s, some 2.5s, most had no
  close button at all, and one page's inline timer also drove a
  post-submit redirect -- that redirect was carefully preserved as its own
  independent timer in `student/take_exam.php`, not removed). Every page
  that shows one of these now behaves identically: it floats in as a
  toast in the same corner of the screen regardless of where the
  underlying page puts the div, gets an "x" to close it immediately,
  auto-hides after 4s (success/info) or 6s (warning/error -- more to read,
  and more likely to matter), pauses that countdown while the mouse is
  over it, and stacks cleanly if a page ever shows more than one at once.

**"Real commercial product" architecture pass (eighth pass).** A much
larger round, aimed at the gap between "working class project" and a
system that demonstrates real backend/database/security architecture:
role-based access control, an academic org structure, a richer question
bank, and a few security items that hadn't been addressed yet. Everything
below is additive and backward compatible -- existing exams, questions,
classes, and accounts keep working untouched; none of it is required to
keep using the app exactly as it was.

- **Formal RBAC.** New `roles`/`permissions`/`role_permissions` tables
  (`migration_tier4.sql`) plus two new roles, `hod` and `examiner`, and
  `super_admin` as a strict superset of `admin` (`is_admin()` now returns
  true for both). This is deliberately a *parallel* layer, not a rewrite of
  the existing route guards (`require_admin()` etc. in `includes/auth.php`
  are unchanged and still the thing every page actually checks) -- a full
  rewrite of every guard to join out to a roles table would be a much
  bigger, riskier change for an app this size. The new `user_can($conn,
  $role, $permission)` helper is for finer checks on top of that (e.g. "can
  this admin create other admins") where the coarse role isn't enough.
  `admin/create_staff_account.php` is the new (previously nonexistent) way
  to actually provision an HOD, Examiner, Teacher, or -- for a Super Admin
  only -- another Admin account; `examiner/dashboard.php` is a system-wide
  grading queue (an Examiner can grade any exam's submissions but can't
  create or publish one); `hod/dashboard.php` shows department-scoped
  headline numbers once a department is assigned.
- **Academic hierarchy.** Department > Semester > Subject > Chapter
  (`migration_tier5.sql`, `admin/manage_departments.php`,
  `admin/manage_subjects.php`). `classes.department_id`/`semester_id`,
  `exams.subject_id`, and `questions.chapter_id` are all new, nullable
  links into it -- nothing is required to be tagged, so this organizes new
  data going forward without demanding a backfill of everything that
  already exists.
- **Question bank overhaul.** A real, working `true_false` question type
  (`migration_tier6.sql`) -- it's an MCQ with exactly two fixed options
  under the hood, so it reuses all of the existing MCQ scoring/rendering
  machinery via one new `question_is_option_based()` helper
  (`includes/functions.php`) instead of a second parallel code path.
  Questions also gained `difficulty` (easy/medium/hard), `negative_marks`
  (deducted for a wrong MCQ/true-false answer -- unanswered is never
  penalized, only a wrong guess, and a submission's total never goes below
  0 even with several wrong answers), and an optional `explanation`.
  `teacher/edit_question.php` and `teacher/generate_questions.php`'s manual
  question form both updated to support all of this.
- **Smart Exam Builder** (`teacher/smart_exam_builder.php`). A teacher
  picks a topic, a question-type filter, and how many easy/medium/hard
  questions they want, and it randomly assembles matching questions from
  their bank into a new or existing draft exam -- matched against `topic`
  (which every question already has) rather than the new subject/chapter
  hierarchy, since most existing question banks won't have that hierarchy
  filled in yet. If a difficulty tier doesn't have enough matching
  questions, it takes what's available and says so explicitly rather than
  silently under-filling the exam.
- **Extended student/teacher profiles.** New `student_profiles`
  (roll number, registration number, batch, admission year, gender, phone,
  guardian contact, status) and `teacher_profiles` (employee ID,
  designation, department, office hours, phone) tables, one-to-one with
  `users` (`migration_tier7.sql`), editable from `profile.php`.
  `current_status` and `employee_id` are shown read-only there on purpose
  -- they're institution-controlled fields a future admin UI would set, not
  self-service.
- **Security: idle session timeout.** A logged-in session with no activity
  for 2 hours is force-logged-out on the next request
  (`config/config.php`, override via `SESSION_IDLE_TIMEOUT_SECONDS` in
  `.env`). Two other items on the original ask turned out to already be
  done from earlier passes: session-based login rate limiting
  (`auth/login.php`, 5 attempts then a 5-minute lockout) and secure/
  httponly/SameSite cookie flags -- both already in place, not newly added
  here.

**What's deliberately not in this pass, and why.** The full feature list
this was scoped against (see the request in this conversation) included
several items real enough to need their own dedicated, carefully-tested
pass rather than a rushed version bolted on alongside everything above:
a REST API for a future mobile client; full chart-based analytics
dashboards (pass-rate trends, per-topic weak-spot detection); multi-correct
MCQ, fill-in-the-blank, numerical, match-the-following, and a distinct
essay/short-answer question type (only `true_false` was added as a fully
working new type this round -- see above for why it was low-risk);
QR-code student IDs; native `.xlsx` export (CSV, already supported, opens
fine in Excel); and any AI-assisted features (question generation,
difficulty suggestions, personalized recommendations). Building all of
those properly is realistically several more passes' worth of work, and
half-building five new question types at once was a much likelier source
of real bugs than doing one well and being upfront about the rest.

**Approval workflows pass (ninth pass).** Scoped against a second,
enterprise-org-chart-style feature request (Super Admin > Admin/HOD >
Teacher/Examiner > Student, with per-step approval gates) made in this
conversation. Rather than attempt the entire org chart (multi-tenant
university/college management, 2FA, SMS, full report suite, etc. -- see
below), this pass builds the two approval workflows that were genuinely new
and load-bearing on top of the RBAC/academic-hierarchy work already done in
the eighth pass, plus a few smaller additions. Everything is additive and
defaults to today's exact behavior: an exam with no subject tagged, or a
subject whose department has no HOD assigned, still publishes immediately
exactly as before; an exam that doesn't opt into examiner review still shows
results to the student the moment grading finishes.

- **HOD exam-approval gate** (`migration_tier8.sql`). A teacher can now tag
  an exam with a Subject (`teacher/create_exam.php`,
  `teacher/manage_exam.php`). If that subject's department has an assigned
  HOD, publishing the exam (from any of the three places that can publish
  one -- create, edit, or the dashboard's publish/republish button) holds it
  in draft with `approval_status='pending'` instead of going live, and
  notifies the HOD. `hod/approve_exams.php` (new) is their queue --
  Approve flips the exam to `published` and notifies students exactly like
  a normal publish; Reject keeps it in draft with a reason the teacher sees
  on `manage_exam.php` and can act on before resubmitting. The gate lookup
  (`get_required_hod_for_subject()` in `includes/functions.php`) is the one
  place this logic lives, shared by all three publish call sites.
- **Examiner result-review gate** (`migration_tier8.sql`). A per-exam
  opt-in checkbox ("Require examiner approval before students see their
  results") on the same two teacher pages. When on, the moment a submission
  finishes grading (`teacher/grade_submission.php`) it's held at
  `result_approval_status='pending'` instead of being immediately visible --
  every student/parent-facing results page (`student/result_detail.php`,
  `student/view_exams.php`, `student/report_card.php`,
  `parent/view_child_result.php`, `parent/report_card.php`) treats this the
  same as "not fully graded yet" via a shared `get_result_review_gate()` /
  `result_awaiting_examiner_review()` helper pair. `examiner/review_results.php`
  (new) is the review queue -- Approve releases the result to the student;
  Send Back returns it to the teacher with a reason for re-grading, and the
  next save automatically re-queues it for another review.
- **Certificates and student ID card.** `student/certificate.php` (linked
  from a passed, fully-released result on `result_detail.php`) renders a
  printable certificate of achievement the same print-CSS way as the
  existing report cards (`includes/certificate_render.php`, no PDF
  library). `student/id_card.php` is a printable ID card built from
  `student_profiles`.
- **Extended student profile fields.** `blood_group`,
  `emergency_contact_name`, `emergency_contact_phone` added to
  `student_profiles` (`migration_tier8.sql`), editable on `profile.php` and
  shown on the new ID card.

**What's deliberately not in this pass, and why.** The org-chart request
also described several items that are genuinely separate, larger efforts:
multi-tenant University/College management (add/suspend/delete an
institution) -- this app is single-institution by design today, and adding
a tenant dimension would mean threading an institution/college ID through
nearly every table and query in the app, a much bigger and riskier change
than anything above; two-factor authentication; an SMS gateway (needs a
real third-party provider account to even test against); bulk Excel (.xlsx)
import for rosters (CSV import already exists and opens fine in Excel);
an admin-facing system settings UI for branding/theme/domain/timezone/
language (still `.env`-file-based); a database backup/restore UI (the
`backup_database` permission exists from the eighth pass but nothing
triggers an actual backup yet); a REST API for a mobile client; and full
chart-based analytics dashboards (department/subject/teacher-level trend
reports, pass-rate-over-time, per-topic weak-spot detection) -- `hod/` and
`examiner/dashboard.php` still show headline counts, not trend charts.

**Analytics, settings, 2FA, and bulk import pass (tenth pass).** Picked
from a prioritized shortlist after the ninth pass, rather than attempting
every remaining roadmap item (multi-tenant University/College support and
an SMS gateway were explicitly left off this list -- see below).

- **Analytics dashboards.** Real Chart.js charts (the library was already
  wired into `admin/dashboard.php` from an earlier pass) added throughout:
  a pass-rate trend and a weakest-topics chart, system-wide on
  `admin/dashboard.php` and department-scoped on `hod/dashboard.php`, plus
  a lighter "grading activity" chart on `examiner/dashboard.php`. Pass rate
  is computed via the same `compute_exam_score()` every results page uses
  (not a pure-SQL approximation), looped per submission and capped at the
  500 (300 for HOD) most recent graded submissions -- fine at this app's
  demo/small-school scale, the same tradeoff already made in
  `teacher/view_results.php`. Weakest-topic detection only covers
  MCQ/True-False answers (correctness is binary for those; a text answer's
  "correctness" isn't), and needs 3+ attempts per topic to avoid one guess
  skewing the list.
- **Admin system settings** (`migration_tier9.sql`, `admin/system_settings.php`).
  Deliberately scoped to settings that are actually wired into behavior --
  maintenance mode (blocks student/teacher/HOD/examiner/parent logins with
  a friendly message; Admin/Super Admin can always still log in, so this
  can't lock every admin out) and the default pass-percentage seeded on
  `teacher/create_exam.php` -- rather than making every piece of site
  branding text dynamic, which would mean touching dozens of templates for
  a purely cosmetic payoff.
- **Database backup** (`admin/backup_database.php`). One click downloads a
  logical (data-only) backup as plain `INSERT` statements, generated
  entirely in PHP against the existing `mysqli` connection -- no
  `mysqldump` binary dependency, so it works in this project's Docker setup
  without adding anything to the container. Restore by getting the schema
  in place first (`setup.sql`/migrations) and then loading this file the
  same way as a migration.
- **TOTP two-factor authentication** (`migration_tier9.sql`,
  `includes/totp.php`, `2fa_setup.php`, `auth/verify_2fa.php`). A from-
  scratch RFC 6238 implementation using only `hash_hmac()` -- verified
  against the RFC's own published test vector during development -- rather
  than a Composer package. Compatible with any standard authenticator app
  (Google Authenticator, Authy, 1Password, etc.) via manual secret entry;
  no QR code image is generated (that needs either an external image-
  generation API call or a from-scratch QR encoder, both out of scope for
  this pass -- see `includes/totp.php`'s docblock). Scoped to staff roles
  (Super Admin/Admin/HOD/Teacher/Examiner) for now, not students/parents.
- **Bulk `.xlsx` roster import** (`includes/xlsx_reader.php`,
  `admin/manage_class_roster.php`). A minimal, dependency-free `.xlsx`
  reader using PHP's built-in `ZipArchive`/`SimpleXML` (no PhpSpreadsheet),
  good enough for the simple "email, username" column layout this import
  expects. Handles both of the two ways real spreadsheet tools store text
  (shared strings and inline strings, including multi-run rich text) --
  verified against both an `openpyxl`-generated file and a hand-built
  shared-strings file during development, since this sandbox has no PHP
  interpreter to execute-test against. The existing CSV import is
  untouched; `.xlsx` is a new option on the same upload field.

**What's deliberately not in this pass, and why.** Two items from the
original shortlist were left out entirely: a multi-tenant University/
College management layer (add/suspend/delete an institution) -- this app
is single-institution by design, and adding a tenant dimension would mean
threading an institution/college ID through nearly every table and query
in the app, a much bigger and riskier change than anything above; and an
SMS gateway, which needs a real third-party provider account to even test
against and so isn't meaningfully buildable in this environment. A REST
API for a mobile client also remains out of scope, unchanged from the
ninth pass.

**UI/UX bug-fixing pass (eleventh pass).** No new features -- a focused
audit of everything added in the ninth/tenth passes, looking specifically
for broken navigation, generic-looking notifications, and mobile layout
issues.

- **Fixed a real "notification silently disappears" bug**: HOD dashboards
  had no notification bell at all, so `exam_approval_needed` rows written
  by `notify_user()` (teacher/create_exam.php, manage_exam.php,
  publish_exam.php) were invisible in-app -- a HOD would only ever find out
  about a pending approval by noticing the badge on Approve Exams, not
  through the header bell like every other role. `hod/dashboard.php` now
  has the same bell/dropdown as teacher/student dashboards.
- **Per-type notification icons/colors** (`notif_icon_for_type()` in
  `includes/functions.php`). Every persisted notification used to render
  with the same generic bell icon regardless of its actual type
  (`exam_approved`, `exam_rejected`, `result_review_rejected`, etc. all
  looked identical). Now each type gets a distinct icon and color
  (success/warning/danger/info), with an unknown/future type falling back
  to a plain info-blue bell instead of looking broken.
- **Fixed root-vs-subfolder back-link bugs**: `2fa_setup.php` lives at the
  project root but relied on `includes/page_header.php`'s default back
  link (`'dashboard.php'`, a relative path that only resolves correctly
  from inside a role subfolder like `teacher/` or `student/`) -- it 404'd.
  Fixed both of its `page_header.php` calls to explicitly set
  `$page_header_back = dashboard_url_for_role($_SESSION['role'])`, the same
  pattern `profile.php`/`change_password.php` already used correctly.
- **Fixed malformed HTML in `hod/approve_exams.php`**'s early-exit
  branches: a stray `footer.php` require was executing before
  `<!DOCTYPE html>` even opened, and both early-exit branches (there and in
  `examiner/review_results.php`) were missing a "Back to Dashboard" link
  and the usual `<meta viewport>`/bootstrap-icons tags.
- **Small-screen CSS tuning**: the report card, certificate, ID card, and
  chart-card components (padding and font sizes originally sized for a
  printed page or a desktop dashboard) get a tighter layout under a
  480px-wide `@media` query instead of feeling cramped/oversized on a
  phone.

**Demo dataset + a real sitewide layout bug (twelfth pass).**

- **`seed_dummy_data.php`** (new, project root). Creates one full demo
  organization in one command: 1 Super Admin, 1 Admin, 5 HODs (one per
  department), 3 Examiners, 10 Teachers (2 per department), and 100
  Students (10 per class, 2 classes per department) -- plus the
  departments/subjects/classes/teacher assignments/student enrollments
  that connect them, so every role's dashboard shows real data instead of
  an empty state. Idempotent (safe to re-run) and reuses/upgrades the same
  demo rows `setup.sql`/`seed.php` already create rather than duplicating
  them. See the file's docblock for the full username/password list.
- **Fixed a real, sitewide double-`<footer>` bug.** `includes/footer.php`
  has always rendered its own `<footer class="footer">...</footer>` --
  but roughly 15 pages (`profile.php`, `change_password.php`,
  `teacher/dashboard.php`, every report card/certificate/ID card page,
  both parent pages, several more) additionally wrapped that include in
  *their own* `<footer class="footer">` tag. Because `assets/css/style.css`
  styles both `.footer` and the bare `footer` element, every one of those
  pages was rendering (and double-styling: doubled padding, a doubled
  top border) two nested `<footer>` elements instead of one -- invalid
  HTML and a visibly thicker/misaligned footer bar on every affected page.
  Fixed by making `footer.php` accept an optional `$footer_extra_class`
  (set before the `require` on the 5 pages that needed `no-print` for
  print-CSS) and removing the redundant wrapper tag everywhere else.
- **Notification bell added to `examiner/dashboard.php` and
  `parent/dashboard.php`**, matching the fix already made to
  `hod/dashboard.php` in the eleventh pass. No `notify_user()` call
  currently targets either role, so today this just shows an empty bell --
  but it's wired up consistently with every other role now instead of
  being a one-off gap, and it's ready the moment a future notification
  targets an examiner or parent.
- **Removed duplicate CSS**: `.notif-danger` and
  `.notif-footer-btn:first-child` were each defined twice (identical
  values both times, a leftover from an earlier edit) in
  `assets/css/style.css`; the redundant copies are gone.

## Things you need to do by hand

1. **Copy the logo image.** `assets/img/logo.jpg` and the personal photo at
   `assets/uploads/RAJESH PASPORT PHOTO.jpg` are binary files I can't
   transfer through this session -- copy `assets/img/logo.jpg` from your
   GitHub repo into this project's `assets/img/` folder.
2. **Remove the personal photo from the real repo.** `assets/uploads/RAJESH
   PASPORT PHOTO.jpg` is a personal ID-style photo committed to a public
   GitHub repository. I did not recreate it here. You should delete it from
   the actual repo (and scrub it from git history with something like
   `git filter-repo`, since a plain `git rm` leaves it in history) --
   that's a real exposure, not a code-style nitpick.
3. **Generate `teacher/question_templates.json`** by running
   `generate_large_dataset.php` once (see Quick Start) -- it's 1.8MB and
   isn't committed.
4. Set real values in `.env` before deploying anywhere but your own machine.
5. **Run `migration_tier1.sql`** against any existing (pre-Tier-1) database
   -- `mysql -u youruser -p automated_exam_portal < migration_tier1.sql`.
   Fresh installs get everything from `setup.sql` automatically. Safe to
   run more than once. On Windows PowerShell, `<` redirection isn't
   supported -- use `Get-Content migration_tier1.sql | mysql -u youruser -p
   automated_exam_portal` instead (or, for the Dockerized DB, `Get-Content
   migration_tier1.sql | docker compose exec -T db mysql -u root -p"..."
   automated_exam_portal`).
6. **Run `migration_tier2.sql`** the same way, after `migration_tier1.sql`
   -- adds the `announcements` and `audit_log` tables (`announcements`
   references `classes`, which is why Tier 1 must go first). Also safe to
   run more than once; fresh installs already get both from `setup.sql`.
7. **Run `migration_tier3.sql`** the same way -- adds `questions.deleted_at`
   (soft-delete for questions still in use by an exam). Independent of the
   other two migrations; order relative to them doesn't matter. Also safe
   to run more than once; fresh installs already get it from `setup.sql`.
8. **Run `migration_tier4.sql` through `migration_tier7.sql`**, in that
   order (each depends on tables the previous one adds -- `tier5` needs
   `tier1`'s `classes` table, `tier7` needs `tier5`'s `departments` table).
   Adds, respectively: RBAC (roles/permissions/HOD/Examiner), the academic
   hierarchy (departments/semesters/subjects/chapters), question
   difficulty/negative-marking/true-false, and extended student/teacher
   profile fields. All safe to run more than once; fresh installs already
   get everything from `setup.sql`.
9. **Run `migration_tier8.sql`**, after `tier5` (needs `departments`/
   `subjects`) and `tier7` (needs `student_profiles`). Adds the HOD
   exam-approval columns, the examiner result-review columns, and the
   student `blood_group`/emergency-contact fields. Safe to run more than
   once; fresh installs already get everything from `setup.sql`.
10. **Run `migration_tier9.sql`** -- adds the `settings` table (system
   settings/maintenance mode/default pass percentage) and
   `users.totp_secret`/`totp_enabled` (2FA). No dependency on the other
   migrations; safe to run more than once. Fresh installs already get
   everything from `setup.sql`.
11. **Configure outbound email** if you want password-reset, exam-published,
   grading-complete, etc. emails to actually deliver -- `includes/mailer.php`
   uses PHP's `mail()`, which needs `sendmail`/an SMTP relay configured on
   the server (in Docker, that means adding a mail container or relay; see
   `includes/mailer.php`'s docblock). Without this, everything still works
   in-app (the notification bell, forced password change, etc.) -- only the
   email side is a no-op, logged to `logs/php_errors.log` rather than
   thrown as a fatal error. Optionally set `MAIL_FROM_ADDRESS` /
   `MAIL_FROM_NAME` in `.env`.
12. **Try the new flows once yourself** before relying on this with real
   students: import a small CSV roster, create a parent account and link
   it, take an exam with a text question and grade it, confirm a
   password-reset email arrives (or check `logs/php_errors.log` if email
   isn't configured yet), export a CSV of one exam's results, post an
   announcement, check the admin audit log after deleting a test user or
   publishing an exam, delete a question that's already assigned to a
   published exam and confirm the exam is unaffected, and try the
   notification bell's "Clear all" / per-item "x" / mark-all-read.
   Additionally for the eighth pass: create an HOD and Examiner account from
   `admin/create_staff_account.php`, create a department and assign that
   HOD to it, add a `true_false` question and confirm it scores correctly
   (including with negative marks set), and run the Smart Exam Builder
   against a topic with a mix of difficulties. Additionally for the ninth
   pass: create a subject under that department, create an exam tagged with
   it and publish it as the teacher (confirm it goes to "Awaiting HOD
   approval" instead of live), approve it from `hod/approve_exams.php`
   (confirm students can now see it) and try Reject on another one (confirm
   the teacher sees the reason and can resubmit); check the "Require
   examiner approval" box on an exam, grade a submission, confirm the
   student sees "awaiting final review" instead of their score, approve it
   from `examiner/review_results.php` (confirm the student now sees it),
   and try Send Back on another (confirm the teacher gets notified and
   re-grading re-queues it); and check a passed exam's certificate
   (`student/certificate.php`) and the student ID card
   (`student/id_card.php`) both render and print cleanly. Additionally for
   the tenth pass: confirm the analytics charts render on
   `admin/dashboard.php`/`hod/dashboard.php`/`examiner/dashboard.php` once
   there's at least a few graded submissions; turn on maintenance mode from
   `admin/system_settings.php` and confirm a student/teacher login is
   blocked while an admin login still works, then turn it back off;
   download a backup from the same page and spot-check the `.sql` it
   produces; enable 2FA from the account menu's "Two-Factor Authentication"
   link, confirm you're prompted for a code on the next login, and confirm
   "Disable 2FA" requires your password; and import a small roster via
   `.xlsx` (not just `.csv`) on `admin/manage_class_roster.php`.

## Contributing

Bug reports, feature suggestions, and pull requests are welcome -- see
`CONTRIBUTING.md` for the coding conventions this codebase follows, how
to set up a local dev environment, and how database migrations work.

## Changelog

See `CHANGELOG.md` for a pass-by-pass summary of what's been built, in
reverse chronological order.

## License

MIT -- see `LICENSE` for the full text.
