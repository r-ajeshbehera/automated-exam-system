<?php
/**
 * Student: "My Results" list.
 *
 * Used to be a single page that combined a dropdown exam-picker with the
 * full question-by-question review inline. Split into a proper list ->
 * detail flow (this page + result_detail.php) so each past attempt gets a
 * real, bookmarkable/shareable URL and the list itself reads like a
 * gradebook (grade + pass/fail at a glance) instead of requiring a click
 * before showing anything. All the underlying scoring logic is unchanged --
 * see compute_mcq_score() in includes/functions.php.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_student();

$conn = db_connect();
$student_id = (int) $_SESSION['user_id'];

$submissions_stmt = $conn->prepare("
    SELECT es.id AS submission_id, es.exam_id, e.title, e.pass_percentage,
           u.username AS teacher_name, es.submitted_at
    FROM exam_submissions es
    JOIN exams e ON es.exam_id = e.id
    JOIN users u ON e.teacher_id = u.id
    WHERE es.student_id = ? AND es.status IN ('submitted', 'graded')
    ORDER BY es.submitted_at DESC
");
$submissions_stmt->bind_param('i', $student_id);
$submissions_stmt->execute();
$submissions = $submissions_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$submissions_stmt->close();

foreach ($submissions as &$s) {
    $score = compute_exam_score($conn, (int) $s['exam_id'], (int) $s['submission_id']);
    // Examiner result-review gate (Tier 8, opt-in per exam): hide the final
    // score/grade/pass-fail until an examiner approves it, same as an
    // unfinished grading state.
    $review_gate = get_result_review_gate($conn, (int) $s['exam_id'], (int) $s['submission_id']);
    $score['fully_graded'] = $score['fully_graded'] && !result_awaiting_examiner_review($review_gate);
    $s['score'] = $score;
    $s['grade'] = exam_grade_letter($score['percent']);
    $s['pass'] = exam_pass_status($score['percent'], (float) $s['pass_percentage']);
}
unset($s);

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Results - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <?php $page_header_title = 'My Results'; require __DIR__ . '/../includes/page_header.php'; ?>

    <div class="container py-4">
        <?php if (!empty($submissions)): ?>
            <div class="text-end mb-3">
                <a href="report_card.php" class="btn btn-outline-primary btn-custom"><i class="bi bi-file-earmark-pdf"></i> View Report Card</a>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="card-body p-0">
                <?php if (empty($submissions)): ?>
                    <div class="text-center text-muted py-5">
                        <i class="bi bi-inbox" style="font-size: 2rem;"></i>
                        <p class="mb-0 mt-2">You haven't completed any exams yet.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Exam</th>
                                    <th>Teacher</th>
                                    <th>Submitted</th>
                                    <th>Score</th>
                                    <th>Percentage</th>
                                    <th>Grade</th>
                                    <th>Result</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $i = 1; foreach ($submissions as $s): ?>
                                    <tr>
                                        <td><?php echo $i++; ?></td>
                                        <td><?php echo htmlspecialchars($s['title']); ?></td>
                                        <td><?php echo htmlspecialchars($s['teacher_name']); ?></td>
                                        <td><?php echo date('M j, Y g:i A', strtotime($s['submitted_at'])); ?></td>
                                        <td><?php echo number_format($s['score']['earned'], 2) . ' / ' . number_format($s['score']['total'], 2); ?></td>
                                        <?php if ($s['score']['fully_graded']): ?>
                                            <td><?php echo number_format($s['score']['percent'], 2); ?>%</td>
                                            <td><span class="grade-badge">Grade <?php echo htmlspecialchars($s['grade']); ?></span></td>
                                            <td><span class="badge-pill <?php echo $s['pass']['class']; ?>"><?php echo $s['pass']['label']; ?></span></td>
                                        <?php else: ?>
                                            <td colspan="3"><span class="badge-pill badge-fail"><i class="bi bi-hourglass-split"></i> Pending grading</span></td>
                                        <?php endif; ?>
                                        <td class="text-end">
                                            <a href="result_detail.php?submission_id=<?php echo (int) $s['submission_id']; ?>" class="btn btn-sm btn-outline-primary">
                                                <i class="bi bi-eye"></i> Details
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
