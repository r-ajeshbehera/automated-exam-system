<?php
/**
 * HOD (Head of Department) dashboard.
 *
 * v1: department-wide oversight once a department is assigned to this HOD
 * (see admin/manage_departments.php -- departments.hod_id). Until a
 * department is assigned, or if migration_tier5.sql hasn't been run yet
 * (no `departments` table), this degrades to a friendly "not set up yet"
 * message rather than crashing -- same defensive pattern used for
 * notifications/announcements/audit_log elsewhere in the app.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_hod();

$conn = db_connect();
$hod_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT username, profile_photo FROM users WHERE id = ?");
$stmt->bind_param('i', $hod_id);
$stmt->execute();
$hod = $stmt->get_result()->fetch_assoc();
$hod_name = $hod['username'] ?? 'HOD';
$profile_photo = $hod['profile_photo'] ?? null;
$stmt->close();

// Persisted, event-driven notifications (currently just
// exam_approval_needed -- see teacher/create_exam.php, manage_exam.php,
// publish_exam.php calling notify_user($hod_id_for_approval, ...)).
// Same try/catch degrade-gracefully pattern as teacher/student dashboards:
// a database without migration_tier1.sql's `notifications` table just
// shows an empty bell instead of crashing.
$hod_notifications = [];
try {
    $hod_notif_stmt = $conn->prepare("SELECT id, type, message, link FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 10");
    $hod_notif_stmt->bind_param('i', $hod_id);
    $hod_notif_stmt->execute();
    $hod_notif_result = $hod_notif_stmt->get_result();
    while ($row = $hod_notif_result->fetch_assoc()) {
        $notif_style = notif_icon_for_type($row['type']);
        $hod_notifications[] = ['id' => (int) $row['id'], 'type' => $notif_style['css'], 'icon' => $notif_style['icon'], 'text' => htmlspecialchars($row['message']), 'link' => $row['link']];
    }
    $hod_notif_stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('hod/dashboard.php: notifications table unavailable (has migration_tier1.sql been run?): ' . $e->getMessage());
}
$hod_notification_count = count($hod_notifications);

$department = null;
$teacher_count = 0;
$class_count = 0;
$exam_count = 0;
$pending_approval_count = 0;
$avg_pass_rate = null;
$trend_labels = [];
$trend_pass_rates = [];
$trend_avg_percent = [];
$weak_topics = [];

try {
    $dept_stmt = $conn->prepare("SELECT id, name FROM departments WHERE hod_id = ? LIMIT 1");
    $dept_stmt->bind_param('i', $hod_id);
    $dept_stmt->execute();
    $department = $dept_stmt->get_result()->fetch_assoc();
    $dept_stmt->close();

    if ($department) {
        $dept_id = (int) $department['id'];

        $teacher_count_stmt = $conn->prepare("SELECT COUNT(*) AS c FROM teacher_profiles WHERE department_id = ?");
        $teacher_count_stmt->bind_param('i', $dept_id);
        $teacher_count_stmt->execute();
        $teacher_count = (int) ($teacher_count_stmt->get_result()->fetch_assoc()['c'] ?? 0);
        $teacher_count_stmt->close();

        $class_count_stmt = $conn->prepare("SELECT COUNT(*) AS c FROM classes WHERE department_id = ?");
        $class_count_stmt->bind_param('i', $dept_id);
        $class_count_stmt->execute();
        $class_count = (int) ($class_count_stmt->get_result()->fetch_assoc()['c'] ?? 0);
        $class_count_stmt->close();

        $exam_count_stmt = $conn->prepare("
            SELECT COUNT(*) AS c FROM exams e
            JOIN subjects sub ON e.subject_id = sub.id
            WHERE sub.department_id = ?
        ");
        $exam_count_stmt->bind_param('i', $dept_id);
        $exam_count_stmt->execute();
        $exam_count = (int) ($exam_count_stmt->get_result()->fetch_assoc()['c'] ?? 0);
        $exam_count_stmt->close();

        try {
            $pending_stmt = $conn->prepare("
                SELECT COUNT(*) AS c FROM exams e
                JOIN subjects sub ON e.subject_id = sub.id
                WHERE sub.department_id = ? AND e.approval_status = 'pending'
            ");
            $pending_stmt->bind_param('i', $dept_id);
            $pending_stmt->execute();
            $pending_approval_count = (int) ($pending_stmt->get_result()->fetch_assoc()['c'] ?? 0);
            $pending_stmt->close();
        } catch (mysqli_sql_exception $e) {
            error_log('hod/dashboard.php: exam approval-workflow columns unavailable (has migration_tier8.sql been run?): ' . $e->getMessage());
        }

        // Department-scoped pass-rate trend + weakest topics -- same
        // approach and caveats as admin/dashboard.php's system-wide
        // version (compute_exam_score() per submission, capped at 300
        // most recent graded submissions for this department).
        $trend_weeks = [];
        try {
            $trend_stmt = $conn->prepare("
                SELECT es.id, es.exam_id, es.submitted_at, e.pass_percentage
                FROM exam_submissions es
                JOIN exams e ON es.exam_id = e.id
                JOIN subjects sub ON e.subject_id = sub.id
                WHERE sub.department_id = ? AND es.status = 'graded' AND es.submitted_at IS NOT NULL
                ORDER BY es.submitted_at DESC
                LIMIT 300
            ");
            $trend_stmt->bind_param('i', $dept_id);
            $trend_stmt->execute();
            $trend_rows = $trend_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $trend_stmt->close();

            foreach ($trend_rows as $row) {
                $score = compute_exam_score($conn, (int) $row['exam_id'], (int) $row['id']);
                if (!$score['fully_graded']) {
                    continue;
                }
                $week_key = date('o-\WW', strtotime($row['submitted_at']));
                if (!isset($trend_weeks[$week_key])) {
                    $trend_weeks[$week_key] = ['pass' => 0, 'total' => 0, 'percent_sum' => 0.0];
                }
                $trend_weeks[$week_key]['total']++;
                $trend_weeks[$week_key]['percent_sum'] += $score['percent'];
                if (exam_pass_status($score['percent'], (float) $row['pass_percentage'])['status'] === 'pass') {
                    $trend_weeks[$week_key]['pass']++;
                }
            }
            ksort($trend_weeks);
            $trend_weeks = array_slice($trend_weeks, -12, null, true);
        } catch (mysqli_sql_exception $e) {
            error_log('hod/dashboard.php: pass-rate trend query failed: ' . $e->getMessage());
        }
        $trend_labels = array_keys($trend_weeks);
        $trend_pass_rates = array_map(function ($w) { return $w['total'] > 0 ? round(($w['pass'] / $w['total']) * 100, 1) : 0; }, $trend_weeks);
        $trend_avg_percent = array_map(function ($w) { return $w['total'] > 0 ? round($w['percent_sum'] / $w['total'], 1) : 0; }, $trend_weeks);

        try {
            $weak_stmt = $conn->prepare("
                SELECT q.topic,
                       COUNT(*) AS attempts,
                       SUM(CASE WHEN qo.is_correct = 1 THEN 1 ELSE 0 END) AS correct
                FROM student_answers sa
                JOIN questions q ON sa.question_id = q.id
                JOIN question_options qo ON sa.selected_option_id = qo.id
                JOIN exam_submissions es ON sa.submission_id = es.id
                JOIN exams e ON es.exam_id = e.id
                JOIN subjects sub ON e.subject_id = sub.id
                WHERE sub.department_id = ? AND q.topic IS NOT NULL AND q.topic != ''
                GROUP BY q.topic
                HAVING COUNT(*) >= 3
                ORDER BY (SUM(CASE WHEN qo.is_correct = 1 THEN 1 ELSE 0 END) / COUNT(*)) ASC
                LIMIT 8
            ");
            $weak_stmt->bind_param('i', $dept_id);
            $weak_stmt->execute();
            $weak_topics = $weak_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $weak_stmt->close();
        } catch (mysqli_sql_exception $e) {
            error_log('hod/dashboard.php: weak-topics query failed: ' . $e->getMessage());
        }
    }
} catch (mysqli_sql_exception $e) {
    error_log('hod/dashboard.php: academic hierarchy tables unavailable (has migration_tier5.sql been run?): ' . $e->getMessage());
    $department = null;
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HOD Dashboard - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <header class="custom-header content-full">
        <div class="header-left">
            <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Logo" class="header-logo">
            <h1 class="header-title">HOD Dashboard</h1>
        </div>
        <div class="d-flex align-items-center gap-2">
            <div class="dropdown">
                <button class="notif-bell" type="button" id="notifBell" data-bs-toggle="dropdown" data-bs-auto-close="true" aria-expanded="false" title="Notifications">
                    <i class="bi bi-bell"></i>
                    <?php if ($hod_notification_count > 0): ?>
                        <span class="notif-badge"><?php echo $hod_notification_count > 9 ? '9+' : $hod_notification_count; ?></span>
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
                    <?php if ($hod_notification_count === 0): ?>
                        <div class="notif-empty"><i class="bi bi-check2-circle"></i> You're all caught up.</div>
                    <?php else: ?>
                        <?php foreach ($hod_notifications as $n): ?>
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
                    <?php if (!empty($hod_notifications)): ?>
                        <div class="notif-footer">
                            <a href="<?php echo SITE_URL; ?>/mark_notifications_read.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifMarkAllBtn">Mark all as read</a>
                            <a href="<?php echo SITE_URL; ?>/clear_notifications.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifClearAllBtn">Clear all</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php $menu_user_name = $hod_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
        </div>
    </header>

    <div class="container py-4">
        <?php if (isset($_GET['error'])): ?>
            <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($_GET['error']); ?></div>
        <?php endif; ?>

        <?php if (!$department): ?>
            <div class="card">
                <div class="card-body text-center text-muted py-5">
                    <i class="bi bi-building" style="font-size: 2rem;"></i>
                    <p class="mb-0 mt-2">You haven't been assigned as HOD of a department yet. Ask an admin to assign you to one in Manage Departments.</p>
                </div>
            </div>
        <?php else: ?>
            <h4 class="mb-3"><i class="bi bi-building"></i> <?php echo htmlspecialchars($department['name']); ?></h4>
            <div class="row mb-4">
                <div class="col-md-4 col-6">
                    <div class="stats-box">
                        <h5><i class="bi bi-person-workspace"></i> Teachers</h5>
                        <p><?php echo $teacher_count; ?></p>
                    </div>
                </div>
                <div class="col-md-4 col-6">
                    <div class="stats-box">
                        <h5><i class="bi bi-people"></i> Classes</h5>
                        <p><?php echo $class_count; ?></p>
                    </div>
                </div>
                <div class="col-md-4 col-6">
                    <div class="stats-box">
                        <h5><i class="bi bi-collection"></i> Exams</h5>
                        <p><?php echo $exam_count; ?></p>
                    </div>
                </div>
            </div>
            <a href="approve_exams.php" class="btn btn-primary btn-custom mb-3">
                <i class="bi bi-hourglass-split"></i> Approve Exams
                <?php if ($pending_approval_count > 0): ?><span class="badge bg-light text-dark ms-1"><?php echo $pending_approval_count; ?></span><?php endif; ?>
            </a>

            <div class="row">
                <div class="col-md-6">
                    <div class="chart-card">
                        <h5><i class="bi bi-graph-up"></i> Pass Rate Trend (last <?php echo count($trend_labels); ?> weeks)</h5>
                        <?php if (empty($trend_labels)): ?>
                            <p class="text-muted text-center mb-0 py-4">Not enough graded exams in this department yet to chart a trend.</p>
                        <?php else: ?>
                            <div class="chart-card-canvas-wrap"><canvas id="hodTrendChart"></canvas></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="chart-card">
                        <h5><i class="bi bi-exclamation-triangle"></i> Weakest Topics</h5>
                        <?php if (empty($weak_topics)): ?>
                            <p class="text-muted text-center mb-0 py-4">Not enough MCQ/True-False attempts yet per topic (need 3+) in this department.</p>
                        <?php else: ?>
                            <div class="chart-card-canvas-wrap"><canvas id="hodWeakTopicsChart"></canvas></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/notifications.js"></script>
    <?php if (!empty($trend_labels) || !empty($weak_topics)): ?>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.4/chart.umd.min.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        const brand = '#4f46e5', success = '#16a34a', warning = '#d97706';
        <?php if (!empty($trend_labels)): ?>
        new Chart(document.getElementById('hodTrendChart'), {
            type: 'line',
            data: {
                labels: <?php echo json_encode(array_values($trend_labels)); ?>,
                datasets: [
                    { label: 'Pass rate %', data: <?php echo json_encode(array_values($trend_pass_rates)); ?>, borderColor: success, backgroundColor: success, tension: 0.3 },
                    { label: 'Avg score %', data: <?php echo json_encode(array_values($trend_avg_percent)); ?>, borderColor: brand, backgroundColor: brand, tension: 0.3 }
                ]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 12 } } } },
                scales: { y: { beginAtZero: true, max: 100, ticks: { precision: 0 } } }
            }
        });
        <?php endif; ?>
        <?php if (!empty($weak_topics)): ?>
        new Chart(document.getElementById('hodWeakTopicsChart'), {
            type: 'bar',
            data: {
                labels: <?php echo json_encode(array_map(function ($t) { return $t['topic']; }, $weak_topics)); ?>,
                datasets: [{
                    label: 'Correctness %',
                    data: <?php echo json_encode(array_map(function ($t) { return round(($t['correct'] / max(1, $t['attempts'])) * 100, 1); }, $weak_topics)); ?>,
                    backgroundColor: warning, borderRadius: 6
                }]
            },
            options: {
                indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { x: { beginAtZero: true, max: 100, ticks: { precision: 0 } } }
            }
        });
        <?php endif; ?>
    });
    </script>
    <?php endif; ?>
</body>
</html>
