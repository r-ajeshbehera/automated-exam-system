<?php
ob_start();

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/announcements_widget.php';

require_teacher();

$conn = db_connect();
$teacher_id = $_SESSION['user_id'];

date_default_timezone_set('UTC');

$stmt = $conn->prepare("SELECT username, email, profile_photo, created_at FROM users WHERE id = ?");
$stmt->bind_param('i', $teacher_id);
$stmt->execute();
$teacher_result = $stmt->get_result();
$teacher = $teacher_result->fetch_assoc();
$teacher_name = $teacher['username'];
$teacher_email = $teacher['email'] ?? '';
$profile_photo = $teacher['profile_photo'] ?? null;
$join_date = $teacher['created_at'] ? date('F j, Y', strtotime($teacher['created_at'])) : 'Unknown';
$stmt->close();

// deleted_at IS NULL: soft-deleted questions (see teacher/delete_question.php)
// are hidden from this "my questions" list even though the row still exists
// -- they're kept around only so exams/answers that already reference them
// keep working.
$questions_stmt = $conn->prepare("
    SELECT q.id, q.topic, q.question_text, q.exam_id, e.title AS exam_title
    FROM questions q
    LEFT JOIN exams e ON q.exam_id = e.id
    WHERE q.teacher_id = ? AND q.deleted_at IS NULL
");
$questions_stmt->bind_param('i', $teacher_id);
$questions_stmt->execute();
$questions_result = $questions_stmt->get_result();

$exams_stmt = $conn->prepare("SELECT id, title, status, created_at, deadline, start_at FROM exams WHERE teacher_id = ? ORDER BY created_at DESC");
$exams_stmt->bind_param('i', $teacher_id);
$exams_stmt->execute();
$exams_result = $exams_stmt->get_result();

$total_exams = $exams_result->num_rows;
$draft_exams = 0;
$published_exams = 0;
$draft_exams_array = [];
$exams_result->data_seek(0);
while ($exam = $exams_result->fetch_assoc()) {
    if ($exam['status'] === 'draft') {
        $draft_exams++;
        $draft_exams_array[] = $exam;
    } elseif ($exam['status'] === 'published' || $exam['status'] === 'republished') {
        $published_exams++;
    }
}
$exams_result->data_seek(0);

$total_questions = $questions_result->num_rows;
$assigned_questions = 0;
$new_questions = 0;
$questions_result->data_seek(0);
while ($row = $questions_result->fetch_assoc()) {
    if ($row['exam_id']) {
        $assigned_questions++;
    } else {
        $new_questions++;
    }
}

// Small header notification feed, derived from data already queried above
// (same "no new table needed" approach as student/dashboard.php).
$teacher_notifications = [];
if ($draft_exams > 0) {
    $teacher_notifications[] = ['type' => 'warning', 'icon' => 'bi-file-earmark-text', 'text' => "{$draft_exams} draft exam" . ($draft_exams === 1 ? '' : 's') . " waiting to be published."];
}
$recent_submissions_stmt = $conn->prepare("
    SELECT COUNT(*) AS c FROM exam_submissions es
    JOIN exams e ON es.exam_id = e.id
    WHERE e.teacher_id = ? AND es.submitted_at >= (NOW() - INTERVAL 1 DAY)
");
$recent_submissions_stmt->bind_param('i', $teacher_id);
$recent_submissions_stmt->execute();
$recent_submissions = (int) ($recent_submissions_stmt->get_result()->fetch_assoc()['c'] ?? 0);
$recent_submissions_stmt->close();
if ($recent_submissions > 0) {
    $teacher_notifications[] = ['type' => 'success', 'icon' => 'bi-inbox', 'text' => "{$recent_submissions} new submission" . ($recent_submissions === 1 ? '' : 's') . " in the last 24 hours."];
}
if ($new_questions > 0) {
    $teacher_notifications[] = ['type' => 'info', 'icon' => 'bi-stars', 'text' => "{$new_questions} question" . ($new_questions === 1 ? '' : 's') . " not yet assigned to an exam."];
}

// Persisted, event-driven notifications (e.g. "submission needs manual
// grading" -- see notify_user() in includes/functions.php) prepended ahead
// of the derived ones above. Wrapped in try/catch so a database that
// hasn't had migration_tier1.sql run yet (no `notifications` table) just
// shows the derived notifications instead of fatally crashing the
// dashboard.
$teacher_db_notifications = [];
try {
    $db_notif_stmt = $conn->prepare("SELECT id, type, message, link FROM notifications WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 10");
    $db_notif_stmt->bind_param('i', $teacher_id);
    $db_notif_stmt->execute();
    $db_notif_result = $db_notif_stmt->get_result();
    while ($row = $db_notif_result->fetch_assoc()) {
        $notif_style = notif_icon_for_type($row['type']);
        $teacher_db_notifications[] = ['id' => (int) $row['id'], 'type' => $notif_style['css'], 'icon' => $notif_style['icon'], 'text' => htmlspecialchars($row['message']), 'link' => $row['link']];
    }
    $db_notif_stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('teacher/dashboard.php: notifications table unavailable (has migration_tier1.sql been run?): ' . $e->getMessage());
}
$teacher_notifications = array_merge($teacher_db_notifications, $teacher_notifications);

$teacher_notification_count = count($teacher_notifications);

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
    <title>AES - Teacher Dashboard </title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <header class="custom-header content-full" id="header">
        <div style="display: flex; align-items: center;">
            <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Logo" class="header-logo">
            <button class="menu-button" id="menuToggle"><i class="bi bi-list"></i></button>
        </div>
        <h1 class="header-title">Teacher Dashboard</h1>
        <div class="d-flex align-items-center gap-2">
            <div class="dropdown">
                <button class="notif-bell" type="button" id="notifBell" data-bs-toggle="dropdown" data-bs-auto-close="true" aria-expanded="false" title="Notifications">
                    <i class="bi bi-bell"></i>
                    <?php if ($teacher_notification_count > 0): ?>
                        <span class="notif-badge"><?php echo $teacher_notification_count > 9 ? '9+' : $teacher_notification_count; ?></span>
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
                    <?php if ($teacher_notification_count === 0): ?>
                        <div class="notif-empty"><i class="bi bi-check2-circle"></i> You're all caught up.</div>
                    <?php else: ?>
                        <?php foreach ($teacher_notifications as $n): ?>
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
                    <?php if (!empty($teacher_db_notifications)): ?>
                        <div class="notif-footer">
                            <a href="<?php echo SITE_URL; ?>/mark_notifications_read.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifMarkAllBtn">Mark all as read</a>
                            <a href="<?php echo SITE_URL; ?>/clear_notifications.php?csrf_token=<?php echo urlencode(csrf_token()); ?>" class="notif-footer-btn" id="notifClearAllBtn">Clear all</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php $menu_user_name = $teacher_name; $menu_user_photo = $profile_photo; include __DIR__ . '/../includes/user_menu.php'; ?>
        </div>
    </header>

    <div class="sidebar" id="sidebar">
        <button class="sidebar-close" id="sidebarClose"><i class="bi bi-x"></i></button>
        <div class="sidebar-profile">
            <img src="<?php echo $profile_photo ? SITE_URL . '/' . $profile_photo : 'https://via.placeholder.com/100'; ?>" alt="Profile Photo">
            <h4><?php echo htmlspecialchars($teacher_name); ?> Sir.</h4>
        </div>
        <ul class="sidebar-menu">
            <li><a href="dashboard.php"><i class="bi bi-house-door"></i> Dashboard</a></li>
            <li><a href="generate_questions.php"><i class="bi bi-plus-circle"></i> Generate/Add Questions</a></li>
            <li><a href="create_exam.php"><i class="bi bi-file-earmark-plus"></i> Create Exam</a></li>
            <li><a href="smart_exam_builder.php"><i class="bi bi-magic"></i> Smart Exam Builder</a></li>
            <li><a href="view_results.php"><i class="bi bi-bar-chart"></i> View Results</a></li>
            <li><a href="<?php echo SITE_URL; ?>/change_password.php"><i class="bi bi-key"></i> Change Password</a></li>
            <li><a href="<?php echo SITE_URL; ?>/profile.php"><i class="bi bi-person-circle"></i> My Profile</a></li>
            <li><a href="<?php echo SITE_URL; ?>/auth/logout.php" onclick="return confirm('Are you sure you want to logout?');"><i class="bi bi-box-arrow-right"></i> Logout</a></li>
        </ul>
    </div>

    <div class="container mt-5 content-full" id="mainContainer">
        <?php render_announcements_widget($conn); ?>
        <div class="dashboard-header">
            <img src="<?php echo $profile_photo ? SITE_URL . '/' . $profile_photo : 'https://via.placeholder.com/100'; ?>" alt="Profile Photo" class="profile-photo">
            <h2 class="welcome-text">Welcome, <?php echo htmlspecialchars($teacher_name); ?> Sir</h2>
            <p class="text-muted">Manage Your Questions and Exams</p>
            <div class="mt-4">
                <a href="generate_questions.php" class="btn btn-primary btn-custom m-2"><i class="bi bi-plus-circle"></i> Add/Generate Questions</a>
                <a href="create_exam.php" class="btn btn-success btn-custom m-2"><i class="bi bi-file-earmark-plus"></i> Create Exam</a>
                <a href="view_results.php" class="btn btn-warning btn-custom m-2"><i class="bi bi-bar-chart"></i> View Results</a>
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
                <div class="row">
                    <div class="col-md-2 col-6">
                        <a href="#examsTable" class="stats-box" data-filter="all" onclick="filterExams('all')">
                            <h5><i class="bi bi-collection"></i> Total Exams</h5>
                            <p class="total-exams"><?php echo $total_exams; ?></p>
                        </a>
                    </div>
                    <div class="col-md-2 col-6">
                        <a href="#examsTable" class="stats-box" data-filter="draft" onclick="filterExams('draft')">
                            <h5><i class="bi bi-file-earmark-text"></i> Draft Exams</h5>
                            <p class="draft-exams"><?php echo $draft_exams; ?></p>
                        </a>
                    </div>
                    <div class="col-md-2 col-6">
                        <a href="#examsTable" class="stats-box" data-filter="published" onclick="filterExams('published')">
                            <h5><i class="bi bi-check-circle"></i> Published Exams</h5>
                            <p class="published-exams"><?php echo $published_exams; ?></p>
                        </a>
                    </div>
                    <div class="col-md-2 col-6">
                        <a href="#questionsTable" class="stats-box" data-filter="all" onclick="filterQuestions('all')">
                            <h5><i class="bi bi-question-circle"></i> Total Questions</h5>
                            <p class="total-questions"><?php echo $total_questions; ?></p>
                        </a>
                    </div>
                    <div class="col-md-2 col-6">
                        <a href="#questionsTable" class="stats-box" data-filter="assigned" onclick="filterQuestions('assigned')">
                            <h5><i class="bi bi-link-45deg"></i> Assigned Questions</h5>
                            <p class="assigned-questions"><?php echo $assigned_questions; ?></p>
                        </a>
                    </div>
                    <div class="col-md-2 col-6">
                        <a href="#questionsTable" class="stats-box" data-filter="new" onclick="filterQuestions('new')">
                            <h5><i class="bi bi-stars"></i> New Questions</h5>
                            <p class="new-questions"><?php echo $new_questions; ?></p>
                        </a>
                    </div>
                </div>
            </div>

            <div class="col-12 mb-4">
                <div class="card">
                    <div class="card-header"><i class="bi bi-question-circle"></i> Your Questions</div>
                    <div class="card-body">
                        <form method="POST" action="assign_questions.php">
                            <?php csrf_field(); ?>
                            <div class="mb-3">
                                <?php if ($draft_exams > 0): ?>
                                    <select name="exam_id" class="form-select d-inline-block w-auto me-2" required>
                                        <option value="">Select Draft Exam</option>
                                        <?php foreach ($draft_exams_array as $draft_exam): ?>
                                            <option value="<?php echo $draft_exam['id']; ?>">
                                                <?php echo htmlspecialchars($draft_exam['title']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-success btn-custom" id="assignButton" disabled>
                                        <i class="bi bi-check-circle"></i> Assign Selected to Exam
                                    </button>
                                <?php else: ?>
                                    <p class="text-muted">No draft exams available to assign questions.</p>
                                <?php endif; ?>
                            </div>
                            <table class="table table-hover" id="questionsTable">
                                <thead>
                                    <tr>
                                        <th><input type="checkbox" id="select-all" onclick="toggleSelectAll()"></th>
                                        <th>#</th>
                                        <th>Topic</th>
                                        <th>Question Text</th>
                                        <th>Exam</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($total_questions === 0): ?>
                                        <tr><td colspan="6" class="text-center text-muted py-4"><i class="bi bi-inbox d-block mb-2" style="font-size: 1.6rem;"></i>No questions yet. Use <a href="generate_questions.php">Add/Generate Questions</a> to create your first one.</td></tr>
                                    <?php endif; ?>
                                    <?php
                                    $question_index = 1;
                                    $questions_result->data_seek(0);
                                    while ($row = $questions_result->fetch_assoc()):
                                        $display_style = ($question_index > 10) ? 'style="display: none;"' : '';
                                        $is_assigned = $row['exam_id'] ? true : false;
                                    ?>
                                        <tr class="question-row" data-assigned="<?php echo $is_assigned ? 'yes' : 'no'; ?>" <?php echo $display_style; ?>>
                                            <td>
                                                <input type="checkbox" name="question_ids[]" value="<?php echo $row['id']; ?>" class="question-checkbox">
                                            </td>
                                            <td><?php echo $question_index++; ?></td>
                                            <td><?php echo htmlspecialchars($row['topic']); ?></td>
                                            <td><?php echo htmlspecialchars($row['question_text']); ?></td>
                                            <td>
                                                <?php
                                                if ($is_assigned) {
                                                    echo "Assigned to " . htmlspecialchars($row['exam_title']);
                                                } else {
                                                    echo 'Not Assigned';
                                                }
                                                ?>
                                            </td>
                                            <td>
                                                <a href="edit_question.php?id=<?php echo $row['id']; ?>" class="btn btn-sm btn-warning"><i class="bi bi-pencil"></i> Edit</a>
                                                <a href="delete_question.php?id=<?php echo $row['id']; ?>&csrf_token=<?php echo urlencode(csrf_token()); ?>" class="btn btn-sm btn-danger" onclick="return confirm('Are you sure?');"><i class="bi bi-trash"></i> Delete</a>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                            <?php if ($total_questions > 10): ?>
                                <button type="button" class="btn btn-info btn-custom mt-3" id="showMoreQuestions">Show More</button>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-12">
                <div class="card">
                    <div class="card-header"><i class="bi bi-journal-text"></i> Your Exams</div>
                    <div class="card-body">
                        <table class="table table-hover" id="examsTable">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Title</th>
                                    <th>Status</th>
                                    <th>Start At</th>
                                    <th>Deadline</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($total_exams === 0): ?>
                                    <tr><td colspan="6" class="text-center text-muted py-4"><i class="bi bi-inbox d-block mb-2" style="font-size: 1.6rem;"></i>No exams yet. Use <a href="create_exam.php">Create Exam</a> to set up your first exam.</td></tr>
                                <?php endif; ?>
                                <?php
                                $exam_index = 1;
                                $ist_timezone = new DateTimeZone('Asia/Kolkata');
                                $exams_result->data_seek(0);
                                while ($exam = $exams_result->fetch_assoc()):
                                    $deadline = $exam['deadline'] ? (new DateTime($exam['deadline'], new DateTimeZone('UTC')))->setTimezone($ist_timezone)->format('F j, Y g:i A') : 'No Deadline';
                                    $start_at = $exam['start_at'] ? (new DateTime($exam['start_at'], new DateTimeZone('UTC')))->setTimezone($ist_timezone)->format('F j, Y g:i A') : 'Immediate';
                                    $status_class = ($exam['status'] === 'draft') ? 'status-draft' : (($exam['status'] === 'republished') ? 'status-republished' : 'status-published');
                                    $display_style = ($exam_index > 10) ? 'style="display: none;"' : '';
                                    $is_draft = ($exam['status'] === 'draft');
                                    $is_published = ($exam['status'] === 'published' || $exam['status'] === 'republished');

                                    $exam_details = [];
                                    if ($is_published) {
                                        $q_stmt = $conn->prepare("
                                            SELECT q.id, q.question_text
                                            FROM questions q
                                            WHERE q.exam_id = ? OR q.id IN (SELECT question_id FROM exam_questions WHERE exam_id = ?)
                                        ");
                                        $q_stmt->bind_param('ii', $exam['id'], $exam['id']);
                                        $q_stmt->execute();
                                        $q_result = $q_stmt->get_result();
                                        $exam_details['question_count'] = $q_result->num_rows;
                                        $exam_details['questions'] = [];
                                        while ($q = $q_result->fetch_assoc()) {
                                            $exam_details['questions'][] = $q['question_text'];
                                        }
                                        $q_stmt->close();

                                        $avg_stmt = $conn->prepare("
                                            SELECT AVG(score) as avg_score
                                            FROM (
                                                SELECT es.id,
                                                       (SUM(CASE WHEN qo.is_correct = 1 THEN 1 ELSE 0 END) / COUNT(q.id)) * 100 as score
                                                FROM exam_submissions es
                                                JOIN student_answers sa ON es.id = sa.submission_id
                                                JOIN questions q ON sa.question_id = q.id
                                                JOIN question_options qo ON sa.selected_option_id = qo.id
                                                WHERE es.exam_id = ?
                                                GROUP BY es.id
                                            ) as scores
                                        ");
                                        $avg_stmt->bind_param('i', $exam['id']);
                                        $avg_stmt->execute();
                                        $avg_result = $avg_stmt->get_result()->fetch_assoc();
                                        $exam_details['avg_score'] = $avg_result['avg_score'] ? round($avg_result['avg_score'], 2) : 'N/A';
                                        $avg_stmt->close();
                                    }
                                ?>
                                    <tr class="exam-row" data-status="<?php echo $exam['status']; ?>" <?php echo $display_style; ?>>
                                        <td><?php echo $exam_index++; ?></td>
                                        <td>
                                            <?php if ($is_published): ?>
                                                <a href="#" class="exam-link" onclick="toggleExamDetails('exam-details-<?php echo $exam['id']; ?>'); return false;"><?php echo htmlspecialchars($exam['title']); ?></a>
                                            <?php else: ?>
                                                <?php echo htmlspecialchars($exam['title']); ?>
                                            <?php endif; ?>
                                        </td>
                                        <td class="<?php echo $status_class; ?>"><?php echo htmlspecialchars($exam['status']); ?></td>
                                        <td><?php echo $start_at; ?></td>
                                        <td><?php echo $deadline; ?></td>
                                        <td>
                                            <?php if ($is_draft): ?>
                                                <a href="manage_exam.php?id=<?php echo $exam['id']; ?>" class="btn btn-sm btn-info"><i class="bi bi-gear"></i> Manage</a>
                                                <a href="delete_exam.php?id=<?php echo $exam['id']; ?>&csrf_token=<?php echo urlencode(csrf_token()); ?>" class="btn btn-sm btn-danger" onclick="return confirm('Are you sure you want to delete this exam?');"><i class="bi bi-trash"></i> Delete</a>
                                                <?php
                                                $history_stmt = $conn->prepare("SELECT COUNT(*) FROM exams WHERE id = ? AND teacher_id = ? AND status IN ('published', 'republished')");
                                                $history_stmt->bind_param('ii', $exam['id'], $teacher_id);
                                                $history_stmt->execute();
                                                $history_stmt->bind_result($has_history);
                                                $history_stmt->fetch();
                                                $history_stmt->close();
                                                ?>
                                                <?php if ($has_history): ?>
                                                    <a href="publish_exam.php?id=<?php echo $exam['id']; ?>&action=republish&csrf_token=<?php echo urlencode(csrf_token()); ?>" class="btn btn-sm btn-republish"><i class="bi bi-upload"></i> Republish</a>
                                                <?php else: ?>
                                                    <a href="publish_exam.php?id=<?php echo $exam['id']; ?>&action=publish&csrf_token=<?php echo urlencode(csrf_token()); ?>" class="btn btn-sm btn-success"><i class="bi bi-upload"></i> Publish</a>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php if ($is_published): ?>
                                        <tr id="exam-details-<?php echo $exam['id']; ?>" class="exam-details-row" style="display: none;">
                                            <td colspan="6">
                                                <div class="exam-details-content">
                                                    <div class="details-header">
                                                        <h5><i class="bi bi-info-circle"></i> Exam Details: <?php echo htmlspecialchars($exam['title']); ?></h5>
                                                    </div>
                                                    <div class="details-body">
                                                        <div class="detail-item">
                                                            <span class="detail-label"><i class="bi bi-flag"></i> Status:</span>
                                                            <span class="<?php echo $exam['status'] === 'published' ? 'status-published' : 'status-republished'; ?>">
                                                                <?php echo htmlspecialchars($exam['status']); ?>
                                                            </span>
                                                        </div>
                                                        <div class="detail-item">
                                                            <span class="detail-label"><i class="bi bi-clock"></i> Start Time:</span>
                                                            <span><?php echo htmlspecialchars($start_at); ?></span>
                                                        </div>
                                                        <div class="detail-item">
                                                            <span class="detail-label"><i class="bi bi-hourglass-split"></i> Deadline:</span>
                                                            <span><?php echo htmlspecialchars($deadline); ?></span>
                                                        </div>
                                                        <div class="detail-item">
                                                            <span class="detail-label"><i class="bi bi-question-circle"></i> Number of Questions:</span>
                                                            <span><?php echo $exam_details['question_count']; ?></span>
                                                        </div>
                                                        <div class="detail-item">
                                                            <span class="detail-label"><i class="bi bi-list-ul"></i> Assigned Questions:</span>
                                                            <ul class="question-list">
                                                                <?php foreach ($exam_details['questions'] as $index => $question): ?>
                                                                    <li><?php echo ($index + 1) . ". " . htmlspecialchars($question); ?></li>
                                                                <?php endforeach; ?>
                                                            </ul>
                                                        </div>
                                                        <div class="detail-item">
                                                            <span class="detail-label"><i class="bi bi-graph-up"></i> Average Class Result:</span>
                                                            <span><?php echo $exam_details['avg_score'] === 'N/A' ? 'N/A' : $exam_details['avg_score'] . '%'; ?></span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                        <?php if ($total_exams > 10): ?>
                            <button type="button" class="btn btn-info btn-custom mt-3" id="showMoreExams">Show More</button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="scroll-buttons">
            <button class="btn btn-primary scroll-btn" id="goUpBtn"><i class="bi bi-arrow-up"></i></button>
            <button class="btn btn-primary scroll-btn" id="goDownBtn"><i class="bi bi-arrow-down"></i></button>
        </div>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/sidebar.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/notifications.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // Flash-message auto-dismiss/toast styling is now handled uniformly
        // by assets/js/alerts.js (loaded above) instead of a one-off inline
        // timer here.

        function toggleSelectAll() {
            const selectAll = document.getElementById('select-all');
            const checkboxes = document.querySelectorAll('.question-row:not([style="display: none;"]) .question-checkbox');
            checkboxes.forEach(checkbox => {
                checkbox.checked = selectAll.checked;
            });
            updateAssignButton();
        }

        function updateAssignButton() {
            const assignButton = document.getElementById('assignButton');
            if (assignButton) {
                const checkedCheckboxes = document.querySelectorAll('.question-checkbox:checked').length;
                assignButton.disabled = checkedCheckboxes === 0;
            }
        }

        function filterExams(filter) {
            const rows = document.querySelectorAll('.exam-row');
            rows.forEach(row => {
                const status = row.getAttribute('data-status');
                if (filter === 'all' ||
                    (filter === 'draft' && status === 'draft') ||
                    (filter === 'published' && (status === 'published' || status === 'republished'))) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
            document.getElementById('showMoreExams').style.display = 'none';
        }

        function filterQuestions(filter) {
            const rows = document.querySelectorAll('.question-row');
            rows.forEach(row => {
                const assigned = row.getAttribute('data-assigned');
                if (filter === 'all' ||
                    (filter === 'assigned' && assigned === 'yes') ||
                    (filter === 'new' && assigned === 'no')) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
            document.getElementById('showMoreQuestions').style.display = 'none';
            updateAssignButton();
        }

        const showMoreQuestionsBtn = document.getElementById('showMoreQuestions');
        if (showMoreQuestionsBtn) {
            showMoreQuestionsBtn.addEventListener('click', function() {
                const hiddenRows = document.querySelectorAll('.question-row[style="display: none;"]');
                let shownCount = 0;
                hiddenRows.forEach(row => {
                    if (shownCount < 10) {
                        row.style.display = '';
                        shownCount++;
                    }
                });
                if (document.querySelectorAll('.question-row[style="display: none;"]').length === 0) {
                    showMoreQuestionsBtn.style.display = 'none';
                }
                document.getElementById('select-all').checked = false;
                updateAssignButton();
            });
        }

        const showMoreExamsBtn = document.getElementById('showMoreExams');
        if (showMoreExamsBtn) {
            showMoreExamsBtn.addEventListener('click', function() {
                const hiddenRows = document.querySelectorAll('.exam-row[style="display: none;"]');
                let shownCount = 0;
                hiddenRows.forEach(row => {
                    if (shownCount < 10) {
                        row.style.display = '';
                        shownCount++;
                    }
                });
                if (document.querySelectorAll('.exam-row[style="display: none;"]').length === 0) {
                    showMoreExamsBtn.style.display = 'none';
                }
            });
        }

        const goUpBtn = document.getElementById('goUpBtn');
        const goDownBtn = document.getElementById('goDownBtn');
        goUpBtn.addEventListener('click', function() {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
        goDownBtn.addEventListener('click', function() {
            window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' });
        });

        const checkboxes = document.querySelectorAll('.question-checkbox');
        checkboxes.forEach(checkbox => {
            checkbox.addEventListener('change', updateAssignButton);
        });

        updateAssignButton();

        window.toggleExamDetails = function(id) {
            const detailsRow = document.getElementById(id);
            const allDetailsRows = document.querySelectorAll('.exam-details-row');
            allDetailsRows.forEach(row => {
                if (row.id !== id && row.style.display !== 'none') {
                    row.style.display = 'none';
                }
            });
            detailsRow.style.display = detailsRow.style.display === 'none' ? '' : 'none';
        };
    });
    </script>
</body>
</html>

<?php
$questions_stmt->close();
$exams_stmt->close();
$conn->close();
?>
