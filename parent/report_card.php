<?php
/**
 * Parent: printable report card for a linked child, covering every
 * completed exam (parents see everything, same as parent/dashboard.php --
 * unlike the teacher version, this isn't scoped to one teacher's exams).
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/report_card_render.php';

require_parent();

$conn = db_connect();
$parent_id = (int) $_SESSION['user_id'];
$student_id = filter_input(INPUT_GET, 'student_id', FILTER_VALIDATE_INT);

if (!$student_id) {
    header('Location: dashboard.php?error=' . urlencode('Invalid student.'));
    exit;
}

$student_stmt = $conn->prepare("
    SELECT u.username, c.name AS class_name
    FROM users u
    LEFT JOIN classes c ON u.class_id = c.id
    JOIN parent_student_links psl ON psl.student_id = u.id AND psl.parent_id = ?
    WHERE u.id = ?
");
$student_stmt->bind_param('ii', $parent_id, $student_id);
$student_stmt->execute();
$student = $student_stmt->get_result()->fetch_assoc();
$student_stmt->close();

if (!$student) {
    $conn->close();
    header('Location: dashboard.php?error=' . urlencode('That student is not linked to your account.'));
    exit;
}

$results_stmt = $conn->prepare("
    SELECT es.id AS submission_id, es.exam_id, es.submitted_at, e.title, e.pass_percentage, u.username AS teacher_name
    FROM exam_submissions es
    JOIN exams e ON es.exam_id = e.id
    JOIN users u ON e.teacher_id = u.id
    WHERE es.student_id = ? AND es.status IN ('submitted', 'graded')
    ORDER BY es.submitted_at ASC
");
$results_stmt->bind_param('i', $student_id);
$results_stmt->execute();
$rows = $results_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$results_stmt->close();

foreach ($rows as &$r) {
    $score = compute_exam_score($conn, (int) $r['exam_id'], (int) $r['submission_id']);
    $review_gate = get_result_review_gate($conn, (int) $r['exam_id'], (int) $r['submission_id']);
    $score['fully_graded'] = $score['fully_graded'] && !result_awaiting_examiner_review($review_gate);
    $r['score'] = $score;
    $r['grade'] = exam_grade_letter($score['percent']);
    $r['pass'] = exam_pass_status($score['percent'], (float) $r['pass_percentage']);
}
unset($r);

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($student['username']); ?> - Report Card - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <div class="no-print">
        <?php $page_header_title = 'Report Card'; $page_header_back = 'dashboard.php'; require __DIR__ . '/../includes/page_header.php'; ?>
    </div>

    <div class="container py-4">
        <div class="d-flex justify-content-between mb-3 no-print">
            <a href="dashboard.php" class="btn btn-outline-secondary btn-custom"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
            <button type="button" class="btn btn-primary btn-custom" onclick="window.print()"><i class="bi bi-printer"></i> Print / Save as PDF</button>
        </div>

        <?php
        render_report_card_html(
            ['student_name' => $student['username'], 'class_name' => $student['class_name'] ?? null, 'scope_label' => 'All Subjects'],
            $rows
        );
        ?>
    </div>

    <?php $footer_extra_class = 'no-print'; require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
