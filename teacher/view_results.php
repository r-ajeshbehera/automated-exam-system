<?php
/**
 * Teacher: exam results summary.
 *
 * Picks a published exam and shows class-wide stats plus a per-student
 * table. Per-student rows now link out to view_result_detail.php for a
 * full question-by-question review of that one student's attempt (ported
 * from an earlier reference implementation's submissions list -> detail
 * pattern) --
 * previously there was no way to see an individual student's answers from
 * here, only the aggregate score. Scoring is shared via
 * compute_exam_score() (includes/functions.php), which folds in
 * manually-graded text answers alongside auto-scored MCQs -- rows still
 * awaiting grading show "Pending grading" instead of a final percentage.
 * Each graded row shows a letter grade and Pass/Fail against the exam's
 * pass_percentage, plus a "Grade" action for anything not yet graded and a
 * "Report Card" link (teacher/report_card.php, scoped to this teacher's
 * own exams for that student).
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_teacher();

$conn = db_connect();
$teacher_id = $_SESSION['user_id'];

// Fetch exams
$exams_stmt = $conn->prepare("SELECT id, title, deadline FROM exams WHERE teacher_id = ? AND status IN ('published', 'republished')");
$exams_stmt->bind_param('i', $teacher_id);
$exams_stmt->execute();
$exams_result = $exams_stmt->get_result();

// Fetch results for selected exam
$selected_exam_id = filter_input(INPUT_GET, 'exam_id', FILTER_VALIDATE_INT) ?: null;
$submissions = [];
$summary = ['total_submissions' => 0, 'avg_score' => 0, 'highest_score' => 0, 'lowest_score' => 0, 'pass_count' => 0, 'missed_students' => 0, 'pending_grading' => 0];
$exam_pass_percentage = 40.0;

if ($selected_exam_id) {
    // Confirm this exam belongs to the teacher, and grab its pass threshold.
    $exam_stmt = $conn->prepare("SELECT pass_percentage FROM exams WHERE id = ? AND teacher_id = ?");
    $exam_stmt->bind_param('ii', $selected_exam_id, $teacher_id);
    $exam_stmt->execute();
    $exam_row = $exam_stmt->get_result()->fetch_assoc();
    $exam_stmt->close();

    if ($exam_row) {
        $exam_pass_percentage = (float) $exam_row['pass_percentage'];

        $submissions_stmt = $conn->prepare("
            SELECT es.id, es.student_id, u.username, es.submitted_at
            FROM exam_submissions es
            JOIN users u ON es.student_id = u.id
            WHERE es.exam_id = ? AND es.status IN ('submitted', 'graded')
            ORDER BY es.submitted_at DESC
        ");
        $submissions_stmt->bind_param('i', $selected_exam_id);
        $submissions_stmt->execute();
        $rows = $submissions_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $submissions_stmt->close();

        $percents = [];
        foreach ($rows as $row) {
            $score = compute_exam_score($conn, $selected_exam_id, (int) $row['id']);
            $pass = exam_pass_status($score['percent'], $exam_pass_percentage);
            $submissions[] = [
                'id' => $row['id'],
                'student_id' => $row['student_id'],
                'username' => $row['username'],
                'submitted_at' => $row['submitted_at'],
                'earned' => $score['earned'],
                'total' => $score['total'],
                'percent' => $score['percent'],
                'grade' => exam_grade_letter($score['percent']),
                'pass' => $pass,
                'fully_graded' => $score['fully_graded'],
            ];
            if ($score['fully_graded']) {
                $percents[] = $score['percent'];
                if ($pass['status'] === 'pass') {
                    $summary['pass_count']++;
                }
            } else {
                $summary['pending_grading']++;
            }
        }

        $summary['total_submissions'] = count($submissions);
        if ($percents) {
            $summary['avg_score'] = array_sum($percents) / count($percents);
            $summary['highest_score'] = max($percents);
            $summary['lowest_score'] = min($percents);
        }

        // Fetch missed students (students who didn't submit before deadline)
        $missed_stmt = $conn->prepare("
            SELECT COUNT(DISTINCT u.id) as missed_count
            FROM users u
            LEFT JOIN exam_submissions es ON u.id = es.student_id AND es.exam_id = ?
            JOIN exams e ON e.id = ?
            WHERE u.role = 'student'
            AND es.id IS NULL
            AND (e.deadline IS NULL OR e.deadline < NOW())
        ");
        $missed_stmt->bind_param('ii', $selected_exam_id, $selected_exam_id);
        $missed_stmt->execute();
        $missed_result = $missed_stmt->get_result()->fetch_assoc();
        $summary['missed_students'] = $missed_result['missed_count'];
        $missed_stmt->close();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AES - View Exam Results </title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <?php $page_header_title = 'Exam Results'; require __DIR__ . '/../includes/page_header.php'; ?>

    <div class="container py-4">
        <div class="card">
            <div class="card-header">
                <h2 class="mb-0 h5"><i class="bi bi-bar-chart"></i> Exam Results</h2>
            </div>
            <div class="card-body">
                <div class="mb-4">
                    <label for="exam_select" class="form-label fw-bold">Select Exam</label>
                    <select id="exam_select" class="form-select" onchange="location.href='view_results.php?exam_id='+this.value">
                        <option value="">-- Select an Exam --</option>
                        <?php while ($exam = $exams_result->fetch_assoc()): ?>
                            <option value="<?php echo $exam['id']; ?>" <?php echo $selected_exam_id == $exam['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($exam['title']) . ($exam['deadline'] ? " (Deadline: " . date('Y-m-d H:i', strtotime($exam['deadline'])) . ")" : ""); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <?php if ($selected_exam_id): ?>
                    <div class="text-end mb-2">
                        <a href="export_results.php?exam_id=<?php echo (int) $selected_exam_id; ?>" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-file-earmark-spreadsheet"></i> Export CSV
                        </a>
                    </div>
                    <div class="exam-stats mb-4">
                        <div class="stats-box" style="cursor: default;">
                            <h5><i class="bi bi-people"></i> Submissions</h5>
                            <p class="total-exams"><?php echo $summary['total_submissions']; ?></p>
                        </div>
                        <div class="stats-box" style="cursor: default;">
                            <h5><i class="bi bi-graph-up"></i> Average Score</h5>
                            <p class="published-exams"><?php echo number_format($summary['avg_score'], 2); ?>%</p>
                        </div>
                        <div class="stats-box" style="cursor: default;">
                            <h5><i class="bi bi-arrow-up-circle"></i> Highest / Lowest</h5>
                            <p class="total-questions"><?php echo number_format($summary['highest_score'], 0); ?>% / <?php echo number_format($summary['lowest_score'], 0); ?>%</p>
                        </div>
                        <div class="stats-box" style="cursor: default;">
                            <h5><i class="bi bi-check-circle"></i> Passed</h5>
                            <p class="available-exams"><?php echo $summary['pass_count']; ?> / <?php echo $summary['total_submissions'] - $summary['pending_grading']; ?></p>
                        </div>
                        <div class="stats-box" style="cursor: default;">
                            <h5><i class="bi bi-x-circle"></i> Missed Deadline</h5>
                            <p class="missed-exams"><?php echo $summary['missed_students']; ?></p>
                        </div>
                        <div class="stats-box" style="cursor: default;">
                            <h5><i class="bi bi-hourglass-split"></i> Pending Grading</h5>
                            <p class="total-exams"><?php echo $summary['pending_grading']; ?></p>
                        </div>
                    </div>

                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Submitted At</th>
                                <th>Score</th>
                                <th>Percentage</th>
                                <th>Grade</th>
                                <th>Result</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($submissions)): ?>
                                <tr><td colspan="7" class="text-center text-muted py-4">No submissions yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($submissions as $sub): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($sub['username']); ?></td>
                                        <td><?php echo date('Y-m-d H:i', strtotime($sub['submitted_at'])); ?></td>
                                        <td><?php echo number_format($sub['earned'], 2) . '/' . number_format($sub['total'], 2); ?></td>
                                        <?php if ($sub['fully_graded']): ?>
                                            <td><?php echo number_format($sub['percent'], 2); ?>%</td>
                                            <td><span class="grade-badge">Grade <?php echo htmlspecialchars($sub['grade']); ?></span></td>
                                            <td><span class="badge-pill <?php echo $sub['pass']['class']; ?>"><?php echo $sub['pass']['label']; ?></span></td>
                                        <?php else: ?>
                                            <td colspan="3"><span class="badge-pill badge-fail"><i class="bi bi-hourglass-split"></i> Pending grading</span></td>
                                        <?php endif; ?>
                                        <td class="text-end">
                                            <?php if (!$sub['fully_graded']): ?>
                                                <a href="grade_submission.php?submission_id=<?php echo (int) $sub['id']; ?>" class="btn btn-sm btn-primary">
                                                    <i class="bi bi-pencil-square"></i> Grade
                                                </a>
                                            <?php endif; ?>
                                            <a href="view_result_detail.php?submission_id=<?php echo (int) $sub['id']; ?>" class="btn btn-sm btn-outline-primary">
                                                <i class="bi bi-eye"></i> Details
                                            </a>
                                            <a href="report_card.php?student_id=<?php echo (int) $sub['student_id']; ?>" class="btn btn-sm btn-outline-secondary">
                                                <i class="bi bi-file-earmark-pdf"></i> Report Card
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p class="text-muted">Select an exam to view its results.</p>
                <?php endif; ?>

                <div class="text-center mt-4">
                    <a href="dashboard.php" class="btn btn-primary btn-custom">Back to Dashboard</a>
                </div>
            </div>
        </div>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

<?php
$exams_stmt->close();
$conn->close();
?>
