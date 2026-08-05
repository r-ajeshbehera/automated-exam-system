<?php
/**
 * Student: take an exam.
 *
 * Rewritten to close two Tier 1 gaps that both required the same
 * underlying fix -- an exam_submissions row now exists from the moment a
 * student opens the exam (status = in_progress), not only once they hit
 * Submit:
 *
 *   1. Text/subjective answers are now actually captured and stored
 *      (answer_text) instead of being rendered as a disabled textarea with
 *      "not supported yet". They're graded later by the teacher --
 *      see teacher/grade_submission.php.
 *   2. Autosave: every answer change is posted to autosave_answer.php in
 *      the background, upserted against the in-progress submission, so a
 *      crashed browser or dropped connection no longer loses the whole
 *      attempt. Final Submit re-upserts everything once more as a safety
 *      net in case the last change wasn't autosaved yet.
 *
 * Also adds, while the same page was already being touched:
 *   - Per-student randomized question order (and per-question option
 *     order for MCQs), generated once when the submission row is created
 *     and stored on it so a page reload shows the same order rather than
 *     re-shuffling.
 *   - A DB-level UNIQUE (exam_id, student_id) constraint (see setup.sql /
 *     migration_tier1.sql) closes the double-submit-via-two-tabs race that
 *     existed before; this page's own check_stmt lookup is now just the
 *     friendly redirect, not the only thing preventing a duplicate.
 *   - The timer is now anchored to started_at (when the row was created)
 *     instead of resetting on every page reload -- previously reloading
 *     the page silently gave the student a fresh full-length timer.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_student();

$conn = db_connect();
$student_id = (int) $_SESSION['user_id'];
$exam_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$error = '';
$success = '';

if (!$exam_id) {
    header('Location: dashboard.php?error=Invalid+exam+ID');
    exit;
}

date_default_timezone_set('UTC');
$now = new DateTime('now', new DateTimeZone('UTC'));

$class_stmt = $conn->prepare("SELECT class_id FROM users WHERE id = ?");
$class_stmt->bind_param('i', $student_id);
$class_stmt->execute();
$student_class_id = $class_stmt->get_result()->fetch_assoc()['class_id'] ?? null;
$class_stmt->close();

$stmt = $conn->prepare("
    SELECT e.title, e.deadline, e.start_at, e.duration_minutes, u.username AS teacher_name
    FROM exams e
    JOIN users u ON e.teacher_id = u.id
    WHERE e.id = ? AND e.status IN ('published', 'republished')
      AND (e.class_id IS NULL OR e.class_id = ?)
");
$class_id_param = $student_class_id ? (int) $student_class_id : 0;
$stmt->bind_param('ii', $exam_id, $class_id_param);
$stmt->execute();
$exam = $stmt->get_result()->fetch_assoc();
if (!$exam) {
    header('Location: dashboard.php?error=Exam+not+found+or+not+published');
    exit;
}

$start_at = $exam['start_at'] ? new DateTime($exam['start_at'], new DateTimeZone('UTC')) : null;
$deadline = $exam['deadline'] ? new DateTime($exam['deadline'], new DateTimeZone('UTC')) : null;

if ($start_at && $now < $start_at) {
    header('Location: dashboard.php?error=Exam+has+not+started+yet');
    exit;
}
if ($deadline && $now > $deadline) {
    header('Location: dashboard.php?error=Exam+deadline+has+passed');
    exit;
}

// Look up (or create) this student's submission row for this exam.
$check_stmt = $conn->prepare("SELECT id, status, started_at, question_order FROM exam_submissions WHERE student_id = ? AND exam_id = ?");
$check_stmt->bind_param('ii', $student_id, $exam_id);
$check_stmt->execute();
$submission_row = $check_stmt->get_result()->fetch_assoc();
$check_stmt->close();

if ($submission_row && $submission_row['status'] !== 'in_progress') {
    header("Location: result_detail.php?submission_id={$submission_row['id']}");
    exit;
}

// Full question set in natural (DB) order -- used both to build the
// randomized order (first visit) and to look up question/option details
// regardless of display order.
$questions_stmt = $conn->prepare("
    SELECT q.id, q.question_text, q.question_type, q.max_marks
    FROM questions q
    WHERE (q.exam_id = ? OR q.id IN (
        SELECT question_id FROM exam_questions WHERE exam_id = ?
    ))
    ORDER BY q.id
");
$questions_stmt->bind_param('ii', $exam_id, $exam_id);
$questions_stmt->execute();
$all_questions = $questions_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$questions_stmt->close();
$questions_by_id = [];
foreach ($all_questions as $q) {
    $questions_by_id[(int) $q['id']] = $q;
}
$question_count = count($all_questions);

$options_by_question = [];
foreach ($all_questions as $q) {
    if (!question_is_option_based($q['question_type'])) {
        continue;
    }
    $opt_stmt = $conn->prepare("SELECT id, option_text FROM question_options WHERE question_id = ?");
    $opt_stmt->bind_param('i', $q['id']);
    $opt_stmt->execute();
    $options_by_question[(int) $q['id']] = $opt_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $opt_stmt->close();
}

if (!$submission_row) {
    // First time opening this exam: create the in-progress row and lock in
    // a randomized question/option order for this student.
    $question_ids = array_keys($questions_by_id);
    shuffle($question_ids);
    $option_order = [];
    foreach ($options_by_question as $qid => $opts) {
        $ids = array_column($opts, 'id');
        shuffle($ids);
        $option_order[$qid] = $ids;
    }
    $question_order_json = json_encode(['q' => $question_ids, 'o' => $option_order]);
    $started_at_now = $now->format('Y-m-d H:i:s');

    $insert_stmt = $conn->prepare("
        INSERT INTO exam_submissions (exam_id, student_id, status, started_at, question_order)
        VALUES (?, ?, 'in_progress', ?, ?)
    ");
    $insert_stmt->bind_param('iiss', $exam_id, $student_id, $started_at_now, $question_order_json);
    if (!$insert_stmt->execute()) {
        // Most likely the UNIQUE(exam_id, student_id) constraint caught a
        // race (e.g. two tabs opening the exam at once) -- re-check rather
        // than erroring out.
        $insert_stmt->close();
        $check_stmt = $conn->prepare("SELECT id, status, started_at, question_order FROM exam_submissions WHERE student_id = ? AND exam_id = ?");
        $check_stmt->bind_param('ii', $student_id, $exam_id);
        $check_stmt->execute();
        $submission_row = $check_stmt->get_result()->fetch_assoc();
        $check_stmt->close();
        if (!$submission_row || $submission_row['status'] !== 'in_progress') {
            header('Location: dashboard.php?error=' . urlencode('Could not start this exam. Please try again.'));
            exit;
        }
    } else {
        $insert_stmt->close();
        $submission_row = [
            'id' => $conn->insert_id,
            'status' => 'in_progress',
            'started_at' => $started_at_now,
            'question_order' => $question_order_json,
        ];
    }
}

$submission_id = (int) $submission_row['id'];
$started_at = new DateTime($submission_row['started_at'], new DateTimeZone('UTC'));

$order = json_decode($submission_row['question_order'] ?? '', true);
$ordered_question_ids = is_array($order['q'] ?? null) ? $order['q'] : array_keys($questions_by_id);
// Drop any ids that no longer exist (question deleted after the student
// started) and append any that were added after they started, so the page
// never silently hides a question.
$ordered_question_ids = array_values(array_intersect($ordered_question_ids, array_keys($questions_by_id)));
$missing_ids = array_diff(array_keys($questions_by_id), $ordered_question_ids);
$ordered_question_ids = array_merge($ordered_question_ids, array_values($missing_ids));

$stored_option_order = is_array($order['o'] ?? null) ? $order['o'] : [];

// Preload any previously autosaved (or now being re-submitted) answers so
// the form re-renders with the student's progress intact.
$existing_answers = [];
$ea_stmt = $conn->prepare("SELECT question_id, selected_option_id, answer_text FROM student_answers WHERE submission_id = ?");
$ea_stmt->bind_param('i', $submission_id);
$ea_stmt->execute();
$ea_res = $ea_stmt->get_result();
while ($row = $ea_res->fetch_assoc()) {
    $existing_answers[(int) $row['question_id']] = $row;
}
$ea_stmt->close();

// Timer anchored to when the row was created, not "now" -- reloading the
// page must not grant extra time.
$exam_duration = $exam['duration_minutes'] ? ((int) $exam['duration_minutes'] * 60) : ($question_count * 60);
$elapsed_seconds = $now->getTimestamp() - $started_at->getTimestamp();
$duration_remaining = max(0, $exam_duration - $elapsed_seconds);
$deadline_timestamp = $deadline ? $deadline->getTimestamp() : null;

$has_text_questions = false;
foreach ($all_questions as $q) {
    if (!question_is_option_based($q['question_type'])) {
        $has_text_questions = true;
        break;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $submit_now = new DateTime('now', new DateTimeZone('UTC'));
    $submit_at = $submit_now->format('Y-m-d H:i:s');
    $final_status = $has_text_questions ? 'submitted' : 'graded';

    $update_stmt = $conn->prepare("UPDATE exam_submissions SET status = ?, submitted_at = ? WHERE id = ? AND student_id = ?");
    $update_stmt->bind_param('ssii', $final_status, $submit_at, $submission_id, $student_id);

    if ($update_stmt->execute()) {
        $mcq_answer_stmt = $conn->prepare("
            INSERT INTO student_answers (submission_id, question_id, selected_option_id)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE selected_option_id = VALUES(selected_option_id), answer_text = NULL
        ");
        $text_answer_stmt = $conn->prepare("
            INSERT INTO student_answers (submission_id, question_id, answer_text)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE answer_text = VALUES(answer_text)
        ");

        if (isset($_POST['answers']) && is_array($_POST['answers'])) {
            foreach ($_POST['answers'] as $question_id => $value) {
                $question_id = filter_var($question_id, FILTER_VALIDATE_INT);
                if (!$question_id || !isset($questions_by_id[$question_id])) {
                    continue;
                }
                if (question_is_option_based($questions_by_id[$question_id]['question_type'])) {
                    $option_id = filter_var($value, FILTER_VALIDATE_INT);
                    if ($option_id) {
                        $mcq_answer_stmt->bind_param('iii', $submission_id, $question_id, $option_id);
                        $mcq_answer_stmt->execute();
                    }
                } else {
                    $text_value = trim((string) $value);
                    if ($text_value !== '') {
                        $text_answer_stmt->bind_param('iis', $submission_id, $question_id, $text_value);
                        $text_answer_stmt->execute();
                    }
                }
            }
        }
        $mcq_answer_stmt->close();
        $text_answer_stmt->close();

        // Fully auto-graded (no text questions): let the student know their
        // result is ready right away. Mixed/text exams wait for the
        // teacher to finish manual grading (see teacher/grade_submission.php).
        if (!$has_text_questions) {
            notify_user(
                $conn,
                $student_id,
                'result_ready',
                'Your result for "' . $exam['title'] . '" is ready.',
                'student/result_detail.php?submission_id=' . $submission_id,
                'Your exam result is ready',
                'Your result for "' . $exam['title'] . '" has been graded and is ready to view.'
            );
        } else {
            // Let the teacher know a submission is waiting on manual grading.
            $teacher_stmt = $conn->prepare("SELECT teacher_id FROM exams WHERE id = ?");
            $teacher_stmt->bind_param('i', $exam_id);
            $teacher_stmt->execute();
            $teacher_row = $teacher_stmt->get_result()->fetch_assoc();
            $teacher_stmt->close();
            if ($teacher_row) {
                notify_user(
                    $conn,
                    (int) $teacher_row['teacher_id'],
                    'grading_needed',
                    'A new submission for "' . $exam['title'] . '" needs manual grading.',
                    'teacher/grade_submission.php?submission_id=' . $submission_id
                );
            }
        }

        $success = "Exam Submitted Successfully!";
    } else {
        $error = "Failed to submit exam: " . $update_stmt->error;
    }
    $update_stmt->close();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Take Exam - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body oncontextmenu="return false;">
    <nav class="navbar navbar-expand-lg">
        <div class="container-fluid">
            <a class="navbar-brand" href="<?php echo SITE_URL; ?>/student/dashboard.php">AES - Student</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="dashboard.php">Dashboard</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo SITE_URL; ?>/auth/logout.php">Logout</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div class="exam-container">
        <h2 class="text-center mb-4">Take Exam: <?php echo htmlspecialchars($exam['title']); ?></h2>
        <p class="teacher-info">Created by: <strong><?php echo htmlspecialchars($exam['teacher_name']); ?></strong></p>
        <p class="text-center">Start Time: <strong><?php echo $exam['start_at'] ? date('F j, Y g:i A', strtotime($exam['start_at']) + 19800) : 'Immediate'; ?></strong></p>
        <p class="text-center">Deadline: <strong><?php echo $exam['deadline'] ? date('F j, Y g:i A', strtotime($exam['deadline']) + 19800) : 'No Deadline'; ?></strong></p>
        <p class="timer" id="timer">Time Remaining: Calculating...</p>
        <p class="text-center autosave-indicator" id="autosaveIndicator">&nbsp;</p>

        <?php if ($question_count === 0): ?>
            <div class="alert alert-warning">
                No questions have been assigned to this exam yet. Please contact your teacher.
            </div>
        <?php else: ?>
            <div class="score-card" id="scoreCard">
                <div>
                    <h5>Total Questions</h5>
                    <p id="totalQuestions"><?php echo $question_count; ?></p>
                </div>
                <div>
                    <h5>Answered</h5>
                    <p id="answeredQuestions">0</p>
                </div>
                <div>
                    <h5>Remaining</h5>
                    <p id="remainingQuestions"><?php echo $question_count; ?></p>
                </div>
            </div>

            <?php if ($error): ?>
                <div class="alert alert-danger" id="alertMessage"><?php echo $error; ?></div>
            <?php endif; ?>
            <?php if ($success): ?>
                <div class="alert alert-success" id="alertMessage"><?php echo $success; ?></div>
            <?php endif; ?>

            <?php if (!$success): ?>
                <form method="POST" id="examForm">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="auto_submit" id="autoSubmit" value="0">
                    <?php
                    $question_number = 1;
                    foreach ($ordered_question_ids as $qid):
                        $question = $questions_by_id[$qid];
                        $existing = $existing_answers[$qid] ?? null;
                    ?>
                        <div class="question-box" id="question_<?php echo $question['id']; ?>" data-question-id="<?php echo $question['id']; ?>" data-question-type="<?php echo htmlspecialchars($question['question_type']); ?>">
                            <p><strong>Question <?php echo $question_number++; ?>: <?php echo htmlspecialchars($question['question_text']); ?></strong></p>
                            <?php if (question_is_option_based($question['question_type'])):
                                $options = $options_by_question[$qid] ?? [];
                                $options_by_id = [];
                                foreach ($options as $opt) {
                                    $options_by_id[(int) $opt['id']] = $opt;
                                }
                                $ordered_option_ids = $stored_option_order[$qid] ?? array_keys($options_by_id);
                                $ordered_option_ids = array_values(array_intersect($ordered_option_ids, array_keys($options_by_id)));
                                $selected_option = $existing['selected_option_id'] ?? null;
                            ?>
                                <?php foreach ($ordered_option_ids as $option_id): $option = $options_by_id[$option_id]; ?>
                                    <div class="form-check">
                                        <input type="radio" name="answers[<?php echo $question['id']; ?>]" value="<?php echo $option['id']; ?>"
                                               class="form-check-input answer-input" id="option_<?php echo $option['id']; ?>"
                                               data-question-id="<?php echo $question['id']; ?>"
                                               <?php echo ((int) $selected_option === (int) $option['id']) ? 'checked' : ''; ?>>
                                        <label class="form-check-label" for="option_<?php echo $option['id']; ?>">
                                            <?php echo htmlspecialchars($option['option_text']); ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <textarea name="answers[<?php echo $question['id']; ?>]" class="form-control answer-input" rows="4"
                                          data-question-id="<?php echo $question['id']; ?>"
                                          placeholder="Type your answer here..."><?php echo htmlspecialchars($existing['answer_text'] ?? ''); ?></textarea>
                                <small class="text-muted">This is a subjective/text answer -- your teacher will grade it manually.</small>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <div class="text-center">
                        <button type="submit" class="btn btn-submit" id="submitBtn">Submit Exam</button>
                        <a href="dashboard.php" class="btn btn-secondary btn-submit" id="backBtn">Back to Dashboard</a>
                    </div>
                </form>
            <?php else: ?>
                <div class="text-center">
                    <a href="result_detail.php?submission_id=<?php echo $submission_id; ?>" class="btn btn-submit">View Results</a>
                    <a href="dashboard.php" class="btn btn-secondary btn-submit">Back to Dashboard</a>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <footer class="footer mt-auto py-3">
        <div class="text-center">
            <p class="footer-text mb-0">© <?php echo date('Y'); ?> AES | Designed by <a href="https://github.com/r-ajeshbehera" target="_blank">Rajesh Behera</a></p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    <script>
        <?php if ($question_count > 0 && !$success): ?>
        const IST_OFFSET = 19800000; // UTC+05:30 in milliseconds
        let durationTimeLeft = <?php echo $duration_remaining; ?>;
        const deadlineTimestamp = <?php echo $deadline_timestamp ? $deadline_timestamp * 1000 : 'null'; ?>;
        const timerElement = document.getElementById('timer');
        const form = document.getElementById('examForm');
        const autoSubmitInput = document.getElementById('autoSubmit');
        let examStarted = true;
        let isAutoSubmitting = false;

        function updateTimer() {
            if (isAutoSubmitting) return;

            const nowUTC = Date.now();
            const nowIST = nowUTC + IST_OFFSET;
            let timeLeft;

            if (deadlineTimestamp) {
                const deadlineTimeLeft = Math.max(0, Math.floor((deadlineTimestamp + IST_OFFSET - nowIST) / 1000));
                timeLeft = Math.min(durationTimeLeft, deadlineTimeLeft);
            } else {
                timeLeft = durationTimeLeft;
            }

            if (timeLeft > 0) {
                let minutes = Math.floor(timeLeft / 60);
                let seconds = timeLeft % 60;
                timerElement.textContent = `Time Remaining: ${minutes}:${seconds < 10 ? '0' + seconds : seconds}`;
                durationTimeLeft--;
                setTimeout(updateTimer, 1000);
            } else {
                isAutoSubmitting = true;
                examStarted = false;
                timerElement.textContent = 'Time Out!';
                setTimeout(() => {
                    timerElement.textContent = 'Submitting...';
                    setTimeout(() => {
                        autoSubmitInput.value = '1';
                        form.submit();
                    }, 2000);
                }, 1000);
            }
        }
        updateTimer();

        const totalQuestions = <?php echo $question_count; ?>;
        const answeredElement = document.getElementById('answeredQuestions');
        const remainingElement = document.getElementById('remainingQuestions');
        const autosaveIndicator = document.getElementById('autosaveIndicator');
        const submissionId = <?php echo $submission_id; ?>;
        const csrfToken = <?php echo json_encode(csrf_token()); ?>;

        function countAnswered() {
            let count = 0;
            document.querySelectorAll('.question-box').forEach(function (box) {
                const type = box.getAttribute('data-question-type');
                if (type === 'mcq' || type === 'true_false') {
                    if (box.querySelector('input.answer-input:checked')) count++;
                } else {
                    const ta = box.querySelector('textarea.answer-input');
                    if (ta && ta.value.trim() !== '') count++;
                }
            });
            return count;
        }

        function updateScoreCard() {
            const answered = countAnswered();
            answeredElement.textContent = answered;
            remainingElement.textContent = totalQuestions - answered;
        }
        updateScoreCard();

        function showSaved(ok) {
            autosaveIndicator.textContent = ok ? 'Saved' : 'Could not save last answer -- will retry on submit.';
            autosaveIndicator.className = 'text-center autosave-indicator ' + (ok ? 'text-success' : 'text-warning');
        }

        function autosaveAnswer(questionId, type, value) {
            const body = new URLSearchParams();
            body.set('csrf_token', csrfToken);
            body.set('submission_id', submissionId);
            body.set('question_id', questionId);
            body.set('type', type);
            body.set('value', value);

            fetch('autosave_answer.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
            }).then(function (resp) {
                showSaved(resp.ok);
            }).catch(function () {
                showSaved(false);
            });
        }

        document.querySelectorAll('input.answer-input[type="radio"]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                updateScoreCard();
                autosaveAnswer(this.getAttribute('data-question-id'), 'mcq', this.value);
            });
        });

        let textareaTimers = {};
        document.querySelectorAll('textarea.answer-input').forEach(function (ta) {
            ta.addEventListener('input', function () {
                updateScoreCard();
                const qid = this.getAttribute('data-question-id');
                clearTimeout(textareaTimers[qid]);
                const value = this.value;
                textareaTimers[qid] = setTimeout(function () {
                    autosaveAnswer(qid, 'text', value);
                }, 1200);
            });
        });

        const submitBtn = document.getElementById('submitBtn');
        form.addEventListener('submit', function(e) {
            submitBtn.disabled = true;
            examStarted = false;
            if (!isAutoSubmitting) {
                isAutoSubmitting = true;
            }
        });

        const backBtn = document.getElementById('backBtn');
        backBtn.addEventListener('click', function(e) {
            e.preventDefault();
            if (examStarted) {
                if (confirm('Are you sure you want to leave? Your progress is autosaved and you can resume this exam later.')) {
                    window.location.href = this.href;
                }
            } else {
                window.location.href = this.href;
            }
        });

        let tabHidden = false;
        document.addEventListener('visibilitychange', function () {
            if (document.hidden && examStarted && !isAutoSubmitting) {
                tabHidden = true;
                const qs = new URLSearchParams();
                qs.set('csrf_token', csrfToken);
                qs.set('submission_id', submissionId);
                qs.set('event', 'tab_hidden');
                navigator.sendBeacon && navigator.sendBeacon('log_integrity_event.php', qs.toString());
            }
        });

        window.addEventListener('beforeunload', function(e) {
            if (examStarted && !isAutoSubmitting) {
                const confirmationMessage = 'Your progress is autosaved. Are you sure you want to leave?';
                e.returnValue = confirmationMessage;
                return confirmationMessage;
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'PrintScreen' || (e.ctrlKey && (e.key === 's' || e.key === 'p')) || (e.metaKey && e.key === 's')) {
                e.preventDefault();
                alert('Screenshots are not allowed during the exam.');
            }
        });

        document.addEventListener('contextmenu', function(e) {
            e.preventDefault();
            alert('Right-click is disabled during the exam.');
        });
        <?php endif; ?>

        document.addEventListener('DOMContentLoaded', function() {
            // Flash-message auto-dismiss/toast styling is now handled
            // uniformly by assets/js/alerts.js (loaded above). This page
            // still needs its own timer, independent of that, to send the
            // student to their result page shortly after a successful
            // submission.
            <?php if ($success): ?>
            setTimeout(function() {
                window.location.href = 'result_detail.php?submission_id=<?php echo $submission_id; ?>';
            }, 2500);
            <?php endif; ?>
        });
    </script>
</body>
</html>

<?php
$stmt->close();
$conn->close();
?>
