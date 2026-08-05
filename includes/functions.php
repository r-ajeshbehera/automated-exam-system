<?php
/**
 * Shared helper functions.
 *
 * The original version of this file contained generate_questions() and
 * parse_openai_response(), which called the OpenAI completions API using
 * the retired `text-davinci-003` model. That code path was never invoked
 * anywhere in the app -- teacher/generate_questions.php generates questions
 * entirely from local templates in question_templates.json -- so it was
 * dead code that also depended on an API key nobody configures
 * (config/config.php's OPENAI_API_KEY was always the literal placeholder
 * 'your_openai_api_key'). Removed rather than fixed, since keeping a
 * non-functional network call around is a liability, not a feature.
 *
 * If real AI-based question generation is wanted later, composer.json
 * already lists openai-php/client, which is the supported way to call the
 * current Chat Completions API rather than raw curl against a retired
 * endpoint.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/mailer.php';

/**
 * Change a user's password after verifying their current one.
 *
 * teacher/dashboard.php and student/dashboard.php each used to hand-roll
 * this exact same ~25-line block independently. Pulled out here so there's
 * one place that defines "how a password change works" instead of two
 * copies that could quietly drift apart.
 *
 * @return array{success: bool, message: string}
 */
function change_user_password(mysqli $conn, int $user_id, string $old_password, string $new_password, string $confirm_password): array {
    $stmt = $conn->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || !password_verify($old_password, $row['password'])) {
        return ['success' => false, 'message' => 'Old password is incorrect.'];
    }
    if ($new_password !== $confirm_password) {
        return ['success' => false, 'message' => 'New password and confirmation do not match.'];
    }
    if (strlen($new_password) < 6) {
        return ['success' => false, 'message' => 'New password must be at least 6 characters long.'];
    }

    $hash = password_hash($new_password, PASSWORD_DEFAULT);
    $update_stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
    $update_stmt->bind_param('si', $hash, $user_id);
    $ok = $update_stmt->execute();
    $update_stmt->close();

    return $ok
        ? ['success' => true, 'message' => 'Password updated successfully!']
        : ['success' => false, 'message' => 'Failed to update password. Please try again.'];
}

/**
 * Grading helpers shared by student/view_exams.php (+ result_detail.php)
 * and teacher/view_results.php (+ view_result_detail.php).
 *
 * The app has always computed a raw MCQ percentage on the fly; these just
 * add a conventional letter grade and a Pass/Fail label on top of that
 * number so results pages read like a real gradebook instead of a bare
 * percentage. Nothing is persisted -- both are derived at render time from
 * the percentage and the exam's pass_percentage column, so there's no new
 * "results" table to keep in sync with exam_submissions.
 */
function exam_grade_letter(float $percent): string {
    if ($percent >= 90) return 'A+';
    if ($percent >= 80) return 'A';
    if ($percent >= 70) return 'B';
    if ($percent >= 60) return 'C';
    if ($percent >= 50) return 'D';
    return 'F';
}

/** @return array{status: string, label: string, class: string} */
function exam_pass_status(float $percent, ?float $pass_percentage): array {
    $threshold = $pass_percentage !== null ? $pass_percentage : 40.0;
    $pass = $percent >= $threshold;
    return [
        'status' => $pass ? 'pass' : 'fail',
        'label'  => $pass ? 'Pass' : 'Fail',
        'class'  => $pass ? 'badge-pass' : 'badge-fail',
    ];
}

/**
 * Score a submission against its exam's MCQ questions.
 *
 * student/view_exams.php (+ result_detail.php) and teacher/view_results.php
 * (+ view_result_detail.php) each used to compute this same "count correct
 * MCQ answers out of total MCQ questions" independently, with slightly
 * different SQL. Centralized here so there's one definition of "score"
 * instead of several that could drift apart -- same reasoning as
 * change_user_password() / handle_profile_photo_upload() above.
 *
 * Only MCQ questions count toward the score (text questions have no stored
 * correct answer to grade against) -- consistent with the app's existing
 * behavior, not a new restriction.
 *
 * @return array{correct: int, total: int, percent: float}
 */
function compute_mcq_score(mysqli $conn, int $examId, int $submissionId): array {
    $q_stmt = $conn->prepare("
        SELECT COUNT(DISTINCT q.id) AS total
        FROM questions q
        WHERE (q.exam_id = ? OR q.id IN (SELECT question_id FROM exam_questions WHERE exam_id = ?))
          AND q.question_type = 'mcq'
    ");
    $q_stmt->bind_param('ii', $examId, $examId);
    $q_stmt->execute();
    $total = (int) ($q_stmt->get_result()->fetch_assoc()['total'] ?? 0);
    $q_stmt->close();

    $c_stmt = $conn->prepare("
        SELECT COUNT(*) AS correct
        FROM student_answers sa
        JOIN question_options qo ON sa.selected_option_id = qo.id
        WHERE sa.submission_id = ? AND qo.is_correct = 1
    ");
    $c_stmt->bind_param('i', $submissionId);
    $c_stmt->execute();
    $correct = (int) ($c_stmt->get_result()->fetch_assoc()['correct'] ?? 0);
    $c_stmt->close();

    $percent = $total > 0 ? round(($correct / $total) * 100, 2) : 0.0;

    return ['correct' => $correct, 'total' => $total, 'percent' => $percent];
}

/**
 * Score a submission across ALL question types (MCQ + manually-graded
 * text), weighted by each question's max_marks.
 *
 * Supersedes compute_mcq_score() (kept above, unchanged, for any caller
 * that only ever dealt with MCQ) for every results page, now that text
 * answers are actually captured and gradable. MCQ questions contribute
 * max_marks if the selected option is correct, 0 otherwise -- computed
 * live, same as before. Text questions contribute marks_obtained once a
 * teacher has graded them; until then they contribute 0 and the submission
 * as a whole is flagged fully_graded = false so result pages can show
 * "Pending grading" instead of a misleadingly final-looking score.
 *
 * @return array{
 *   earned: float, total: float, percent: float,
 *   mcq_correct: int, mcq_total: int,
 *   text_total: int, text_graded: int, fully_graded: bool
 * }
 */
/**
 * Which question types are "option-based" (student picks from
 * question_options, auto-scored via is_correct) as opposed to free-text
 * ones a teacher grades manually. `true_false` is deliberately just an MCQ
 * with exactly two fixed options under the hood -- see
 * generate_questions.php's manual-add handling -- so it reuses every bit
 * of existing MCQ scoring/rendering machinery via this one helper instead
 * of a second parallel code path.
 */
/**
 * Friendlier display label for a users.role enum value than ucfirst()
 * would give ("Super Admin" instead of "Super_admin"). Shared by
 * profile.php, admin/manage_users.php, and admin/create_staff_account.php.
 */
function role_display_label(string $role): string {
    static $labels = [
        'super_admin' => 'Super Admin', 'admin' => 'Admin', 'hod' => 'HOD',
        'teacher' => 'Teacher', 'examiner' => 'Examiner', 'student' => 'Student', 'parent' => 'Parent',
    ];
    return $labels[$role] ?? ucfirst($role);
}

function question_is_option_based(string $questionType): bool {
    return in_array($questionType, ['mcq', 'true_false'], true);
}

function compute_exam_score(mysqli $conn, int $examId, int $submissionId): array {
    $q_stmt = $conn->prepare("
        SELECT q.id, q.question_type, q.max_marks, q.negative_marks
        FROM questions q
        WHERE q.exam_id = ? OR q.id IN (SELECT question_id FROM exam_questions WHERE exam_id = ?)
    ");
    $q_stmt->bind_param('ii', $examId, $examId);
    $q_stmt->execute();
    $questions = $q_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $q_stmt->close();

    $a_stmt = $conn->prepare("
        SELECT sa.question_id, sa.marks_obtained, sa.selected_option_id, qo.is_correct
        FROM student_answers sa
        LEFT JOIN question_options qo ON sa.selected_option_id = qo.id
        WHERE sa.submission_id = ?
    ");
    $a_stmt->bind_param('i', $submissionId);
    $a_stmt->execute();
    $answers = [];
    $res = $a_stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $answers[$row['question_id']] = $row;
    }
    $a_stmt->close();

    $earned = 0.0;
    $total = 0.0;
    $mcqCorrect = 0;
    $mcqTotal = 0;
    $textTotal = 0;
    $textGraded = 0;

    foreach ($questions as $question) {
        $max = (float) $question['max_marks'];
        $negative = (float) ($question['negative_marks'] ?? 0);
        $total += $max;
        $qid = (int) $question['id'];
        $answer = $answers[$qid] ?? null;

        if (question_is_option_based($question['question_type'])) {
            $mcqTotal++;
            if ($answer && $answer['selected_option_id'] !== null) {
                if ((int) $answer['is_correct'] === 1) {
                    $earned += $max;
                    $mcqCorrect++;
                } elseif ($negative > 0) {
                    // Negative marking: only applied when the student
                    // actually chose a (wrong) option -- an unanswered
                    // question is never penalized, only a wrong guess.
                    $earned -= $negative;
                }
            }
        } else {
            $textTotal++;
            if ($answer && $answer['marks_obtained'] !== null) {
                $textGraded++;
                $earned += min((float) $answer['marks_obtained'], $max);
            }
        }
    }

    // A submission's overall earned marks never go below 0, even if
    // negative marking on several wrong answers would otherwise push the
    // running total negative -- matches how negative marking works on
    // real exams (a maximum penalty of "you get nothing", not a
    // below-zero score).
    $earned = max(0.0, $earned);

    $percent = $total > 0 ? round(($earned / $total) * 100, 2) : 0.0;

    return [
        'earned' => round($earned, 2),
        'total' => round($total, 2),
        'percent' => $percent,
        'mcq_correct' => $mcqCorrect,
        'mcq_total' => $mcqTotal,
        'text_total' => $textTotal,
        'text_graded' => $textGraded,
        'fully_graded' => $textTotal === $textGraded,
    ];
}

/**
 * Append one row to the admin audit log (Tier 2: accountability -- who
 * changed what, when). Deliberately fire-and-forget: an audit-log write
 * failing (e.g. table missing on a database that hasn't had
 * migration_tier2.sql run yet) should never block or crash the action
 * actually being audited.
 */
function log_audit_action(mysqli $conn, ?int $actorId, string $actorName, string $action, string $details = ''): void {
    try {
        $stmt = $conn->prepare("INSERT INTO audit_log (actor_id, actor_name, action, details) VALUES (?, ?, ?, ?)");
        $stmt->bind_param('isss', $actorId, $actorName, $action, $details);
        $stmt->execute();
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        error_log('log_audit_action: could not write to audit_log (has migration_tier2.sql been run?): ' . $e->getMessage());
    }
}

/**
 * Notify every student who can see a just-published exam (all students if
 * class_id is NULL, otherwise just that class) that it's now available.
 * Shared by every place an exam can go to 'published' status --
 * teacher/publish_exam.php, and the "publish immediately" checkboxes on
 * teacher/create_exam.php / manage_exam.php / generate_questions.php --
 * so this only has to be written once.
 */
function notify_students_exam_published(mysqli $conn, int $examId): void {
    $exam_stmt = $conn->prepare("SELECT title, class_id FROM exams WHERE id = ?");
    $exam_stmt->bind_param('i', $examId);
    $exam_stmt->execute();
    $exam = $exam_stmt->get_result()->fetch_assoc();
    $exam_stmt->close();

    if (!$exam) {
        return;
    }

    if ($exam['class_id']) {
        $students_stmt = $conn->prepare("SELECT id FROM users WHERE role = 'student' AND class_id = ?");
        $students_stmt->bind_param('i', $exam['class_id']);
    } else {
        $students_stmt = $conn->prepare("SELECT id FROM users WHERE role = 'student'");
    }
    $students_stmt->execute();
    $students = $students_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $students_stmt->close();

    foreach ($students as $s) {
        notify_user(
            $conn,
            (int) $s['id'],
            'exam_published',
            'New exam available: "' . $exam['title'] . '".',
            'student/dashboard.php',
            'A new exam is available',
            'A new exam, "' . $exam['title'] . '", is now available for you to take.'
        );
    }
}

/**
 * HOD exam-approval gate (Tier 8 / migration_tier8.sql): if the exam's
 * subject belongs to a department that has an assigned HOD, that HOD's user
 * id is returned and the exam must wait for hod/approve_exams.php before it
 * can go live. Returns null (no approval needed, publish proceeds exactly
 * like before this feature existed) if the subject isn't set, has no
 * department, that department has no HOD assigned, or the academic
 * hierarchy tables (migration_tier5.sql) don't exist yet.
 */
function get_required_hod_for_subject(mysqli $conn, ?int $subjectId): ?int {
    if (!$subjectId) {
        return null;
    }
    try {
        $stmt = $conn->prepare("
            SELECT d.hod_id FROM subjects sub
            JOIN departments d ON d.id = sub.department_id
            WHERE sub.id = ? AND d.hod_id IS NOT NULL
        ");
        $stmt->bind_param('i', $subjectId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? (int) $row['hod_id'] : null;
    } catch (mysqli_sql_exception $e) {
        error_log('get_required_hod_for_subject: academic hierarchy tables unavailable (has migration_tier5.sql been run?): ' . $e->getMessage());
        return null;
    }
}

/**
 * Examiner result-review gate (Tier 8): fetches whether an exam opted into
 * requiring examiner approval before a graded result is shown to the
 * student, and that submission's current review status. Tolerates a
 * database that predates migration_tier8.sql -- both fields default to "no
 * gate", so every exam behaves exactly as it did before this feature
 * existed unless a teacher explicitly opts in.
 */
function get_result_review_gate(mysqli $conn, int $examId, int $submissionId): array {
    $gate = [
        'requires_examiner_review' => false,
        'result_approval_status' => 'not_required',
        'result_rejection_reason' => null,
    ];
    try {
        $stmt = $conn->prepare("SELECT requires_examiner_review FROM exams WHERE id = ?");
        $stmt->bind_param('i', $examId);
        $stmt->execute();
        $exam_row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $gate['requires_examiner_review'] = !empty($exam_row['requires_examiner_review']);

        $stmt2 = $conn->prepare("SELECT result_approval_status, result_rejection_reason FROM exam_submissions WHERE id = ?");
        $stmt2->bind_param('i', $submissionId);
        $stmt2->execute();
        $sub_row = $stmt2->get_result()->fetch_assoc();
        $stmt2->close();
        if ($sub_row) {
            $gate['result_approval_status'] = $sub_row['result_approval_status'] ?? 'not_required';
            $gate['result_rejection_reason'] = $sub_row['result_rejection_reason'] ?? null;
        }
    } catch (mysqli_sql_exception $e) {
        error_log('get_result_review_gate: tier8 columns unavailable (has migration_tier8.sql been run?): ' . $e->getMessage());
    }
    return $gate;
}

/**
 * True if a graded result is still being held back from the student pending
 * examiner sign-off. Used by student/parent-facing result pages to decide
 * whether to show the real score or a "provisional / pending review" state,
 * the same way they already treat compute_exam_score()'s fully_graded flag.
 */
function result_awaiting_examiner_review(array $gate): bool {
    return $gate['requires_examiner_review'] && in_array($gate['result_approval_status'], ['pending', 'rejected'], true);
}

/**
 * System settings (Tier 9 / migration_tier9.sql): a simple key/value store
 * for a handful of admin-configurable operational settings
 * (admin/system_settings.php). Tolerates a database that predates the
 * `settings` table -- get_setting() falls back to $default rather than
 * throwing, so every call site works fine before/without the migration.
 */
function get_setting(mysqli $conn, string $key, ?string $default = null): ?string {
    try {
        $stmt = $conn->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? $row['setting_value'] : $default;
    } catch (mysqli_sql_exception $e) {
        error_log("get_setting({$key}): settings table unavailable (has migration_tier9.sql been run?): " . $e->getMessage());
        return $default;
    }
}

function set_setting(mysqli $conn, string $key, string $value): bool {
    try {
        $stmt = $conn->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->bind_param('ss', $key, $value);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool) $ok;
    } catch (mysqli_sql_exception $e) {
        error_log("set_setting({$key}): settings table unavailable (has migration_tier9.sql been run?): " . $e->getMessage());
        return false;
    }
}

/**
 * Create a persisted in-app notification for a user, and best-effort send
 * a matching email if they have one on file. Centralizing this means every
 * trigger (exam published, results graded, parent linked, password reset)
 * goes through one place instead of hand-rolling INSERT + mail() at each
 * call site.
 */
function notify_user(mysqli $conn, int $userId, string $type, string $message, ?string $link = null, ?string $emailSubject = null, ?string $emailBody = null): void {
    // Tolerate the `notifications` table not existing yet (i.e.
    // migration_tier1.sql hasn't been run against this database). A missing
    // in-app notification is a much smaller problem than fatally crashing
    // whatever page triggered it (publishing an exam, submitting an exam,
    // grading a submission, linking a parent, etc.) -- every one of those
    // calls notify_user(), so this needing the table to exist would make an
    // un-migrated database far more broken than just "no notification bell".
    try {
        $stmt = $conn->prepare("INSERT INTO notifications (user_id, type, message, link) VALUES (?, ?, ?, ?)");
        $stmt->bind_param('isss', $userId, $type, $message, $link);
        $stmt->execute();
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        error_log('notify_user: could not write to notifications table (has migration_tier1.sql been run?): ' . $e->getMessage());
    }

    if ($emailSubject !== null) {
        $user_stmt = $conn->prepare("SELECT email FROM users WHERE id = ?");
        $user_stmt->bind_param('i', $userId);
        $user_stmt->execute();
        $email = $user_stmt->get_result()->fetch_assoc()['email'] ?? null;
        $user_stmt->close();

        if ($email) {
            send_app_email($email, $emailSubject, $emailBody ?? $message);
        }
    }
}

/**
 * Icon + color-variant lookup for a persisted notification's `type` column
 * (see notify_user() above), used by every dashboard's notification bell
 * (student/teacher/hod) so each notification looks distinct instead of the
 * one-size-fits-all bell icon they used to all render with.
 *
 * The 'css' value must match one of the .notif-{success,warning,info,danger}
 * classes in assets/css/style.css. Unknown/future types fall back to a
 * plain info-blue bell rather than looking broken.
 *
 * @return array{icon: string, css: string}
 */
function notif_icon_for_type(string $type): array {
    static $map = [
        'exam_published'          => ['icon' => 'bi-megaphone-fill', 'css' => 'info'],
        'result_ready'            => ['icon' => 'bi-clipboard-check-fill', 'css' => 'success'],
        'grading_needed'          => ['icon' => 'bi-pencil-square', 'css' => 'warning'],
        'parent_linked'           => ['icon' => 'bi-person-heart', 'css' => 'success'],
        'exam_approval_needed'    => ['icon' => 'bi-hourglass-split', 'css' => 'warning'],
        'exam_approved'           => ['icon' => 'bi-check-circle-fill', 'css' => 'success'],
        'exam_rejected'           => ['icon' => 'bi-x-circle-fill', 'css' => 'danger'],
        'result_review_rejected'  => ['icon' => 'bi-arrow-counterclockwise', 'css' => 'danger'],
    ];

    return $map[$type] ?? ['icon' => 'bi-bell-fill', 'css' => 'info'];
}

/**
 * Validate and store an uploaded profile photo, replacing the old one.
 *
 * Also de-duplicated from teacher/dashboard.php and student/dashboard.php.
 * The original logic in both places only checked the file's *extension*
 * (pathinfo(...)['extension']), which proves nothing about what the file
 * actually contains -- a file named "shell.php.jpg" passes an
 * extension-only check. This version additionally sniffs the real MIME
 * type with finfo and confirms getimagesize() can parse it as an actual
 * image before it's accepted. (assets/uploads/ also has a .htaccess
 * blocking script execution as a second layer, but content shouldn't be
 * trusted based on its filename in the first place.)
 *
 * @param array|null $file             A single entry from $_FILES, or null/empty if none was submitted.
 * @param string     $filename_prefix  e.g. "teacher_5" -- used to build the stored filename.
 * @param string|null $current_photo_path Existing DB value, e.g. "assets/uploads/profiles/xyz.jpg".
 * @return array{ok: bool, message: ?string, path: ?string} path is the new (or unchanged) DB value to store.
 */
function handle_profile_photo_upload(?array $file, string $filename_prefix, ?string $current_photo_path): array {
    if (!$file || !isset($file['size']) || $file['size'] <= 0) {
        return ['ok' => true, 'message' => null, 'path' => $current_photo_path];
    }

    $allowed_exts = ['jpg', 'jpeg', 'png'];
    $allowed_mimes = ['image/jpeg', 'image/png'];
    $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    if (!in_array($file_ext, $allowed_exts, true)) {
        return ['ok' => false, 'message' => 'Only JPG, JPEG, and PNG files are allowed.', 'path' => $current_photo_path];
    }
    if ($file['size'] > 2000000) {
        return ['ok' => false, 'message' => 'File size must be less than 2MB.', 'path' => $current_photo_path];
    }

    $real_mime = false;
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $real_mime = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);
        }
    }
    if (!in_array($real_mime, $allowed_mimes, true) || @getimagesize($file['tmp_name']) === false) {
        return ['ok' => false, 'message' => 'The uploaded file is not a valid JPG or PNG image.', 'path' => $current_photo_path];
    }

    $target_dir = __DIR__ . '/../assets/uploads/profiles/';
    $new_filename = $filename_prefix . '_' . bin2hex(random_bytes(8)) . '.' . $file_ext;
    $target_file = $target_dir . $new_filename;

    if (!move_uploaded_file($file['tmp_name'], $target_file)) {
        return ['ok' => false, 'message' => 'Failed to upload profile photo.', 'path' => $current_photo_path];
    }

    if ($current_photo_path && file_exists(__DIR__ . '/../' . $current_photo_path)) {
        unlink(__DIR__ . '/../' . $current_photo_path);
    }

    return ['ok' => true, 'message' => null, 'path' => 'assets/uploads/profiles/' . $new_filename];
}
