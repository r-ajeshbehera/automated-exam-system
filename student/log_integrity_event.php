<?php
/**
 * AJAX/beacon endpoint: log a tab-switch/window-blur event during a timed
 * exam (see the visibilitychange listener in take_exam.php, sent via
 * navigator.sendBeacon so it still fires while the tab is being hidden).
 *
 * Intentionally does not block or warn the student -- this is passive
 * logging for the teacher's benefit (view_result_detail.php /
 * grade_submission.php show a count), not an anti-cheat popup.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

require_student();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

csrf_verify($_POST['csrf_token'] ?? '');

$conn = db_connect();
$student_id = (int) $_SESSION['user_id'];
$submission_id = filter_input(INPUT_POST, 'submission_id', FILTER_VALIDATE_INT);
$event = substr(preg_replace('/[^a-z_]/', '', strtolower($_POST['event'] ?? '')), 0, 50);

if ($submission_id && $event !== '') {
    $stmt = $conn->prepare("SELECT id FROM exam_submissions WHERE id = ? AND student_id = ? AND status = 'in_progress'");
    $stmt->bind_param('ii', $submission_id, $student_id);
    $stmt->execute();
    if ($stmt->get_result()->fetch_assoc()) {
        $log_stmt = $conn->prepare("INSERT INTO exam_integrity_events (submission_id, event_type) VALUES (?, ?)");
        $log_stmt->bind_param('is', $submission_id, $event);
        $log_stmt->execute();
        $log_stmt->close();
    }
    $stmt->close();
}

$conn->close();
http_response_code(204);
