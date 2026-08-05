<?php
/**
 * Teacher: printable report card for one student, scoped to this
 * teacher's own exams only (consistent with the rest of the teacher
 * section, which is always teacher_id-scoped -- a teacher shouldn't see
 * another teacher's grades for a student just because they share a
 * class). Reached from view_results.php's per-student "Details" flow, or
 * directly via ?student_id=.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/report_card_render.php';

require_teacher();

$conn = db_connect();
$teacher_id = (int) $_SESSION['user_id'];
$student_id = filter_input(INPUT_GET, 'student_id', FILTER_VALIDATE_INT);

if (!$student_id) {
    header('Location: view_results.php?error=' . urlencode('Invalid student.'));
    exit;
}

$student_stmt = $conn->prepare("
    SELECT u.username, c.name AS class_name
    FROM users u
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE u.id = ? AND u.role = 'student'
");
$student_stmt->bind_param('i', $student_id);
$student_stmt->execute();
$student = $student_stmt->get_result()->fetch_assoc();
$student_stmt->close();

if (!$student) {
    $conn->close();
    header('Location: view_results.php?error=' . urlencode('Student not found.'));
    exit;
}

$results_stmt = $conn->prepare("
    SELECT es.id AS submission_id, es.exam_id, es.submitted_at, e.title, e.pass_percentage, u.username AS teacher_name
    FROM exam_submissions es
    JOIN exams e ON es.exam_id = e.id
    JOIN users u ON e.teacher_id = u.id
    WHERE es.student_id = ? AND e.teacher_id = ? AND es.status IN ('submitted', 'graded')
    ORDER BY es.submitted_at ASC
");
$results_stmt->bind_param('ii', $student_id, $teacher_id);
$results_stmt->execute();
$rows = $results_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$results_stmt->close();

foreach ($rows as &$r) {
    $score = compute_exam_score($conn, (int) $r['exam_id'], (int) $r['submission_id']);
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
        <?php $page_header_title = 'Student Report Card'; require __DIR__ . '/../includes/page_header.php'; ?>
    </div>

    <div class="container py-4">
        <div class="d-flex justify-content-between mb-3 no-print">
            <a href="view_results.php" class="btn btn-outline-secondary btn-custom"><i class="bi bi-arrow-left"></i> Back to Results</a>
            <button type="button" class="btn btn-primary btn-custom" onclick="window.print()"><i class="bi bi-printer"></i> Print / Save as PDF</button>
        </div>

        <?php
        render_report_card_html(
            ['student_name' => $student['username'], 'class_name' => $student['class_name'] ?? null, 'scope_label' => 'Your Exams Only'],
            $rows
        );
        ?>
    </div>

    <?php $footer_extra_class = 'no-print'; require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
