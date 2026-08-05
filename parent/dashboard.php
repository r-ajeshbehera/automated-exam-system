<?php
/**
 * Parent: read-only dashboard listing each linked child's exam results.
 *
 * Deliberately read-only -- every query here is a SELECT. Parents cannot
 * touch an exam, a grade, or a submission; the only "write" a parent
 * account can ever do on this app is change their own password/profile
 * photo (profile.php / change_password.php, shared with every role).
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/announcements_widget.php';

require_parent();

$conn = db_connect();
$parent_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT username, email, profile_photo FROM users WHERE id = ?");
$stmt->bind_param('i', $parent_id);
$stmt->execute();
$parent = $stmt->get_result()->fetch_assoc();
$parent_name = $parent['username'] ?? 'Parent';
$profile_photo = $parent['profile_photo'] ?? null;
$stmt->close();

// Persisted, event-driven notifications -- no notify_user() call targets
// the parent role yet, but the bell is wired up the same way as every
// other role's dashboard so it's consistent sitewide and ready the moment
// one does. Same try/catch degrade-gracefully pattern as those.
$parent_notifications = [];
try {
    $parent_notif_stmt = $conn->prepare("SELECT id, type, message, link FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 10");
    $parent_notif_stmt->bind_param('i', $parent_id);
    $parent_notif_stmt->execute();
    $parent_notif_result = $parent_notif_stmt->get_result();
    while ($row = $parent_notif_result->fetch_assoc()) {
        $notif_style = notif_icon_for_type($row['type']);
        $parent_notifications[] = ['id' => (int) $row['id'], 'type' => $notif_style['css'], 'icon' => $notif_style['icon'], 'text' => htmlspecialchars($row['message']), 'link' => $row['link']];
    }
    $parent_notif_stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('parent/dashboard.php: notifications table unavailable (has migration_tier1.sql been run?): ' . $e->getMessage());
}
$parent_notification_count = count($parent_notifications);

$children_stmt = $conn->prepare("
    SELECT u.id, u.username, u.email, c.name AS class_name
    FROM parent_student_links psl
    JOIN users u ON psl.student_id = u.id
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE psl.parent_id = ?
    ORDER BY u.username
");
$children_stmt->bind_param('i', $parent_id);
$children_stmt->execute();
$children = $children_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$children_stmt->close();

foreach ($children as &$child) {
    $results_stmt = $conn->prepare("
        SELECT es.id AS submission_id, es.exam_id, es.submitted_at, e.title, e.pass_percentage
        FROM exam_submissions es
        JOIN exams e ON es.exam_id = e.id
        WHERE es.student_id = ? AND es.status IN ('submitted', 'graded')
        ORDER BY es.submitted_at DESC
        LIMIT 20
    ");
    $results_stmt->bind_param('i', $child['id']);
    $results_stmt->execute();
    $results = $results_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $results_stmt->close();

    foreach ($results as &$r) {
        $score = compute_exam_score($conn, (int) $r['exam_id'], (int) $r['submission_id']);
        $r['score'] = $score;
        $r['grade'] = exam_grade_letter($score['percent']);
        $r['pass'] = exam_pass_status($score['percent'], (float) $r['pass_percentage']);
    }
    unset($r);
    $child['results'] = $results;
}
unset($child);

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Parent Dashboard - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <header class="custom-header content-full">
        <div class="header-left">
            <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Logo" class="header-logo">
            <h1 class="header-title">Parent Dashboard</h1>
        </div>
        <div class="d-flex align-items-center gap-2">
            <div class="dropdown">
                <button class="notif-bell" type="button" id="notifBell" data-bs-toggle="dropdown" data-bs-auto-close="true" aria-expanded="false" title="Notifications">
                    <i class="bi bi-bell"></i>
                    <?php if ($parent_notification_count > 0): ?>
                        <span class="notif-badge"><?php echo $parent_notification_count > 9 ? '9+' : $parent_notification_count; ?></span>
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
                    <?php if ($parent_notification_count === 0): ?>
                        <div class="notif-empty"><i class="bi bi-check2-circle"></i> You're all caught up.</div>
                    <?php else: ?>
                        <?php foreach ($parent_notifications as $n): ?>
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
                    <?php if (!empty($parent_notifications)): ?>
                        <div class="notif-footer">
                            <a href="<?php echo SITE_URL; ?>/mark_notifications_read.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifMarkAllBtn">Mark all as read</a>
                            <a href="<?php echo SITE_URL; ?>/clear_notifications.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifClearAllBtn">Clear all</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php $menu_user_name = $parent_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
        </div>
    </header>

    <div class="container py-4">
        <?php
        $announcements_conn = db_connect();
        render_announcements_widget($announcements_conn);
        $announcements_conn->close();
        ?>
        <?php if (isset($_GET['error'])): ?>
            <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($_GET['error']); ?></div>
        <?php endif; ?>

        <?php if (empty($children)): ?>
            <div class="card">
                <div class="card-body text-center text-muted py-5">
                    <i class="bi bi-person-hearts" style="font-size: 2rem;"></i>
                    <p class="mb-0 mt-2">No students are linked to your account yet. Please contact the school administrator.</p>
                </div>
            </div>
        <?php else: ?>
            <?php foreach ($children as $child): ?>
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <i class="bi bi-person-circle"></i> <?php echo htmlspecialchars($child['username']); ?>
                            <?php if ($child['class_name']): ?><span class="text-muted"> &middot; <?php echo htmlspecialchars($child['class_name']); ?></span><?php endif; ?>
                        </div>
                        <a href="report_card.php?student_id=<?php echo (int) $child['id']; ?>" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-file-earmark-pdf"></i> Report Card
                        </a>
                    </div>
                    <div class="card-body p-0">
                        <?php if (empty($child['results'])): ?>
                            <div class="text-center text-muted py-4">No completed exams yet.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover mb-0 align-middle">
                                    <thead>
                                        <tr>
                                            <th>Exam</th><th>Submitted</th><th>Score</th><th>Percentage</th><th>Grade</th><th>Result</th><th class="text-end">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($child['results'] as $r): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($r['title']); ?></td>
                                                <td><?php echo date('M j, Y g:i A', strtotime($r['submitted_at'])); ?></td>
                                                <td><?php echo number_format($r['score']['earned'], 2) . ' / ' . number_format($r['score']['total'], 2); ?></td>
                                                <?php if ($r['score']['fully_graded']): ?>
                                                    <td><?php echo number_format($r['score']['percent'], 2); ?>%</td>
                                                    <td><span class="grade-badge">Grade <?php echo htmlspecialchars($r['grade']); ?></span></td>
                                                    <td><span class="badge-pill <?php echo $r['pass']['class']; ?>"><?php echo $r['pass']['label']; ?></span></td>
                                                <?php else: ?>
                                                    <td colspan="3"><span class="badge-pill badge-fail"><i class="bi bi-hourglass-split"></i> Pending grading</span></td>
                                                <?php endif; ?>
                                                <td class="text-end">
                                                    <a href="view_child_result.php?submission_id=<?php echo (int) $r['submission_id']; ?>" class="btn btn-sm btn-outline-primary">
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
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/notifications.js"></script>
</body>
</html>
