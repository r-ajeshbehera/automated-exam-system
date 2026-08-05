<?php
/**
 * Grade the text/subjective answers in one submission. Reachable by the
 * exam's own teacher, or by an Examiner (the examiner role can grade any
 * exam's submissions system-wide, per the grade_submissions permission in
 * migration_tier4.sql -- it deliberately has no exam-authoring rights, only
 * grading, so this file is shared rather than duplicated for examiner/).
 *
 * MCQ questions are shown read-only (already auto-scored, nothing to
 * grade). Each text question gets a marks input (capped at the question's
 * max_marks) and an optional feedback note. Saving recomputes the
 * submission's overall grading status via compute_exam_score(): once every
 * text answer has a mark, the submission flips from 'submitted' to
 * 'graded' and the student is notified their result is ready.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_login();
if (!is_teacher() && !is_examiner()) {
    header('Location: ' . dashboard_url_for_role($_SESSION['role']) . '?error=Access+denied');
    exit;
}
$acting_as_examiner = is_examiner();

$conn = db_connect();
$teacher_id = (int) $_SESSION['user_id'];
$submission_id = filter_input(INPUT_GET, 'submission_id', FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'submission_id', FILTER_VALIDATE_INT);
$error = '';
$saved = false;

if (!$submission_id) {
    header('Location: view_results.php?error=' . urlencode('Invalid submission.'));
    exit;
}

$stmt = $conn->prepare("
    SELECT es.id, es.exam_id, es.status, es.submitted_at, e.title, e.teacher_id, e.pass_percentage,
           u.username AS student_name
    FROM exam_submissions es
    JOIN exams e ON es.exam_id = e.id
    JOIN users u ON es.student_id = u.id
    WHERE es.id = ?
");
$stmt->bind_param('i', $submission_id);
$stmt->execute();
$submission = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$submission || (!$acting_as_examiner && (int) $submission['teacher_id'] !== $teacher_id)) {
    $conn->close();
    header('Location: view_results.php?error=' . urlencode('That submission was not found.'));
    exit;
}
if ($submission['status'] === 'in_progress') {
    $conn->close();
    header('Location: view_results.php?error=' . urlencode('That student has not submitted this exam yet.'));
    exit;
}

$exam_id = (int) $submission['exam_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $max_marks_stmt = $conn->prepare("
        SELECT id, max_marks FROM questions
        WHERE question_type NOT IN ('mcq', 'true_false') AND (exam_id = ? OR id IN (SELECT question_id FROM exam_questions WHERE exam_id = ?))
    ");
    $max_marks_stmt->bind_param('ii', $exam_id, $exam_id);
    $max_marks_stmt->execute();
    $text_questions = $max_marks_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $max_marks_stmt->close();

    $grade_stmt = $conn->prepare("
        UPDATE student_answers
        SET marks_obtained = ?, teacher_feedback = ?, graded_by = ?, graded_at = NOW()
        WHERE submission_id = ? AND question_id = ?
    ");

    foreach ($text_questions as $tq) {
        $qid = (int) $tq['id'];
        $max = (float) $tq['max_marks'];
        if (!isset($_POST['marks'][$qid])) {
            continue;
        }
        $marks = filter_var($_POST['marks'][$qid], FILTER_VALIDATE_FLOAT);
        if ($marks === false || $marks < 0) {
            $marks = 0.0;
        }
        $marks = min($marks, $max);
        $feedback = trim((string) ($_POST['feedback'][$qid] ?? ''));

        // Make sure a student_answers row exists even if the student left
        // this question blank, so it can still be marked (0 marks, "no
        // answer given").
        $ensure_stmt = $conn->prepare("INSERT IGNORE INTO student_answers (submission_id, question_id) VALUES (?, ?)");
        $ensure_stmt->bind_param('ii', $submission_id, $qid);
        $ensure_stmt->execute();
        $ensure_stmt->close();

        $grade_stmt->bind_param('dsiii', $marks, $feedback, $teacher_id, $submission_id, $qid);
        $grade_stmt->execute();
    }
    $grade_stmt->close();

    // Examiner result-review gate (Tier 8, opt-in per exam): tolerates a
    // database that predates migration_tier8.sql -- defaults to false, so
    // grading behaves exactly as it did before this feature existed.
    $requires_examiner_review = false;
    try {
        $exam_flag_stmt = $conn->prepare("SELECT requires_examiner_review FROM exams WHERE id = ?");
        $exam_flag_stmt->bind_param('i', $exam_id);
        $exam_flag_stmt->execute();
        $requires_examiner_review = !empty($exam_flag_stmt->get_result()->fetch_assoc()['requires_examiner_review']);
        $exam_flag_stmt->close();
    } catch (mysqli_sql_exception $e) {
        error_log('grade_submission.php: exams.requires_examiner_review unavailable (has migration_tier8.sql been run?): ' . $e->getMessage());
    }

    $score = compute_exam_score($conn, $exam_id, $submission_id);
    if ($score['fully_graded'] && $submission['status'] !== 'graded') {
        $update_stmt = $conn->prepare("UPDATE exam_submissions SET status = 'graded' WHERE id = ?");
        $update_stmt->bind_param('i', $submission_id);
        $update_stmt->execute();
        $update_stmt->close();
        $submission['status'] = 'graded';

        if ($requires_examiner_review) {
            try {
                $review_stmt = $conn->prepare("
                    UPDATE exam_submissions SET result_approval_status = 'pending', result_rejection_reason = NULL
                    WHERE id = ? AND result_approval_status IN ('not_required', 'rejected')
                ");
                $review_stmt->bind_param('i', $submission_id);
                $review_stmt->execute();
                $review_stmt->close();
            } catch (mysqli_sql_exception $e) {
                error_log('grade_submission.php: could not set result_approval_status (has migration_tier8.sql been run?): ' . $e->getMessage());
            }
        }

        $student_stmt = $conn->prepare("SELECT student_id FROM exam_submissions WHERE id = ?");
        $student_stmt->bind_param('i', $submission_id);
        $student_stmt->execute();
        $student_row = $student_stmt->get_result()->fetch_assoc();
        $student_stmt->close();
        if ($student_row) {
            $ready_message = $requires_examiner_review
                ? 'Your result for "' . $submission['title'] . '" has been graded and is pending final review.'
                : 'Your result for "' . $submission['title'] . '" is ready.';
            notify_user(
                $conn,
                (int) $student_row['student_id'],
                'result_ready',
                $ready_message,
                'student/result_detail.php?submission_id=' . $submission_id,
                'Your exam result is ready',
                $ready_message
            );
        }
    } elseif ($score['fully_graded'] && $submission['status'] === 'graded' && $requires_examiner_review) {
        // Re-graded after an examiner sent it back -- queue it for another
        // review instead of leaving it stuck as 'rejected' forever.
        try {
            $review_stmt = $conn->prepare("
                UPDATE exam_submissions SET result_approval_status = 'pending', result_rejection_reason = NULL
                WHERE id = ? AND result_approval_status = 'rejected'
            ");
            $review_stmt->bind_param('i', $submission_id);
            $review_stmt->execute();
            $review_stmt->close();
        } catch (mysqli_sql_exception $e) {
            error_log('grade_submission.php: could not reset result_approval_status (has migration_tier8.sql been run?): ' . $e->getMessage());
        }
    }
    $saved = true;
}

$questions_stmt = $conn->prepare("
    SELECT q.id, q.question_text, q.question_type, q.max_marks
    FROM questions q
    WHERE q.exam_id = ? OR q.id IN (SELECT question_id FROM exam_questions WHERE exam_id = ?)
    ORDER BY q.id
");
$questions_stmt->bind_param('ii', $exam_id, $exam_id);
$questions_stmt->execute();
$questions = $questions_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$questions_stmt->close();

$answers_stmt = $conn->prepare("
    SELECT sa.question_id, sa.selected_option_id, sa.answer_text, sa.marks_obtained, sa.teacher_feedback,
           qo.option_text AS selected_text, qo.is_correct
    FROM student_answers sa
    LEFT JOIN question_options qo ON sa.selected_option_id = qo.id
    WHERE sa.submission_id = ?
");
$answers_stmt->bind_param('i', $submission_id);
$answers_stmt->execute();
$answers = [];
$res = $answers_stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $answers[(int) $row['question_id']] = $row;
}
$answers_stmt->close();

$options_by_question = [];
foreach ($questions as $q) {
    if (!question_is_option_based($q['question_type'])) {
        continue;
    }
    $opt_stmt = $conn->prepare("SELECT id, option_text, is_correct FROM question_options WHERE question_id = ?");
    $opt_stmt->bind_param('i', $q['id']);
    $opt_stmt->execute();
    $options_by_question[$q['id']] = $opt_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $opt_stmt->close();
}

$integrity_stmt = $conn->prepare("SELECT COUNT(*) AS c FROM exam_integrity_events WHERE submission_id = ?");
$integrity_stmt->bind_param('i', $submission_id);
$integrity_stmt->execute();
$integrity_count = (int) ($integrity_stmt->get_result()->fetch_assoc()['c'] ?? 0);
$integrity_stmt->close();

$score = compute_exam_score($conn, $exam_id, $submission_id);
$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Grade Submission - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <?php
    $page_header_title = 'Grade Submission';
    $page_header_back = $acting_as_examiner ? SITE_URL . '/examiner/dashboard.php' : 'dashboard.php';
    require __DIR__ . '/../includes/page_header.php';
    ?>

    <div class="container py-4">
        <a href="<?php echo $acting_as_examiner ? SITE_URL . '/examiner/dashboard.php' : 'view_results.php?exam_id=' . $exam_id; ?>" class="btn btn-outline-secondary btn-custom mb-3"><i class="bi bi-arrow-left"></i> Back</a>

        <?php if ($saved): ?>
            <div class="alert alert-success" id="alertMessage">Grades saved.</div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header">
                <i class="bi bi-pencil-square"></i> <?php echo htmlspecialchars($submission['title']); ?>
                <div class="teacher-name">
                    Student: <?php echo htmlspecialchars($submission['student_name']); ?>
                    &middot; Submitted <?php echo $submission['submitted_at'] ? date('F j, Y, g:i A', strtotime($submission['submitted_at'])) : '—'; ?>
                    &middot; Status: <span class="badge-pill <?php echo $submission['status'] === 'graded' ? 'badge-pass' : 'badge-fail'; ?>"><?php echo ucfirst($submission['status']); ?></span>
                    <?php if ($integrity_count > 0): ?>
                        &middot; <span class="text-warning"><i class="bi bi-exclamation-triangle"></i> Left exam window <?php echo $integrity_count; ?>x</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <div class="score-card mb-4">
                    <div>
                        <h5>Marks</h5>
                        <p><?php echo number_format($score['earned'], 2); ?>/<?php echo number_format($score['total'], 2); ?></p>
                    </div>
                    <div>
                        <h5>Percentage</h5>
                        <p><?php echo $score['fully_graded'] ? number_format($score['percent'], 2) . '%' : 'Pending'; ?></p>
                    </div>
                    <div>
                        <h5>MCQ Correct</h5>
                        <p><?php echo $score['mcq_correct']; ?>/<?php echo $score['mcq_total']; ?></p>
                    </div>
                    <div>
                        <h5>Text Graded</h5>
                        <p><?php echo $score['text_graded']; ?>/<?php echo $score['text_total']; ?></p>
                    </div>
                </div>

                <form method="POST">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="submission_id" value="<?php echo $submission_id; ?>">

                    <?php foreach ($questions as $index => $question):
                        $qid = (int) $question['id'];
                        $answer = $answers[$qid] ?? null;
                    ?>
                        <div class="mb-4 pb-3 border-bottom">
                            <p><strong>Question <?php echo $index + 1; ?>: <?php echo htmlspecialchars($question['question_text']); ?></strong>
                                <span class="text-muted">(<?php echo number_format((float) $question['max_marks'], 2); ?> marks)</span>
                            </p>

                            <?php if (question_is_option_based($question['question_type'])):
                                $options = $options_by_question[$qid] ?? [];
                            ?>
                                <p><strong>Student's Answer:</strong>
                                    <?php if ($answer && $answer['selected_option_id']): ?>
                                        <span class="<?php echo $answer['is_correct'] ? 'correct' : 'incorrect'; ?>">
                                            <?php echo htmlspecialchars($answer['selected_text'] ?? 'N/A'); ?>
                                        </span>
                                        (auto-graded: <?php echo $answer['is_correct'] ? 'correct' : 'incorrect'; ?>)
                                    <?php else: ?>
                                        <span class="unanswered">Not Answered</span>
                                    <?php endif; ?>
                                </p>
                            <?php else: ?>
                                <div class="p-3 mb-2" style="background:#f8f9fa;border-radius:8px;">
                                    <?php if ($answer && $answer['answer_text']): ?>
                                        <?php echo nl2br(htmlspecialchars($answer['answer_text'])); ?>
                                    <?php else: ?>
                                        <em class="text-muted">No answer given.</em>
                                    <?php endif; ?>
                                </div>
                                <div class="row g-2">
                                    <div class="col-sm-3">
                                        <label class="form-label">Marks (max <?php echo number_format((float) $question['max_marks'], 2); ?>)</label>
                                        <input type="number" step="0.5" min="0" max="<?php echo (float) $question['max_marks']; ?>"
                                               name="marks[<?php echo $qid; ?>]" class="form-control"
                                               value="<?php echo $answer && $answer['marks_obtained'] !== null ? (float) $answer['marks_obtained'] : ''; ?>">
                                    </div>
                                    <div class="col-sm-9">
                                        <label class="form-label">Feedback (optional)</label>
                                        <input type="text" name="feedback[<?php echo $qid; ?>]" class="form-control"
                                               value="<?php echo htmlspecialchars($answer['teacher_feedback'] ?? ''); ?>">
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <button type="submit" class="btn btn-primary btn-custom"><i class="bi bi-save"></i> Save Grades</button>
                </form>
            </div>
        </div>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
</body>
</html>
