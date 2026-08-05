# Feature Roadmap — Making AES a Real School's Production Exam Portal

This is a gap analysis: what a real school (many classes, hundreds of
students, parents, real grades) would need that the current build doesn't
have yet. Grouped by priority so it's usable as an actual backlog rather
than just a wishlist.

**Status: Tier 1 is implemented** (see the "Tier 1 production-readiness
pass" section in `README.md` for what was built and how). The items below
are kept as-written for the historical gap analysis and because a few
sub-bullets (partial credit and negative marking are both done now;
tab-switch *enforcement* beyond logging, and the data-protection items,
are not) go beyond what's been built. Tier 2/3 and the engineering/ops
section are mostly still open -- see the ✅/❌ annotations added throughout
for what's landed since (RBAC, the academic hierarchy, question
difficulty/negative-marking/true-false, extended profiles, the smart exam
builder).

## Tier 1 — Needed before any real school relies on this (✅ implemented)

**Grading**
- ✅ Manual grading UI for text/subjective answers (`teacher/grade_submission.php`),
  including capturing the text answer at all (previously not stored).
- ✅ Partial credit via per-question `max_marks`. ✅ Negative marking via
  per-question `negative_marks` (deducted only on a wrong MCQ/true-false
  answer, never for skipping a question; a submission's total never drops
  below 0).

**Class structure** (the biggest structural gap)
- ✅ Classes/Sections (`classes` table) that students are enrolled into,
  and exams optionally scoped to one class instead of every student seeing
  every exam.
- ❌ Subjects and an academic term/year are not modeled (`classes` has an
  `academic_year` free-text field only, no subject dimension).
- ✅ Bulk student roster import (CSV) with auto-generated credentials and a
  forced password change on first login (`admin/manage_class_roster.php`).
- ✅ **Parent/guardian accounts** with read-only access to their own
  child's results (`admin/manage_parents.php`, `parent/dashboard.php`).
  Attendance isn't a concept in this app at all (no attendance-taking
  feature exists), so that half is out of scope until attendance itself
  exists.

**Exam integrity**
- ✅ Randomize question order and option order per student.
- ✅ Autosave answers as the student progresses (`student/autosave_answer.php`).
- ✅ Tab-switch / window-blur detection and logging
  (`exam_integrity_events`, visible to teachers on the grading/result-detail
  pages). This is passive logging only, not enforcement (see below).
- ✅ Enforce single-attempt server-side: `UNIQUE(exam_id, student_id)` on
  `exam_submissions` closes the double-submit/two-tabs race. Resume-in-place
  works (reopening an in-progress exam resumes the same attempt with
  autosaved answers).

**Communication**
- ✅ Real email delivery via `includes/mailer.php` (PHP `mail()`, needs a
  configured MTA in production -- see README) for password reset, exam
  published, and results-ready/graded.

**Data protection** (this handles minors' data) -- ❌ not implemented
- A written data-retention/privacy policy and a compliance pass against
  whatever applies locally (FERPA in the US, GDPR in the EU, DPDP Act in
  India, etc.) — what's collected, who can see it, how long it's kept.
- Enforce HTTPS in production, automated database backups, and a tested
  restore procedure. This is deployment/ops configuration, not something
  that can be "built" into the codebase itself.

**Exports**
- ✅ PDF/printable report cards via print-CSS (`includes/report_card_render.php`
  + `student|teacher|parent/report_card.php`), no PDF library.
- ✅ CSV export of results for a teacher's own exam (`teacher/export_results.php`)
  and of the user list for admin (`admin/export_users.php`).

## Tier 1.5 — Architecture additions (not in the original gap analysis above)

Added in README.md's "eighth pass," scoped against a separate, more
ambitious commercial-product feature list rather than this original gap
analysis -- included here since they don't fit cleanly into Tier 1/2/3
above but are real, load-bearing additions.

- ✅ Formal RBAC: `roles`/`permissions`/`role_permissions` tables, plus
  `hod` and `examiner` as new first-provisionable roles alongside the
  original four.
- ✅ Academic hierarchy: Department > Semester > Subject > Chapter,
  optionally linked from classes/exams/questions.
- ✅ Extended student/teacher profile fields (roll number, guardian
  contact, employee ID, designation, etc.), one companion table per role.
- ✅ Idle session timeout (2 hours of inactivity). Login rate limiting and
  secure cookie flags were already done in an earlier pass.
- ✅ HOD exam-approval workflow: a teacher tags an exam with a Subject;
  publishing holds it pending if that subject's department has an assigned
  HOD (`migration_tier8.sql`, `hod/approve_exams.php`). Defaults to
  publishing immediately (today's behavior) when no subject/HOD applies.
- ✅ Examiner result-review workflow: a per-exam opt-in that holds a graded
  submission's result from the student until an examiner approves it
  (`examiner/review_results.php`). Off by default.
- ✅ Certificates of achievement and a printable student ID card
  (`student/certificate.php`, `student/id_card.php`).
- ✅ Extended student profile: blood group, emergency contact.
- ✅ Admin system settings (`admin/system_settings.php`): maintenance mode
  and default pass percentage are real, wired-in behavior; site
  name/support email are stored but not yet threaded into every template.
- ✅ One-click logical database backup (`admin/backup_database.php`),
  dependency-free (no `mysqldump` binary needed).
- ✅ TOTP two-factor authentication for staff accounts (`2fa_setup.php`,
  `auth/verify_2fa.php`) -- from-scratch RFC 6238, no Composer package.
- ✅ Bulk `.xlsx` roster import alongside the existing CSV import
  (`includes/xlsx_reader.php`), also dependency-free.
- ❌ A REST API, for a future mobile client, is not implemented.
- ❌ Multi-tenant University/College management and an SMS gateway are not
  implemented -- see README.md's "tenth pass" section for why each was
  scoped out (the SMS gateway specifically needs a real third-party
  provider account to even test against).

## Tier 2 — High value, not launch-blocking

- Analytics: ✅ pass-rate trend over time and per-topic weak-spot detection,
  system-wide on `admin/dashboard.php` and department-scoped on
  `hod/dashboard.php` (real Chart.js charts, not just headline counts);
  `examiner/dashboard.php` got a lighter "grading activity" trend. ❌
  Rank/percentile within a class is still not implemented.
- ✅ Question bank organization: difficulty tags (`questions.difficulty`),
  an academic hierarchy for subject/chapter tagging
  (`admin/manage_departments.php`, `admin/manage_subjects.php`), and a
  smart auto-builder (`teacher/smart_exam_builder.php`). ❌ Bulk import
  from CSV/Word is still not implemented (only the auto-generated
  templates + manual add exist).
- ✅/❌ More question types: `true_false` is implemented (reuses MCQ
  scoring). Fill-in-the-blank, matching, multi-correct MCQ, and numerical
  are not -- each needs its own scoring logic and was judged too much to
  build correctly in the same pass as everything else; see README.md's
  "eighth pass" section. A rich text editor for questions is also not
  implemented.
- Two-factor authentication for teacher/admin accounts.
- ✅ Admin audit log (who changed what, when) for accountability
  (`audit_log` table, `admin/audit_log.php`, `log_audit_action()` in
  `includes/functions.php`). Covers the accountability-relevant actions
  (user deletion, class/parent management, exam publishing) rather than
  every click in the app.
- ✅ Announcements/notice board, school-wide or per class
  (`announcements` table, `admin/manage_announcements.php`,
  `includes/announcements_widget.php` on the student/teacher/parent
  dashboards).
- Pagination and search on any table that can grow large (question bank,
  user list, exam list) — fine at current scale, will not stay fine at
  real-school scale. (Admin's audit log view is paginated; the rest are
  not yet.)
- A "practice mode" — ungraded, unlimited-attempt self-tests.

## Tier 3 — Polish

- Mobile-responsive exam-taking UI tuned specifically for phones (many
  students will take exams on a phone whether or not that's intended).
- Accessibility pass: screen reader support, keyboard-only navigation,
  adjustable text size.
- Multi-language UI.
- Dark mode.
- Calendar view of upcoming exams/deadlines.
- "Flag for review" on exam questions so a student can mark one to
  revisit before submitting, instead of only moving forward.
- An admin-facing settings page (site name, logo, email server config)
  instead of editing `.env` by hand for everything.

## Engineering / ops (not a feature, but needed for "production")

- Automated tests — there currently aren't any. Even a thin layer around
  scoring, grading, and auth would catch regressions before real students
  hit them.
- Error monitoring/alerting and uptime monitoring in production.
- A staging environment separate from production, and a repeatable
  deploy process (the Docker setup is a solid foundation for this).
- Index/perf review once data volume is realistic (thousands of
  students × exams × submissions) — several dashboard queries loop
  per-row today, which is fine at demo scale and will need attention at
  real scale.

## Suggested order of attack

If adopting this for one real school starting small, the practical order
is usually: manual grading for text answers → classes/sections + roster
import → parent accounts → email notifications → exam integrity
(autosave + randomization) → PDF report cards → everything else.

**This order is what was actually built, in this order, for Tier 1** (see
README.md's "Tier 1 production-readiness pass" section). Next up, if
continuing: Tier 2, starting with analytics and question-bank organization,
or the data-protection/exports items called out as not-yet-done above if
compliance is more urgent than new features for your situation.
