<?php
ob_start();

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/announcements_widget.php';

require_student();

$conn = db_connect();
$student_id = $_SESSION['user_id'];

// Set timezone to UTC for consistency with database
date_default_timezone_set('UTC');

// Get server time for initial sync
$server_time = new DateTime('now', new DateTimeZone('UTC'));
$server_time_ms = $server_time->getTimestamp() * 1000; // Pass to JS in milliseconds

$stmt = $conn->prepare("SELECT username, email, profile_photo, class_id, created_at FROM users WHERE id = ?");
$stmt->bind_param('i', $student_id);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$student_name = $student['username'] ?? 'Student';
$student_email = $student['email'] ?? '';
$profile_photo = $student['profile_photo'] ?? null;
$student_class_id = $student['class_id'] ? (int) $student['class_id'] : 0; // 0 = sentinel, never a real class id
$join_date = $student['created_at'] ? date('F j, Y', strtotime($student['created_at'])) : 'Unknown';
$stmt->close();

// Fetch exams with sorting to prioritize statuses. An exam with class_id
// NULL stays visible to every student (pre-classes behavior); otherwise
// it's only shown to students enrolled in that class.
$exams_stmt = $conn->prepare("
    SELECT e.id, e.title, e.created_at, e.deadline, e.published_at, e.start_at, u.username AS teacher_name
    FROM exams e
    LEFT JOIN users u ON e.teacher_id = u.id
    WHERE e.status IN ('published', 'republished')
      AND (e.class_id IS NULL OR e.class_id = ?)
    ORDER BY
        CASE
            WHEN (e.start_at IS NULL OR e.start_at <= NOW()) AND (e.deadline IS NULL OR e.deadline >= NOW()) AND NOT EXISTS (SELECT 1 FROM exam_submissions es WHERE es.exam_id = e.id AND es.student_id = ?) THEN 1
            WHEN e.start_at IS NOT NULL AND e.start_at > NOW() AND NOT EXISTS (SELECT 1 FROM exam_submissions es WHERE es.exam_id = e.id AND es.student_id = ?) THEN 2
            WHEN EXISTS (SELECT 1 FROM exam_submissions es WHERE es.exam_id = e.id AND es.student_id = ?) THEN 3
            ELSE 4
        END,
        e.published_at DESC
");
$exams_stmt->bind_param('iiii', $student_class_id, $student_id, $student_id, $student_id);
$exams_stmt->execute();
$exams_result = $exams_stmt->get_result();

// Fetch submitted exams, keyed by exam_id => submission_id so the exams
// table below can link each taken exam straight to its own result
// (student/result_detail.php) instead of just showing a "Completed" badge.
$submitted_stmt = $conn->prepare("SELECT id, exam_id FROM exam_submissions WHERE student_id = ?");
$submitted_stmt->bind_param('i', $student_id);
$submitted_stmt->execute();
$submitted_result = $submitted_stmt->get_result();
$submitted_exams = [];
while ($row = $submitted_result->fetch_assoc()) {
    $submitted_exams[$row['exam_id']] = $row['id'];
}

// Calculate initial stats
$total_exams = $exams_result->num_rows;
$completed_exams = count($submitted_exams);
$available_to_take = 0;
$not_started_exams = 0;
$near_deadline = [];
$missed_exams = [];

$exams_result->data_seek(0);
while ($exam = $exams_result->fetch_assoc()) {
    $now = new DateTime('now', new DateTimeZone('UTC'));
    $deadline = $exam['deadline'] ? new DateTime($exam['deadline'], new DateTimeZone('UTC')) : null;
    $start_at = $exam['start_at'] ? new DateTime($exam['start_at'], new DateTimeZone('UTC')) : null;
    $is_submitted = isset($submitted_exams[$exam['id']]);

    if (!$is_submitted) {
        if ($deadline && $now > $deadline) {
            $missed_exams[] = [
                'title' => $exam['title'],
                'deadline' => date('F j, Y g:i A', strtotime($exam['deadline']) + 19800) // UTC to IST (+5:30)
            ];
        } elseif ($start_at && $now < $start_at) {
            $not_started_exams++;
        } elseif ((!$start_at || $now >= $start_at) && (!$deadline || $now <= $deadline)) {
            $available_to_take++;
            if ($deadline) {
                $days_until_deadline = ($deadline->getTimestamp() - $now->getTimestamp()) / (60 * 60 * 24);
                if ($days_until_deadline <= 7 && $days_until_deadline >= 0) {
                    $near_deadline[] = [
                        'title' => $exam['title'],
                        'deadline' => date('F j, Y g:i A', strtotime($exam['deadline']) + 19800),
                        'days_left' => floor($days_until_deadline)
                    ];
                }
            }
        }
    }
}

// Build an in-app notification feed from data already computed above.
// No new table required -- notifications are derived on each load from the
// student's upcoming/near-deadline/missed exams. Each entry: type (drives
// the icon/color), text, and an optional time hint.
$notifications = [];
foreach ($near_deadline as $nd) {
    $days = (int) $nd['days_left'];
    $when = $days <= 0 ? 'due today' : ($days === 1 ? 'due tomorrow' : "due in {$days} days");
    $notifications[] = ['type' => 'warning', 'icon' => 'bi-hourglass-split', 'text' => htmlspecialchars($nd['title']) . " is {$when}.", 'time' => $nd['deadline']];
}
if ($available_to_take > 0) {
    $notifications[] = ['type' => 'success', 'icon' => 'bi-play-circle', 'text' => "You have {$available_to_take} exam" . ($available_to_take === 1 ? '' : 's') . " available to take now.", 'time' => ''];
}
if ($not_started_exams > 0) {
    $notifications[] = ['type' => 'info', 'icon' => 'bi-clock', 'text' => "{$not_started_exams} upcoming exam" . ($not_started_exams === 1 ? '' : 's') . " scheduled to open soon.", 'time' => ''];
}
foreach ($missed_exams as $me) {
    $notifications[] = ['type' => 'danger', 'icon' => 'bi-x-circle', 'text' => htmlspecialchars($me['title']) . ' deadline has passed.', 'time' => $me['deadline']];
}

// Persisted, event-driven notifications (result graded, parent linked,
// etc. -- see notify_user() in includes/functions.php) are prepended
// ahead of the derived ones above so the most meaningful, one-time events
// surface first. Wrapped in try/catch so a database that hasn't had
// migration_tier1.sql run yet (no `notifications` table) just shows the
// derived notifications instead of fatally crashing the dashboard.
$db_notifications = [];
try {
    $db_notif_stmt = $conn->prepare("SELECT id, type, message, link FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 10");
    $db_notif_stmt->bind_param('i', $student_id);
    $db_notif_stmt->execute();
    $db_notif_result = $db_notif_stmt->get_result();
    while ($row = $db_notif_result->fetch_assoc()) {
        $notif_style = notif_icon_for_type($row['type']);
        $db_notifications[] = ['id' => (int) $row['id'], 'type' => $notif_style['css'], 'icon' => $notif_style['icon'], 'text' => htmlspecialchars($row['message']), 'time' => '', 'link' => $row['link']];
    }
    $db_notif_stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('student/dashboard.php: notifications table unavailable (has migration_tier1.sql been run?): ' . $e->getMessage());
}
$notifications = array_merge($db_notifications, $notifications);

$notification_count = count($notifications);

// Profile editing and password changes now live on the dedicated
// profile.php / change_password.php pages (linked from the sidebar and the
// header user-menu) instead of an inline form on this dashboard -- so the
// POST handlers that used to live here were removed along with that form.

ob_end_flush();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Dashboard - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <header class="custom-header content-full" id="header">
        <div class="header-left">
            <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Logo" class="header-logo">
            <button class="menu-button" id="menuToggle"><i class="bi bi-list"></i></button>
            <h1 class="header-title">Student Dashboard</h1>
        </div>
        <div class="header-right d-flex align-items-center gap-2">
            <div class="dropdown">
                <button class="notif-bell" type="button" id="notifBell" data-bs-toggle="dropdown" data-bs-auto-close="true" aria-expanded="false" title="Notifications">
                    <i class="bi bi-bell"></i>
                    <?php if ($notification_count > 0): ?>
                        <span class="notif-badge"><?php echo $notification_count > 9 ? '9+' : $notification_count; ?></span>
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
                    <?php if ($notification_count === 0): ?>
                        <div class="notif-empty"><i class="bi bi-check2-circle"></i> You're all caught up.</div>
                    <?php else: ?>
                        <?php foreach ($notifications as $n): ?>
                            <div class="notif-item notif-<?php echo $n['type']; ?>"<?php echo isset($n['id']) ? ' data-notif-id="' . (int) $n['id'] . '"' : ''; ?>>
                                <?php if (!empty($n['link'])): ?><a href="<?php echo SITE_URL . '/' . htmlspecialchars($n['link']); ?>" class="notif-link"><?php endif; ?>
                                <i class="bi <?php echo $n['icon']; ?>"></i>
                                <div>
                                    <div class="notif-text"><?php echo $n['text']; ?></div>
                                    <?php if (!empty($n['time'])): ?><div class="notif-time"><?php echo htmlspecialchars($n['time']); ?></div><?php endif; ?>
                                </div>
                                <?php echo !empty($n['link']) ? '</a>' : ''; ?>
                                <?php if (isset($n['id'])): ?>
                                    <button type="button" class="notif-dismiss-btn" data-id="<?php echo (int) $n['id']; ?>" aria-label="Dismiss"><i class="bi bi-x"></i></button>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </div>
                    <?php if (!empty($db_notifications)): ?>
                        <div class="notif-footer">
                            <a href="<?php echo SITE_URL; ?>/mark_notifications_read.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifMarkAllBtn">Mark all as read</a>
                            <a href="<?php echo SITE_URL; ?>/clear_notifications.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifClearAllBtn">Clear all</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php $menu_user_name = $student_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
        </div>
    </header>

    <div class="sidebar" id="sidebar">
        <button class="sidebar-close" id="sidebarClose"><i class="bi bi-x"></i></button>
        <div class="sidebar-profile">
            <img src="<?php echo $profile_photo ? SITE_URL . '/' . $profile_photo : 'https://via.placeholder.com/120'; ?>" alt="Profile Photo">
            <h4><?php echo htmlspecialchars($student_name); ?></h4>
        </div>
        <ul class="sidebar-menu">
            <li><a href="dashboard.php"><i class="bi bi-house-door"></i> Dashboard</a></li>
            <li><a href="dashboard.php"><i class="bi bi-list-check"></i> View Available Exams</a></li>
            <li><a href="view_exams.php"><i class="bi bi-bar-chart"></i> View Results</a></li>
            <li><a href="report_card.php"><i class="bi bi-file-earmark-pdf"></i> Report Card</a></li>
            <li><a href="id_card.php"><i class="bi bi-person-vcard"></i> My ID Card</a></li>
            <li><a href="<?php echo SITE_URL; ?>/change_password.php"><i class="bi bi-key"></i> Change Password</a></li>
            <li><a href="<?php echo SITE_URL; ?>/profile.php"><i class="bi bi-person-circle"></i> My Profile</a></li>
            <li><a href="<?php echo SITE_URL; ?>/auth/logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a></li>
        </ul>
    </div>

    <div class="container content-full" id="mainContainer">
        <?php render_announcements_widget($conn, $student_class_id ?: null); ?>
        <div class="dashboard-header text-center">
            <img src="<?php echo $profile_photo ? SITE_URL . '/' . $profile_photo : 'https://via.placeholder.com/100'; ?>" alt="Profile Photo" class="profile-photo">
            <h2 class="welcome-text">Welcome, <?php echo htmlspecialchars($student_name); ?>!</h2>
            <p class="text-muted mb-0">Your Dashboard</p>

            <div class="mt-3">
                <a href="view_exams.php" class="btn btn-info btn-custom"><i class="bi bi-bar-chart-line"></i> View My Results</a>
            </div>

            <div class="exam-stats mt-4">
                <div class="stat-box" onclick="filterExams('all')">
                    <h5><i class="bi bi-collection"></i> Total Exams</h5>
                    <p class="total-exams"><?php echo $total_exams; ?></p>
                </div>
                <div class="stat-box" onclick="filterExams('available')">
                    <h5><i class="bi bi-play-circle"></i> Available to Take</h5>
                    <p class="available-exams" id="availableToTakeCount"><?php echo $available_to_take; ?></p>
                </div>
                <div class="stat-box" onclick="filterExams('taken')" title="Show your taken exams below">
                    <h5><i class="bi bi-check-circle"></i> Taken</h5>
                    <p class="taken-exams"><?php echo $completed_exams; ?></p>
                </div>
                <div class="stat-box" onclick="filterExams('near_deadline')">
                    <h5><i class="bi bi-hourglass-split"></i> Near Deadline</h5>
                    <p class="near-deadline-exams"><?php echo count($near_deadline); ?></p>
                </div>
                <div class="stat-box" onclick="filterExams('missed')">
                    <h5><i class="bi bi-x-circle"></i> Missed Exams</h5>
                    <p class="missed-exams"><?php echo count($missed_exams); ?></p>
                </div>
                <div class="stat-box" onclick="filterExams('not_started')">
                    <h5><i class="bi bi-clock"></i> Not Started</h5>
                    <p class="not-started-exams"><?php echo $not_started_exams; ?></p>
                </div>
            </div>
        </div>

        <?php if (isset($_GET['success'])): ?>
            <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($_GET['success']); ?></div>
        <?php endif; ?>
        <?php if (isset($_GET['error'])): ?>
            <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($_GET['error']); ?></div>
        <?php endif; ?>

        <div class="row">
            <div class="col-12 mb-4">
                <div class="card">
                    <div class="card-header"><i class="bi bi-journal-text"></i> Available Exams</div>
                    <div class="card-body">
                        <?php if ($exams_result->num_rows === 0): ?>
                            <p class="text-muted text-center">No exams available at the moment.</p>
                        <?php else: ?>
                            <table class="table table-hover" id="examsTable">
                                <thead>
                                    <tr>
                                        <th scope="col">#</th>
                                        <th scope="col">Exam Title</th>
                                        <th scope="col">Created At</th>
                                        <th scope="col">Start At (IST)</th>
                                        <th scope="col">Deadline (IST)</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $exams_result->data_seek(0);
                                    $exam_counter = 1;
                                    $now = new DateTime('now', new DateTimeZone('UTC'));
                                    while ($exam = $exams_result->fetch_assoc()):
                                        $deadline = $exam['deadline'] ? new DateTime($exam['deadline'], new DateTimeZone('UTC')) : null;
                                        $start_at = $exam['start_at'] ? new DateTime($exam['start_at'], new DateTimeZone('UTC')) : null;
                                        $is_submitted = isset($submitted_exams[$exam['id']]);
                                        $is_today = (date('Y-m-d', strtotime($exam['published_at'] ?? $exam['created_at'])) === date('Y-m-d'));

                                        // Convert UTC timestamps to IST
                                        $now_ist_timestamp = $now->getTimestamp() + 19800;
                                        $start_at_ist_timestamp = $start_at ? ($start_at->getTimestamp() + 19800) : null;
                                        $deadline_ist_timestamp = $deadline ? ($deadline->getTimestamp() + 19800) : null;

                                        // Determine status
                                        $is_missed = !$is_submitted && $deadline && $now_ist_timestamp > $deadline_ist_timestamp;
                                        $is_not_started = !$is_submitted && $start_at && $now_ist_timestamp < $start_at_ist_timestamp;
                                        $is_available = !$is_submitted && (!$start_at || $now_ist_timestamp >= $start_at_ist_timestamp) && (!$deadline || $now_ist_timestamp <= $deadline_ist_timestamp);

                                        // Display times in IST
                                        $deadline_display = $exam['deadline'] ? date('F j, Y g:i A', strtotime($exam['deadline']) + 19800) : 'No Deadline';
                                        $start_display = $exam['start_at'] ? date('F j, Y g:i A', strtotime($exam['start_at']) + 19800) : 'Immediate';
                                        $teacher_display = $exam['teacher_name'] ? " - Taken by " . htmlspecialchars($exam['teacher_name']) : " - Taken by Unknown";
                                    ?>
                                        <tr class="<?php echo $is_today && $is_available ? 'highlight-today' : ''; ?>"
                                            data-exam-id="<?php echo $exam['id']; ?>"
                                            data-start-at="<?php echo $exam['start_at'] ? (strtotime($exam['start_at']) * 1000) : ''; ?>"
                                            data-deadline="<?php echo $exam['deadline'] ? (strtotime($exam['deadline']) * 1000) : ''; ?>"
                                            data-submitted="<?php echo $is_submitted ? '1' : '0'; ?>"
                                            data-submission-id="<?php echo $is_submitted ? (int) $submitted_exams[$exam['id']] : ''; ?>"
                                            data-status="<?php echo $is_submitted ? 'taken' : ($is_missed ? 'missed' : ($is_not_started ? 'not_started' : 'available')); ?>">
                                            <td><?php echo $exam_counter++; ?></td>
                                            <td><?php echo htmlspecialchars($exam['title']) . $teacher_display; ?></td>
                                            <td><?php echo date('F j, Y', strtotime($exam['created_at'])); ?></td>
                                            <td><?php echo $start_display; ?></td>
                                            <td><?php echo $deadline_display; ?></td>
                                            <td class="status-cell">
                                                <?php
                                                if ($is_submitted) {
                                                    echo 'Taken';
                                                } elseif ($is_missed) {
                                                    echo 'Missed';
                                                } elseif ($is_not_started) {
                                                    echo 'Not Started';
                                                } else {
                                                    echo 'Available';
                                                }
                                                ?>
                                            </td>
                                            <td class="action-cell">
                                                <?php if ($is_submitted): ?>
                                                    <a href="result_detail.php?submission_id=<?php echo (int) $submitted_exams[$exam['id']]; ?>" class="btn btn-sm btn-success">
                                                        <i class="bi bi-eye"></i> View Result
                                                    </a>
                                                <?php elseif ($is_missed): ?>
                                                    <span class="badge bg-danger">Missed</span>
                                                <?php elseif ($is_not_started): ?>
                                                    <span class="badge bg-warning">Not Started</span>
                                                <?php else: ?>
                                                    <a href="take_exam.php?id=<?php echo $exam['id']; ?>"
                                                       class="btn btn-primary btn-sm take-exam-btn"
                                                       data-exam-id="<?php echo $exam['id']; ?>">
                                                        Take Exam
                                                    </a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                            <div class="exam-note">
                                <h5><i class="bi bi-info-circle"></i> Exam Status Guide</h5>
                                <ul>
                                    <li><strong>Available:</strong> Take these exams now before the deadline!</li>
                                    <li><strong>Not Started:</strong> These exams will open soon. Check the start time.</li>
                                    <li><strong>Taken:</strong> You've completed these exams. See results!</li>
                                    <li><strong>Missed:</strong> These exams are past due and can't be taken.</li>
                                    <li><strong>Near Deadline:</strong> Hurry! These exams are due within 7 days.</li>
                                </ul>
                                <p>All times are in IST (UTC+05:30). Click the stat boxes above to filter exams.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="footer-content">
        <?php require_once __DIR__ . '/../includes/footer.php'; ?>
    </div>

    <div class="modal fade" id="examNotStartedModal" tabindex="-1" aria-labelledby="examNotStartedModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="examNotStartedModalLabel">Exam Not Available</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    The exam has not started yet. Please wait until the IST start time set by the teacher.
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK</button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="examMissedModal" tabindex="-1" aria-labelledby="examMissedModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="examMissedModalLabel">Exam Missed</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    The deadline for this exam has passed. It is no longer available to take.
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/sidebar.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/notifications.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const IST_OFFSET = 19800000; // UTC+05:30 in milliseconds
        const serverTimeUTC = <?php echo $server_time_ms; ?>; // Server time in ms (UTC)
        let timeOffset = serverTimeUTC - Date.now(); // Adjust for client-server difference

        function getAdjustedIST() {
            const nowUTC = Date.now() + timeOffset; // Adjust client time to match server
            return nowUTC + IST_OFFSET;
        }

        // Flash-message auto-dismiss/toast styling is now handled uniformly
        // by assets/js/alerts.js (loaded above) instead of a one-off inline
        // timer here.

        // Exam handling logic
        const examNotStartedModal = new bootstrap.Modal(document.getElementById('examNotStartedModal'));
        const examMissedModal = new bootstrap.Modal(document.getElementById('examMissedModal'));

        function updateExamStatus() {
            const nowIST = getAdjustedIST();
            const rows = document.querySelectorAll('#examsTable tbody tr');
            let availableToTakeCount = 0;

            rows.forEach(row => {
                const examId = parseInt(row.getAttribute('data-exam-id'));
                const startAt = row.getAttribute('data-start-at') ? parseInt(row.getAttribute('data-start-at')) : null; // UTC start time in ms
                const deadline = row.getAttribute('data-deadline') ? parseInt(row.getAttribute('data-deadline')) : null; // UTC deadline in ms
                const isSubmitted = row.getAttribute('data-submitted') === '1';
                const statusCell = row.querySelector('.status-cell');
                const actionCell = row.querySelector('.action-cell');

                // Convert UTC timestamps to IST
                const startAtIST = startAt ? startAt + IST_OFFSET : null;
                const deadlineIST = deadline ? deadline + IST_OFFSET : null;

                let newStatus = '';
                let actionHTML = '';

                if (isSubmitted) {
                    newStatus = 'Taken';
                    const submissionId = row.getAttribute('data-submission-id');
                    actionHTML = submissionId
                        ? `<a href="result_detail.php?submission_id=${submissionId}" class="btn btn-sm btn-success"><i class="bi bi-eye"></i> View Result</a>`
                        : '<span class="badge bg-success">Completed</span>';
                } else if (deadline && nowIST > deadlineIST) {
                    newStatus = 'Missed';
                    actionHTML = '<span class="badge bg-danger">Missed</span>';
                } else if (startAt && nowIST < startAtIST) {
                    newStatus = 'Not Started';
                    actionHTML = '<span class="badge bg-warning">Not Started</span>';
                } else {
                    newStatus = 'Available';
                    actionHTML = `<a href="take_exam.php?id=${examId}" class="btn btn-primary btn-sm take-exam-btn" data-exam-id="${examId}">Take Exam</a>`;
                    availableToTakeCount++;
                }

                // Update status and action if changed
                if (statusCell.textContent.trim() !== newStatus) {
                    statusCell.textContent = newStatus;
                    row.setAttribute('data-status', newStatus.toLowerCase().replace(' ', '_'));
                }
                if (actionCell.innerHTML.trim() !== actionHTML.trim()) {
                    actionCell.innerHTML = actionHTML;
                }

                // Highlight today's available exams
                const isToday = row.classList.contains('highlight-today');
                if (newStatus === 'Available' && isToday) {
                    row.classList.add('highlight-today');
                } else {
                    row.classList.remove('highlight-today');
                }
            });

            // Update available to take count
            const availableToTakeElement = document.getElementById('availableToTakeCount');
            if (availableToTakeElement && availableToTakeElement.textContent !== availableToTakeCount.toString()) {
                availableToTakeElement.textContent = availableToTakeCount;
            }
        }

        // Filter exams based on stat box click
        function filterExams(filter) {
            const rows = document.querySelectorAll('#examsTable tbody tr');
            rows.forEach(row => {
                const status = row.getAttribute('data-status');
                const deadline = row.getAttribute('data-deadline') ? parseInt(row.getAttribute('data-deadline')) + IST_OFFSET : null;
                const nowIST = getAdjustedIST();
                const isNearDeadline = deadline && ((deadline - nowIST) / (1000 * 60 * 60 * 24)) <= 7 && ((deadline - nowIST) / (1000 * 60 * 60 * 24)) >= 0 && status === 'available';

                if (filter === 'all' ||
                    (filter === 'available' && status === 'available') ||
                    (filter === 'taken' && status === 'taken') ||
                    (filter === 'missed' && status === 'missed') ||
                    (filter === 'not_started' && status === 'not_started') ||
                    (filter === 'near_deadline' && isNearDeadline)) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
            document.getElementById('examsTable').scrollIntoView({ behavior: 'smooth' });
        }

        // Initial update and periodic refresh
        updateExamStatus();
        setInterval(updateExamStatus, 1000); // Update every second

        // Handle Take Exam button clicks with precise validation
        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.take-exam-btn');
            if (btn) {
                e.preventDefault(); // Prevent default navigation until validated
                const examId = btn.getAttribute('data-exam-id');
                const row = btn.closest('tr');
                const startAt = row.getAttribute('data-start-at') ? parseInt(row.getAttribute('data-start-at')) : null;
                const deadline = row.getAttribute('data-deadline') ? parseInt(row.getAttribute('data-deadline')) : null;
                const isSubmitted = row.getAttribute('data-submitted') === '1';
                const nowIST = getAdjustedIST();
                const startAtIST = startAt ? startAt + IST_OFFSET : null;
                const deadlineIST = deadline ? deadline + IST_OFFSET : null;

                if (isSubmitted) {
                    return; // Shouldn't happen due to button rendering logic
                } else if (deadline && nowIST > deadlineIST) {
                    examMissedModal.show();
                } else if (startAt && nowIST < startAtIST) {
                    examNotStartedModal.show();
                } else {
                    window.location.href = `take_exam.php?id=${examId}`;
                }
            }
        });
    });
    </script>
</body>
</html>

<?php
$exams_stmt->close();
$submitted_stmt->close();
$conn->close();
?>
