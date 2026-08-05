<?php
/**
 * Student: full per-question review for one past submission.
 *
 * The detail half of the My Results list -> detail flow (see
 * view_exams.php). Question review logic (options, correct vs. selected,
 * text-question fallback) is carried over unchanged from the old combined
 * page; only the score/grade/pass-fail summary at the top and the
 * list->detail navigation are new.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_student();

$conn = db_connect();
$student_id = (int) $_SESSION['user_id'];
$submission_id = filter_input(INPUT_GET, 'submission_id', FILTER_VALIDATE_INT);

if (!$submission_id) {
    header('Location: view_exams.php?error=' . urlencode('Invalid result.'));
    exit;
}

$stmt = $conn->prepare("
    SELECT es.id AS submission_id, es.exam_id, es.submitted_at, e.title, e.pass_percentage, u.username AS teacher_name
    FROM exam_submissions es
    JOIN exams e ON es.exam_id = e.id
    JOIN users u ON e.teacher_id = u.id
    WHERE es.id = ? AND es.student_id = ?
");
$stmt->bind_param('ii', $submission_id, $student_id);
$stmt->execute();
$submission = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$submission) {
    $conn->close();
    header('Location: view_exams.php?error=' . urlencode('That result was not found.'));
    exit;
}

$exam_id = (int) $submission['exam_id'];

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
$answers_result = $answers_stmt->get_result();
$answers = [];
while ($answer = $answers_result->fetch_assoc()) {
    $answers[$answer['question_id']] = $answer;
}
$answers_stmt->close();

$score = compute_exam_score($conn, $exam_id, $submission_id);
$grade = exam_grade_letter($score['percent']);
$pass = exam_pass_status($score['percent'], (float) $submission['pass_percentage']);

// Examiner result-review gate (Tier 8, opt-in per exam): if the exam
// requires it and an examiner hasn't approved this submission yet, treat
// it the same as "not fully graded" for display purposes -- the student
// sees a provisional/pending state instead of the final score.
$review_gate = get_result_review_gate($conn, $exam_id, $submission_id);
$awaiting_review = result_awaiting_examiner_review($review_gate);
$score['fully_graded'] = $score['fully_graded'] && !$awaiting_review;

$options_by_question = [];
foreach ($questions as $question) {
    if (!question_is_option_based($question['question_type'])) {
        continue;
    }
    $options_stmt = $conn->prepare("SELECT id, option_text, is_correct FROM question_options WHERE question_id = ?");
    $options_stmt->bind_param('i', $question['id']);
    $options_stmt->execute();
    $options_by_question[$question['id']] = $options_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $options_stmt->close();
}

if ($score['percent'] >= 80) {
    $performance_class = 'excellent';
    $performance_message = 'Excellent! Keep up the great work!';
} elseif ($score['percent'] >= 50) {
    $performance_class = 'good';
    $performance_message = "Good effort! You're on the right track!";
} else {
    $performance_class = 'needs-improvement';
    $performance_message = 'Needs improvement. Practice makes perfect!';
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($submission['title']); ?> - Result - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <?php $page_header_title = 'Result Detail'; require __DIR__ . '/../includes/page_header.php'; ?>

    <div class="container py-4">
        <a href="view_exams.php" class="btn btn-outline-secondary btn-custom mb-3"><i class="bi bi-arrow-left"></i> Back to My Results</a>

        <div class="card">
            <div class="card-header">
                <i class="bi bi-file-earmark-text"></i> <?php echo htmlspecialchars($submission['title']); ?>
                <div class="teacher-name">By: <?php echo htmlspecialchars($submission['teacher_name']); ?> &middot; Submitted <?php echo date('F j, Y, g:i A', strtotime($submission['submitted_at'])); ?></div>
            </div>
            <div class="card-body">
                <?php if ($awaiting_review): ?>
                    <div class="alert alert-warning">
                        <i class="bi bi-hourglass-split"></i> Your result has been graded and is awaiting final review before it's released.
                    </div>
                <?php elseif (!$score['fully_graded']): ?>
                    <div class="alert alert-warning">
                        <i class="bi bi-hourglass-split"></i> Your teacher hasn't finished grading this exam's text answers yet. The score below is provisional.
                    </div>
                <?php endif; ?>
                <div class="score-card">
                    <div>
                        <h5>Marks</h5>
                        <p><?php echo number_format($score['earned'], 2); ?>/<?php echo number_format($score['total'], 2); ?></p>
                    </div>
                    <div>
                        <h5>Percentage</h5>
                        <p><?php echo $score['fully_graded'] ? number_format($score['percent'], 2) . '%' : 'Pending'; ?></p>
                    </div>
                    <div>
                        <h5>Grade</h5>
                        <p><?php echo $score['fully_graded'] ? htmlspecialchars($grade) : '—'; ?></p>
                    </div>
                    <div>
                        <h5>Result</h5>
                        <p><?php echo $score['fully_graded'] ? htmlspecialchars($pass['label']) : '—'; ?></p>
                    </div>
                </div>

                <?php if ($score['fully_graded']): ?>
                <div class="performance-box <?php echo $performance_class; ?>">
                    <?php echo $performance_message; ?>
                </div>
                <?php if ($pass['status'] === 'pass'): ?>
                    <a href="certificate.php?submission_id=<?php echo (int) $submission_id; ?>" class="btn btn-outline-primary btn-custom mb-3"><i class="bi bi-award"></i> Download Certificate</a>
                <?php endif; ?>
                <?php endif; ?>

                <div class="question-details">
                    <h5>Your Answers</h5>
                    <?php foreach ($questions as $index => $question): ?>
                        <div class="mb-3">
                            <p><strong>Question <?php echo $index + 1; ?>: <?php echo htmlspecialchars($question['question_text']); ?></strong></p>
                            <?php if (question_is_option_based($question['question_type'])):
                                $options = $options_by_question[$question['id']] ?? [];
                                $correct_options = array_filter($options, function ($opt) {
                                    return $opt['is_correct'];
                                });
                            ?>
                                <p><strong>Your Answer:</strong>
                                    <?php if (isset($answers[$question['id']])): ?>
                                        <span class="<?php echo $answers[$question['id']]['is_correct'] ? 'correct' : 'incorrect'; ?>">
                                            <?php echo htmlspecialchars($answers[$question['id']]['selected_text'] ?? 'N/A'); ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="unanswered">Not Answered</span>
                                    <?php endif; ?>
                                </p>

                                <p><strong>Correct Answer(s):</strong>
                                    <span class="correct">
                                        <?php echo implode(', ', array_map(function ($opt) {
                                            return htmlspecialchars($opt['option_text']);
                                        }, $correct_options)); ?>
                                    </span>
                                </p>

                                <p><strong>All Options:</strong></p>
                                <ul>
                                    <?php foreach ($options as $option): ?>
                                        <li>
                                            <?php echo htmlspecialchars($option['option_text']); ?>
                                            <?php if ($option['is_correct']): ?>
                                                <span class="text-success">(Correct)</span>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else:
                                $text_answer = $answers[$question['id']] ?? null;
                            ?>
                                <p><strong>Your Answer:</strong></p>
                                <div class="p-3 mb-2" style="background:#f8f9fa;border-radius:8px;">
                                    <?php if ($text_answer && $text_answer['answer_text']): ?>
                                        <?php echo nl2br(htmlspecialchars($text_answer['answer_text'])); ?>
                                    <?php else: ?>
                                        <span class="unanswered">Not Answered</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($text_answer && $text_answer['marks_obtained'] !== null): ?>
                                    <p class="mb-1"><strong>Marks:</strong> <?php echo number_format((float) $text_answer['marks_obtained'], 2); ?> / <?php echo number_format((float) $question['max_marks'], 2); ?></p>
                                    <?php if (!empty($text_answer['teacher_feedback'])): ?>
                                        <p class="mb-1"><strong>Teacher's Feedback:</strong> <?php echo htmlspecialchars($text_answer['teacher_feedback']); ?></p>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <p class="text-muted mb-1"><em>Not graded yet.</em></p>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
