<?php
/**
 * Examiner: approve or send back a fully-graded submission before the
 * student can see it.
 *
 * Only relevant for exams a teacher explicitly opted into
 * (exams.requires_examiner_review, migration_tier8.sql) -- every other
 * exam's results become visible to the student the moment grading finishes,
 * exactly as before this feature existed. A submission lands in this queue
 * once it's fully graded (status='graded') and result_approval_status is
 * 'pending' (set by teacher/grade_submission.php).
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_examiner();

$conn = db_connect();
$examiner_id = (int) $_SESSION['user_id'];
$error = '';
$success = $_GET['success'] ?? '';

$stmt = $conn->prepare("SELECT username, profile_photo FROM users WHERE id = ?");
$stmt->bind_param('i', $examiner_id);
$stmt->execute();
$examiner = $stmt->get_result()->fetch_assoc();
$examiner_name = $examiner['username'] ?? 'Examiner';
$profile_photo = $examiner['profile_photo'] ?? null;
$stmt->close();

// Whole-page graceful degradation: this feature needs migration_tier8.sql's
// exam_submissions.result_approval_status column. If it's missing, show a
// friendly notice instead of crashing (same pattern as
// admin/manage_subjects.php for migration_tier5.sql).
try {
    $conn->query("SELECT 1 FROM exam_submissions WHERE result_approval_status IS NOT NULL LIMIT 1");
} catch (mysqli_sql_exception $e) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
        <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
    </head>
    <body>
        <header class="custom-header content-full">
            <div class="header-left"><h1 class="header-title">Review Results</h1></div>
            <?php $menu_user_name = $examiner_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
        </header>
        <div class="container py-4">
            <a href="dashboard.php" class="btn btn-outline-secondary btn-custom mb-3"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
            <div class="alert alert-warning">This feature needs <code>migration_tier8.sql</code> to be run against this database. Run it, then reload this page.</div>
        </div>
        <?php require_once __DIR__ . '/../includes/footer.php'; ?>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
        <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    </body>
    </html>
    <?php
    $conn->close();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';
    $submission_id = filter_input(INPUT_POST, 'submission_id', FILTER_VALIDATE_INT);

    if ($submission_id && in_array($action, ['approve', 'reject'], true)) {
        $check_stmt = $conn->prepare("
            SELECT es.id, es.student_id, e.id AS exam_id, e.title, e.teacher_id
            FROM exam_submissions es
            JOIN exams e ON es.exam_id = e.id
            WHERE es.id = ? AND es.status = 'graded' AND e.requires_examiner_review = 1 AND es.result_approval_status = 'pending'
        ");
        $check_stmt->bind_param('i', $submission_id);
        $check_stmt->execute();
        $submission = $check_stmt->get_result()->fetch_assoc();
        $check_stmt->close();

        if (!$submission) {
            $error = 'That submission is not awaiting your review.';
        } elseif ($action === 'approve') {
            $update_stmt = $conn->prepare("
                UPDATE exam_submissions SET result_approval_status = 'approved', result_approved_by = ?, result_approved_at = NOW(), result_rejection_reason = NULL
                WHERE id = ?
            ");
            $update_stmt->bind_param('ii', $examiner_id, $submission_id);
            $update_stmt->execute();
            $update_stmt->close();

            notify_user(
                $conn,
                (int) $submission['student_id'],
                'result_ready',
                'Your result for "' . $submission['title'] . '" is ready.',
                'student/result_detail.php?submission_id=' . $submission_id,
                'Your exam result is ready',
                'Your result for "' . $submission['title'] . '" has been reviewed and is now ready to view.'
            );
            log_audit_action($conn, $examiner_id, $examiner_name, 'approve_result', "Submission id {$submission_id}");
            $success = 'Result approved and released to the student.';
        } else {
            $reason = trim($_POST['rejection_reason'] ?? '') ?: 'No reason given.';
            $update_stmt = $conn->prepare("
                UPDATE exam_submissions SET result_approval_status = 'rejected', result_approved_by = ?, result_approved_at = NOW(), result_rejection_reason = ?
                WHERE id = ?
            ");
            $update_stmt->bind_param('isi', $examiner_id, $reason, $submission_id);
            $update_stmt->execute();
            $update_stmt->close();

            notify_user(
                $conn,
                (int) $submission['teacher_id'],
                'result_review_rejected',
                'A graded submission for "' . $submission['title'] . '" was sent back for re-grading.',
                'teacher/grade_submission.php?submission_id=' . $submission_id,
                'A result needs re-grading',
                'An examiner sent back a submission for "' . $submission['title'] . '". Reason: ' . $reason
            );
            log_audit_action($conn, $examiner_id, $examiner_name, 'reject_result', "Submission id {$submission_id}: {$reason}");
            $success = 'Submission sent back to the teacher for re-grading.';
        }
    } else {
        $error = 'Invalid request.';
    }
}

$queue_stmt = $conn->prepare("
    SELECT es.id AS submission_id, e.title AS exam_title, t.username AS teacher_name, s.username AS student_name, es.submitted_at
    FROM exam_submissions es
    JOIN exams e ON es.exam_id = e.id
    JOIN users t ON e.teacher_id = t.id
    JOIN users s ON es.student_id = s.id
    WHERE es.status = 'graded' AND e.requires_examiner_review = 1 AND es.result_approval_status = 'pending'
    ORDER BY es.submitted_at ASC
    LIMIT 100
");
$queue_stmt->execute();
$queue = $queue_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$queue_stmt->close();

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review Results - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <header class="custom-header content-full">
        <div class="header-left">
            <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Logo" class="header-logo">
            <h1 class="header-title">Review Results</h1>
        </div>
        <?php $menu_user_name = $examiner_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
    </header>

    <div class="container py-4">
        <a href="dashboard.php" class="btn btn-outline-secondary btn-custom mb-3"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>

        <?php if ($error): ?><div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>

        <div class="card">
            <div class="card-header"><i class="bi bi-hourglass-split"></i> Awaiting Review (<?php echo count($queue); ?>)</div>
            <div class="card-body p-0">
                <?php if (empty($queue)): ?>
                    <div class="text-center text-muted py-5">
                        <i class="bi bi-check2-circle" style="font-size: 2rem;"></i>
                        <p class="mb-0 mt-2">Nothing waiting on you right now.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead><tr><th>Exam</th><th>Teacher</th><th>Student</th><th>Submitted</th><th class="text-end">Action</th></tr></thead>
                            <tbody>
                                <?php foreach ($queue as $row): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($row['exam_title']); ?></td>
                                        <td><?php echo htmlspecialchars($row['teacher_name']); ?></td>
                                        <td><?php echo htmlspecialchars($row['student_name']); ?></td>
                                        <td><?php echo $row['submitted_at'] ? date('M j, Y g:i A', strtotime($row['submitted_at'])) : '—'; ?></td>
                                        <td class="text-end">
                                            <a href="<?php echo SITE_URL; ?>/teacher/grade_submission.php?submission_id=<?php echo (int) $row['submission_id']; ?>" class="btn btn-sm btn-outline-secondary">
                                                <i class="bi bi-eye"></i> View
                                            </a>
                                            <form method="POST" style="display:inline-block;">
                                                <?php csrf_field(); ?>
                                                <input type="hidden" name="submission_id" value="<?php echo (int) $row['submission_id']; ?>">
                                                <input type="hidden" name="action" value="approve">
                                                <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-check-lg"></i> Approve</button>
                                            </form>
                                            <button type="button" class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#rejectModal<?php echo (int) $row['submission_id']; ?>">
                                                <i class="bi bi-x-lg"></i> Send Back
                                            </button>
                                        </td>
                                    </tr>
                                    <div class="modal fade" id="rejectModal<?php echo (int) $row['submission_id']; ?>" tabindex="-1">
                                        <div class="modal-dialog">
                                            <div class="modal-content">
                                                <form method="POST">
                                                    <?php csrf_field(); ?>
                                                    <input type="hidden" name="submission_id" value="<?php echo (int) $row['submission_id']; ?>">
                                                    <input type="hidden" name="action" value="reject">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Send back "<?php echo htmlspecialchars($row['exam_title']); ?>"</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <label class="form-label">Reason (shown to the teacher)</label>
                                                        <textarea name="rejection_reason" class="form-control" rows="3" required></textarea>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                                        <button type="submit" class="btn btn-danger">Send Back</button>
                                                    </div>
                                                </form>
                                            </div>
                                        </div>
                                    </div>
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
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
</body>
</html>
