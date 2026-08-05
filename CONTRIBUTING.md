# Contributing to Automated Exam System (AES)

Thanks for considering a contribution. This is a small, single-maintainer
project, so the process is intentionally lightweight -- no CLA, no formal
RFC process, just a few conventions that keep the codebase consistent.

## Getting set up

Follow the **Quick start (Docker)** section in `README.md` first. You'll
need a local copy running against the seeded demo data before any change
is easy to verify.

```bash
git clone https://github.com/r-ajeshbehera/automated-exam-system.git
cd automated-exam-system
cp .env.example .env
docker compose up --build
docker compose exec app php seed.php
```

## Before you open a pull request

1. **Run the app and click through the flow you changed.** There's no
   automated test suite yet (see "Testing" below), so manual verification
   through the actual UI is the only safety net right now.
2. **Lint your PHP.** `php -l path/to/file.php` catches syntax errors
   before they reach a browser. Run it against every file you touched.
3. **Keep changes scoped.** One feature or fix per pull request. Large,
   unrelated diffs are harder to review and harder to revert if something
   breaks.
4. **Match the existing style** (see below) rather than introducing a new
   pattern for something the codebase already has a convention for.

## Coding conventions used throughout this codebase

- **mysqli with prepared statements only.** Every query that includes a
  variable uses `$conn->prepare()` + `bind_param()`. Never concatenate
  user input directly into SQL.
- **`mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT)`** is set
  globally (`config/database.php`), so a bad query throws
  `mysqli_sql_exception` instead of failing silently. Catch it explicitly
  wherever a feature depends on a table/column that might not exist yet
  on an older database (see the next point).
- **Idempotent, additive migrations.** Each `migration_tierN.sql` file
  checks `information_schema` before altering anything (`ADD COLUMN IF
  NOT EXISTS`-style guards via `PREPARE`/`EXECUTE`), so it's safe to run
  against a database that already has some or all of the change applied.
  New migrations should follow the same pattern -- never assume a fresh
  install.
- **Graceful degradation for optional features.** A feature that depends
  on a migration the current database might not have yet (e.g. 2FA,
  approval workflows) is wrapped in `try { ... } catch
  (mysqli_sql_exception $e) { ... }` and falls back to a friendly message
  or a disabled state, rather than crashing the whole page.
- **CSRF tokens on every state-changing form.** Use `csrf_field()` in the
  form and `csrf_verify($_POST['csrf_token'] ?? '')` at the top of the
  handler -- see any existing `POST` handler for the pattern.
- **Role checks via `includes/auth.php`.** Use `require_teacher()`,
  `require_admin()`, etc. at the top of a page rather than checking
  `$_SESSION['role']` inline.
- **Escape all output.** `htmlspecialchars()` on anything echoed into
  HTML that came from user input or the database.

## Database changes

If your change needs a new column or table, add a new
`migration_tierN.sql` file (next number in sequence) rather than editing
an existing one -- existing migration files are treated as a historical,
append-only record of what's already been applied to real databases.
Mirror the same `CREATE TABLE`/column additions into `setup.sql` so a
fresh install ends up with the same schema as an upgraded one.

## Testing

There's no automated test suite yet (tracked as a known gap in
`README.md`/`ROADMAP.md`). Until one exists:

- Test the specific flow you changed end-to-end through the UI, as the
  role(s) it affects.
- If you touched a shared function (`includes/functions.php`), check
  every caller, not just the one that prompted the change.
- If you touched a query, run it manually against phpMyAdmin
  (`http://localhost:8096` in the Docker setup) to confirm it returns
  what you expect before wiring it into a page.

A real automated test suite (PHPUnit around scoring/grading/auth logic
at minimum) is a welcome contribution on its own.

## Commit messages

Keep them short and in the imperative mood, describing what the commit
does:

```
Add pagination to the question bank list
Fix bind_param mismatch in grade_submission.php
Update README with new seeder instructions
```

## Reporting bugs / suggesting features

Open a GitHub issue with:
- What you expected to happen vs. what actually happened.
- Steps to reproduce (which role, which page, which action).
- Any relevant error message (check `logs/php_errors.log` in the Docker
  container if the page showed a generic "Something went wrong" screen).
