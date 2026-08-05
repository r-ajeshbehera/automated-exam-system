<?php
/**
 * HOD: approve or reject exams pending approval in their department.
 *
 * An exam only lands here if its subject belongs to this HOD's department
 * (see includes/functions.php's get_required_hod_for_subject(), used by
 * every place an exam can be published -- teacher/create_exam.php,
 * teacher/manage_exam.php, teacher/publish_exam.php) and its
 * approval_status is 'pending' (migration_tier8.sql). Approving flips the
 * exam live and notifies students; rejecting keeps it in draft with a
 * reason the teacher can see on manage_exam.php and act on.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_hod();

$conn = db_connect();
$hod_id = (int) $_SESSION['user_id'];
$error = '';
$success = $_GET['success'] ?? '';

$stmt = $conn->prepare("SELECT username, profile_photo FROM users WHERE id = ?");
$stmt->bind_param('i', $hod_id);
$stmt->execute();
$hod = $stmt->get_result()->fetch_assoc();
$hod_name = $hod['username'] ?? 'HOD';
$profile_photo = $hod['profile_photo'] ?? null;
$stmt->close();

$department = null;
try {
    $dept_stmt = $conn->prepare("SELECT id, name FROM departments WHERE hod_id = ? LIMIT 1");
    $dept_stmt->bind_param('i', $hod_id);
    $dept_stmt->execute();
    $department = $dept_stmt->get_result()->fetch_assoc();
    $dept_stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('hod/approve_exams.php: academic hierarchy tables unavailable (has migration_tier5.sql been run?): ' . $e->getMessage());
}

if (!$department) {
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
            <div class="header-left"><h1 class="header-title">Approve Exams</h1></div>
            <?php $menu_user_name = $hod_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
        </header>
        <div class="container py-4">
            <a href="dashboard.php" class="btn btn-outline-secondary btn-custom mb-3"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
            <div class="card"><div class="card-body text-center text-muted py-5">
                <i class="bi bi-building" style="font-size: 2rem;"></i>
                <p class="mb-0 mt-2">You haven't been assigned as HOD of a department yet. Ask an admin to assign you to one in Manage Departments.</p>
            </div></div>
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

$dept_id = (int) $department['id'];

// Whole-page graceful degradation: this feature needs migration_tier8.sql's
// exams.approval_status column (in addition to migration_tier5.sql's
// departments/subjects, already confirmed present above). Same pattern as
// examiner/review_results.php and admin/manage_subjects.php.
try {
    $conn->query("SELECT 1 FROM exams WHERE approval_status IS NOT NULL LIMIT 1");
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
            <div class="header-left"><h1 class="header-title">Approve Exams</h1></div>
            <?php $menu_user_name = $hod_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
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
    $exam_id = filter_input(INPUT_POST, 'exam_id', FILTER_VALIDATE_INT);

    if ($exam_id && in_array($action, ['approve', 'reject'], true)) {
        // Confirm this exam's subject really belongs to this HOD's
        // department and it's genuinely pending -- prevents a crafted POST
        // from approving/rejecting an exam outside this HOD's scope.
        $check_stmt = $conn->prepare("
            SELECT e.id, e.title, e.teacher_id
            FROM exams e
            JOIN subjects sub ON e.subject_id = sub.id
            WHERE e.id = ? AND sub.department_id = ? AND e.approval_status = 'pending'
        ");
        $check_stmt->bind_param('ii', $exam_id, $dept_id);
        $check_stmt->execute();
        $exam = $check_stmt->get_result()->fetch_assoc();
        $check_stmt->close();

        if (!$exam) {
            $error = 'That exam is not awaiting your approval.';
        } elseif ($action === 'approve') {
            $update_stmt = $conn->prepare("
                UPDATE exams SET status = 'published', approval_status = 'approved', approved_by = ?, approved_at = NOW(), published_at = NOW(), rejection_reason = NULL
                WHERE id = ?
            ");
            $update_stmt->bind_param('ii', $hod_id, $exam_id);
            $update_stmt->execute();
            $update_stmt->close();

            notify_students_exam_published($conn, $exam_id);
            notify_user(
                $conn,
                (int) $exam['teacher_id'],
                'exam_approved',
                'Your exam "' . $exam['title'] . '" was approved and is now live.',
                'teacher/manage_exam.php?id=' . $exam_id,
                'Your exam was approved',
                'Your exam "' . $exam['title'] . '" was approved by your HOD and is now published.'
            );
            log_audit_action($conn, $hod_id, $hod_name, 'approve_exam', "Exam id {$exam_id}");
            $success = 'Exam approved and published.';
        } else {
            $reason = trim($_POST['rejection_reason'] ?? '') ?: 'No reason given.';
            $update_stmt = $conn->prepare("
                UPDATE exams SET approval_status = 'rejected', approved_by = ?, approved_at = NOW(), rejection_reason = ?
                WHERE id = ?
            ");
            $update_stmt->bind_param('isi', $hod_id, $reason, $exam_id);
            $update_stmt->execute();
            $update_stmt->close();

            notify_user(
                $conn,
                (int) $exam['teacher_id'],
                'exam_rejected',
                'Your exam "' . $exam['title'] . '" was sent back by your HOD.',
                'teacher/manage_exam.php?id=' . $exam_id,
                'Your exam needs changes',
                'Your exam "' . $exam['title'] . '" was not approved. Reason: ' . $reason
            );
            log_audit_action($conn, $hod_id, $hod_name, 'reject_exam', "Exam id {$exam_id}: {$reason}");
            $success = 'Exam sent back to the teacher.';
        }
    } else {
        $error = 'Invalid request.';
    }
}

$pending_stmt = $conn->prepare("
    SELECT e.id, e.title, e.created_at, u.username AS teacher_name, sub.name AS subject_name
    FROM exams e
    JOIN subjects sub ON e.subject_id = sub.id
    JOIN users u ON e.teacher_id = u.id
    WHERE sub.department_id = ? AND e.approval_status = 'pending'
    ORDER BY e.created_at ASC
");
$pending_stmt->bind_param('i', $dept_id);
$pending_stmt->execute();
$pending = $pending_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$pending_stmt->close();

$recent_stmt = $conn->prepare("
    SELECT e.id, e.title, e.approval_status, e.approved_at, u.username AS teacher_name
    FROM exams e
    JOIN subjects sub ON e.subject_id = sub.id
    JOIN users u ON e.teacher_id = u.id
    WHERE sub.department_id = ? AND e.approval_status IN ('approved','rejected')
    ORDER BY e.approved_at DESC
    LIMIT 10
");
$recent_stmt->bind_param('i', $dept_id);
$recent_stmt->execute();
$recent = $recent_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$recent_stmt->close();

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Approve Exams - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <header class="custom-header content-full">
        <div class="header-left">
            <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Logo" class="header-logo">
            <h1 class="header-title">Approve Exams — <?php echo htmlspecialchars($department['name']); ?></h1>
        </div>
        <?php $menu_user_name = $hod_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
    </header>

    <div class="container py-4">
        <a href="dashboard.php" class="btn btn-outline-secondary btn-custom mb-3"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>

        <?php if ($error): ?><div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-hourglass-split"></i> Pending Approval (<?php echo count($pending); ?>)</div>
            <div class="card-body p-0">
                <?php if (empty($pending)): ?>
                    <div class="text-center text-muted py-5">
                        <i class="bi bi-check2-circle" style="font-size: 2rem;"></i>
                        <p class="mb-0 mt-2">Nothing waiting on you right now.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead><tr><th>Exam</th><th>Subject</th><th>Teacher</th><th>Submitted</th><th class="text-end">Action</th></tr></thead>
                            <tbody>
                                <?php foreach ($pending as $row): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($row['title']); ?></td>
                                        <td><?php echo htmlspecialchars($row['subject_name']); ?></td>
                                        <td><?php echo htmlspecialchars($row['teacher_name']); ?></td>
                                        <td><?php echo date('M j, Y g:i A', strtotime($row['created_at'])); ?></td>
                                        <td class="text-end">
                                            <form method="POST" style="display:inline-block;">
                                                <?php csrf_field(); ?>
                                                <input type="hidden" name="exam_id" value="<?php echo (int) $row['id']; ?>">
                                                <input type="hidden" name="action" value="approve">
                                                <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-check-lg"></i> Approve</button>
                                            </form>
                                            <button type="button" class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#rejectModal<?php echo (int) $row['id']; ?>">
                                                <i class="bi bi-x-lg"></i> Reject
                                            </button>
                                        </td>
                                    </tr>
                                    <div class="modal fade" id="rejectModal<?php echo (int) $row['id']; ?>" tabindex="-1">
                                        <div class="modal-dialog">
                                            <div class="modal-content">
                                                <form method="POST">
                                                    <?php csrf_field(); ?>
                                                    <input type="hidden" name="exam_id" value="<?php echo (int) $row['id']; ?>">
                                                    <input type="hidden" name="action" value="reject">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Reject "<?php echo htmlspecialchars($row['title']); ?>"</h5>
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

        <?php if (!empty($recent)): ?>
        <div class="card">
            <div class="card-header"><i class="bi bi-clock-history"></i> Recent Decisions</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0 align-middle">
                        <thead><tr><th>Exam</th><th>Teacher</th><th>Decision</th><th>When</th></tr></thead>
                        <tbody>
                            <?php foreach ($recent as $row): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($row['title']); ?></td>
                                    <td><?php echo htmlspecialchars($row['teacher_name']); ?></td>
                                    <td><span class="badge <?php echo $row['approval_status'] === 'approved' ? 'bg-success' : 'bg-danger'; ?>"><?php echo ucfirst($row['approval_status']); ?></span></td>
                                    <td><?php echo $row['approved_at'] ? date('M j, Y g:i A', strtotime($row['approved_at'])) : '—'; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
</body>
</html>
