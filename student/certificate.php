<?php
/**
 * Student: printable certificate of achievement for one passed, fully
 * released exam result. Linked from student/result_detail.php once a
 * result is fully graded, not held back by an examiner-review gate
 * (migration_tier8.sql), and the student passed.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/certificate_render.php';

require_student();

$conn = db_connect();
$student_id = (int) $_SESSION['user_id'];
$submission_id = filter_input(INPUT_GET, 'submission_id', FILTER_VALIDATE_INT);

if (!$submission_id) {
    header('Location: view_exams.php?error=' . urlencode('Invalid result.'));
    exit;
}

$stmt = $conn->prepare("
    SELECT es.id AS submission_id, es.exam_id, es.submitted_at, e.title, e.pass_percentage, u.username AS teacher_name, s.username AS student_name
    FROM exam_submissions es
    JOIN exams e ON es.exam_id = e.id
    JOIN users u ON e.teacher_id = u.id
    JOIN users s ON es.student_id = s.id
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
$score = compute_exam_score($conn, $exam_id, $submission_id);
$review_gate = get_result_review_gate($conn, $exam_id, $submission_id);
$fully_released = $score['fully_graded'] && !result_awaiting_examiner_review($review_gate);
$pass = $fully_released ? exam_pass_status($score['percent'], (float) $submission['pass_percentage']) : null;

$conn->close();

if (!$fully_released || !$pass || $pass['status'] !== 'pass') {
    header('Location: result_detail.php?submission_id=' . $submission_id . '&error=' . urlencode('A certificate is only available for a fully released, passed result.'));
    exit;
}

$grade = exam_grade_letter($score['percent']);
$certificate_id = 'AES-' . str_pad((string) $submission_id, 6, '0', STR_PAD_LEFT) . '-' . date('Y', strtotime($submission['submitted_at']));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Certificate - <?php echo htmlspecialchars($submission['title']); ?> - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <div class="no-print">
        <?php $page_header_title = 'Certificate'; require __DIR__ . '/../includes/page_header.php'; ?>
    </div>

    <div class="container py-4">
        <div class="d-flex justify-content-between mb-3 no-print">
            <a href="result_detail.php?submission_id=<?php echo (int) $submission_id; ?>" class="btn btn-outline-secondary btn-custom"><i class="bi bi-arrow-left"></i> Back to Result</a>
            <button type="button" class="btn btn-primary btn-custom" onclick="window.print()"><i class="bi bi-printer"></i> Print / Save as PDF</button>
        </div>

        <?php
        render_certificate_html([
            'student_name' => $submission['student_name'],
            'exam_title' => $submission['title'],
            'teacher_name' => $submission['teacher_name'],
            'submitted_at' => $submission['submitted_at'],
            'percent' => number_format($score['percent'], 2),
            'grade' => $grade,
            'certificate_id' => $certificate_id,
        ]);
        ?>
    </div>

    <?php $footer_extra_class = 'no-print'; require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
