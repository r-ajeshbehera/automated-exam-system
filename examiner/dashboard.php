<?php
/**
 * Examiner dashboard: a system-wide grading queue.
 *
 * Unlike a teacher (who only sees their own exams' submissions on
 * teacher/view_results.php), an Examiner has the grade_submissions
 * permission across every exam, not create_exams -- this role reviews and
 * grades subjective answers regardless of which teacher authored the exam,
 * but can't create or publish one. See migration_tier4.sql's
 * role_permissions seed and includes/auth.php's is_examiner().
 *
 * A submission shows up here once it's 'submitted' and has at least one
 * text-type answer still missing marks_obtained -- the same "needs manual
 * grading" condition that drives the notify_user('grading_needed', ...)
 * call in student/take_exam.php, just queried system-wide instead of
 * per-teacher.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_examiner();

$conn = db_connect();
$examiner_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT username, profile_photo FROM users WHERE id = ?");
$stmt->bind_param('i', $examiner_id);
$stmt->execute();
$examiner = $stmt->get_result()->fetch_assoc();
$examiner_name = $examiner['username'] ?? 'Examiner';
$profile_photo = $examiner['profile_photo'] ?? null;
$stmt->close();

// Persisted, event-driven notifications -- no notify_user() call targets
// the examiner role yet, but the bell is wired up the same way as every
// other role's dashboard so it's ready the moment one does, and so this
// dashboard doesn't look inconsistent with teacher/student/HOD's. Same
// try/catch degrade-gracefully pattern as those.
$examiner_notifications = [];
try {
    $examiner_notif_stmt = $conn->prepare("SELECT id, type, message, link FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 10");
    $examiner_notif_stmt->bind_param('i', $examiner_id);
    $examiner_notif_stmt->execute();
    $examiner_notif_result = $examiner_notif_stmt->get_result();
    while ($row = $examiner_notif_result->fetch_assoc()) {
        $notif_style = notif_icon_for_type($row['type']);
        $examiner_notifications[] = ['id' => (int) $row['id'], 'type' => $notif_style['css'], 'icon' => $notif_style['icon'], 'text' => htmlspecialchars($row['message']), 'link' => $row['link']];
    }
    $examiner_notif_stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('examiner/dashboard.php: notifications table unavailable (has migration_tier1.sql been run?): ' . $e->getMessage());
}
$examiner_notification_count = count($examiner_notifications);

$queue_stmt = $conn->prepare("
    SELECT DISTINCT es.id AS submission_id, es.submitted_at, e.title AS exam_title,
           t.username AS teacher_name, s.username AS student_name
    FROM exam_submissions es
    JOIN exams e ON es.exam_id = e.id
    JOIN users t ON e.teacher_id = t.id
    JOIN users s ON es.student_id = s.id
    JOIN student_answers sa ON sa.submission_id = es.id
    JOIN questions q ON q.id = sa.question_id
    WHERE es.status = 'submitted'
      AND q.question_type IN ('text', 'essay', 'short_answer')
      AND sa.marks_obtained IS NULL
    ORDER BY es.submitted_at ASC
    LIMIT 100
");
$queue_stmt->execute();
$queue = $queue_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$queue_stmt->close();

$graded_today_stmt = $conn->prepare("SELECT COUNT(DISTINCT submission_id) AS c FROM student_answers WHERE graded_by = ? AND DATE(graded_at) = CURDATE()");
$graded_today_stmt->bind_param('i', $examiner_id);
$graded_today_stmt->execute();
$graded_today = (int) ($graded_today_stmt->get_result()->fetch_assoc()['c'] ?? 0);
$graded_today_stmt->close();

// Tier 8: results awaiting this examiner's approve/reject sign-off, for
// exams a teacher opted into requiring it (requires_examiner_review).
// Tolerates a database that predates migration_tier8.sql.
$review_pending_count = 0;
try {
    $review_stmt = $conn->prepare("
        SELECT COUNT(*) AS c FROM exam_submissions es
        JOIN exams e ON es.exam_id = e.id
        WHERE es.status = 'graded' AND e.requires_examiner_review = 1 AND es.result_approval_status = 'pending'
    ");
    $review_stmt->execute();
    $review_pending_count = (int) ($review_stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $review_stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('examiner/dashboard.php: exam approval-workflow columns unavailable (has migration_tier8.sql been run?): ' . $e->getMessage());
}

// Grading activity over the last 14 days, for a quick "am I keeping up"
// glance -- lighter-weight than the trend/weak-spot analytics on the
// admin/HOD dashboards since an Examiner's scope is grading, not owning an
// exam or department.
$activity_labels = [];
$activity_counts = [];
try {
    $activity_stmt = $conn->prepare("
        SELECT DATE(graded_at) AS d, COUNT(DISTINCT submission_id) AS c
        FROM student_answers
        WHERE graded_by = ? AND graded_at >= (CURDATE() - INTERVAL 13 DAY)
        GROUP BY DATE(graded_at)
    ");
    $activity_stmt->bind_param('i', $examiner_id);
    $activity_stmt->execute();
    $by_day = [];
    foreach ($activity_stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $by_day[$row['d']] = (int) $row['c'];
    }
    $activity_stmt->close();

    for ($i = 13; $i >= 0; $i--) {
        $day = date('Y-m-d', strtotime("-{$i} days"));
        $activity_labels[] = date('M j', strtotime($day));
        $activity_counts[] = $by_day[$day] ?? 0;
    }
} catch (mysqli_sql_exception $e) {
    error_log('examiner/dashboard.php: grading-activity query failed: ' . $e->getMessage());
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Examiner Dashboard - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <header class="custom-header content-full">
        <div class="header-left">
            <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Logo" class="header-logo">
            <h1 class="header-title">Examiner Dashboard</h1>
        </div>
        <div class="d-flex align-items-center gap-2">
            <div class="dropdown">
                <button class="notif-bell" type="button" id="notifBell" data-bs-toggle="dropdown" data-bs-auto-close="true" aria-expanded="false" title="Notifications">
                    <i class="bi bi-bell"></i>
                    <?php if ($examiner_notification_count > 0): ?>
                        <span class="notif-badge"><?php echo $examiner_notification_count > 9 ? '9+' : $examiner_notification_count; ?></span>
                    <?php endif; ?>
                </button>
                <div class="dropdown-menu dropdown-menu-end notif-menu" aria-labelledby="notifBell" id="notifMenu"
                     data-mark-all-url="<?php echo SITE_URL; ?>/mark_notifications_read.php?csrf_token=<?php echo urlencode(csrf_token()); ?>"
                     data-clear-all-url="<?php echo SITE_URL; ?>/clear_notifications.php?csrf_token=<?php echo urlencode(csrf_token()); ?>"
                     data-dismiss-url="<?php echo SITE_URL; ?>/dismiss_notification.php?csrf_token=<?php echo urlencode(csrf_token()); ?>">
                    <div class="notif-header">
                        <span>Notifications</span>
                        <button type="button" class="notif-close-btn" id="notifCloseBtn" aria-label="Close notifications"><i class="bi bi-x-lg"></i></button>
                    </div>
                    <div class="notif-list">
                    <?php if ($examiner_notification_count === 0): ?>
                        <div class="notif-empty"><i class="bi bi-check2-circle"></i> You're all caught up.</div>
                    <?php else: ?>
                        <?php foreach ($examiner_notifications as $n): ?>
                            <div class="notif-item notif-<?php echo $n['type']; ?>"<?php echo isset($n['id']) ? ' data-notif-id="' . (int) $n['id'] . '"' : ''; ?>>
                                <?php if (!empty($n['link'])): ?><a href="<?php echo SITE_URL . '/' . htmlspecialchars($n['link']); ?>" class="notif-link"><?php endif; ?>
                                <i class="bi <?php echo $n['icon']; ?>"></i>
                                <div class="notif-text"><?php echo htmlspecialchars($n['text']); ?></div>
                                <?php echo !empty($n['link']) ? '</a>' : ''; ?>
                                <?php if (isset($n['id'])): ?>
                                    <button type="button" class="notif-dismiss-btn" data-id="<?php echo (int) $n['id']; ?>" aria-label="Dismiss"><i class="bi bi-x"></i></button>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </div>
                    <?php if (!empty($examiner_notifications)): ?>
                        <div class="notif-footer">
                            <a href="<?php echo SITE_URL; ?>/mark_notifications_read.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifMarkAllBtn">Mark all as read</a>
                            <a href="<?php echo SITE_URL; ?>/clear_notifications.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifClearAllBtn">Clear all</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php $menu_user_name = $examiner_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
        </div>
    </header>

    <div class="container py-4">
        <?php if (isset($_GET['success'])): ?>
            <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($_GET['success']); ?></div>
        <?php endif; ?>
        <?php if (isset($_GET['error'])): ?>
            <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($_GET['error']); ?></div>
        <?php endif; ?>

        <div class="row mb-4">
            <div class="col-md-6">
                <div class="stats-box">
                    <h5><i class="bi bi-hourglass-split"></i> Awaiting Grading</h5>
                    <p><?php echo count($queue); ?></p>
                </div>
            </div>
            <div class="col-md-6">
                <div class="stats-box">
                    <h5><i class="bi bi-check2-circle"></i> Graded by You Today</h5>
                    <p><?php echo $graded_today; ?></p>
                </div>
            </div>
        </div>

        <a href="review_results.php" class="btn btn-primary btn-custom mb-3">
            <i class="bi bi-clipboard-check"></i> Review Results
            <?php if ($review_pending_count > 0): ?><span class="badge bg-light text-dark ms-1"><?php echo $review_pending_count; ?></span><?php endif; ?>
        </a>

        <div class="chart-card">
            <h5><i class="bi bi-graph-up"></i> Your Grading Activity (last 14 days)</h5>
            <div class="chart-card-canvas-wrap"><canvas id="activityChart"></canvas></div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-clipboard-check"></i> Grading Queue</div>
            <div class="card-body p-0">
                <?php if (empty($queue)): ?>
                    <div class="text-center text-muted py-5">
                        <i class="bi bi-check2-circle" style="font-size: 2rem;"></i>
                        <p class="mb-0 mt-2">Nothing waiting on you right now.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 align-middle">
                            <thead>
                                <tr><th>Exam</th><th>Teacher</th><th>Student</th><th>Submitted</th><th class="text-end">Action</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($queue as $row): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($row['exam_title']); ?></td>
                                        <td><?php echo htmlspecialchars($row['teacher_name']); ?></td>
                                        <td><?php echo htmlspecialchars($row['student_name']); ?></td>
                                        <td><?php echo $row['submitted_at'] ? date('M j, Y g:i A', strtotime($row['submitted_at'])) : '—'; ?></td>
                                        <td class="text-end">
                                            <a href="<?php echo SITE_URL; ?>/teacher/grade_submission.php?submission_id=<?php echo (int) $row['submission_id']; ?>" class="btn btn-sm btn-primary">
                                                <i class="bi bi-pencil-square"></i> Grade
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
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/notifications.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.4/chart.umd.min.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        new Chart(document.getElementById('activityChart'), {
            type: 'bar',
            data: {
                labels: <?php echo json_encode($activity_labels); ?>,
                datasets: [{
                    label: 'Submissions graded',
                    data: <?php echo json_encode($activity_counts); ?>,
                    backgroundColor: '#4f46e5', borderRadius: 6, maxBarThickness: 28
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
            }
        });
    });
    </script>
</body>
</html>
