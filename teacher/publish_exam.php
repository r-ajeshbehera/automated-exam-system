<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_teacher();
csrf_verify($_GET['csrf_token'] ?? '');

$conn = db_connect();
$teacher_id = $_SESSION['user_id'];
$exam_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
// FILTER_SANITIZE_STRING is deprecated (PHP 8.1+) and gone entirely on
// newer PHP; 'action' is validated against an exact whitelist below anyway,
// so a plain trim() is both simpler and forward-compatible.
$action = trim((string) ($_GET['action'] ?? ''));

if ($exam_id && ($action === 'publish' || $action === 'republish')) {
    // Check current status and start_at
    $stmt = $conn->prepare("SELECT status, start_at, title FROM exams WHERE id = ? AND teacher_id = ?");
    $stmt->bind_param('ii', $exam_id, $teacher_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $exam = $result->fetch_assoc();
    $current_status = $exam['status'] ?? null;
    $start_at = $exam['start_at'] ? new DateTime($exam['start_at'], new DateTimeZone('UTC')) : null;
    $exam_title_for_notice = $exam['title'] ?? '';
    $stmt->close();

    if (!$current_status) {
        header('Location: dashboard.php?error=Exam+not+found');
        $conn->close();
        exit;
    }

    // HOD approval gate (migration_tier8.sql): if this exam's subject
    // belongs to a department with an assigned HOD, publishing here holds
    // it in draft with approval_status='pending' instead of going live,
    // exactly like the same gate in create_exam.php/manage_exam.php.
    // Tolerates an un-migrated database (subject_id column missing).
    $hod_id_for_approval = null;
    if ($action === 'publish' && $current_status === 'draft') {
        try {
            $subject_stmt = $conn->prepare("SELECT subject_id FROM exams WHERE id = ?");
            $subject_stmt->bind_param('i', $exam_id);
            $subject_stmt->execute();
            $exam_subject_id = $subject_stmt->get_result()->fetch_assoc()['subject_id'] ?? null;
            $subject_stmt->close();
            $hod_id_for_approval = get_required_hod_for_subject($conn, $exam_subject_id !== null ? (int) $exam_subject_id : null);
        } catch (mysqli_sql_exception $e) {
            error_log('publish_exam.php: subject_id unavailable (has migration_tier5.sql been run?): ' . $e->getMessage());
        }
    }

    if ($hod_id_for_approval) {
        $approval_stmt = $conn->prepare("UPDATE exams SET approval_status = 'pending', approved_by = NULL, approved_at = NULL, rejection_reason = NULL WHERE id = ? AND teacher_id = ?");
        $approval_stmt->bind_param('ii', $exam_id, $teacher_id);
        $approval_stmt->execute();
        $approval_stmt->close();

        notify_user(
            $conn,
            $hod_id_for_approval,
            'exam_approval_needed',
            'Exam "' . $exam_title_for_notice . '" is awaiting your approval.',
            'hod/approve_exams.php',
            'An exam needs your approval',
            'The exam "' . $exam_title_for_notice . '" needs your approval before it can go live.'
        );

        $teacher_name_stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
        $teacher_name_stmt->bind_param('i', $teacher_id);
        $teacher_name_stmt->execute();
        $teacher_name = $teacher_name_stmt->get_result()->fetch_assoc()['username'] ?? 'Teacher';
        $teacher_name_stmt->close();
        log_audit_action($conn, $teacher_id, $teacher_name, 'submit_exam_for_approval', "Exam id {$exam_id}");

        header('Location: dashboard.php?success=' . urlencode('Exam submitted for HOD approval.'));
        $conn->close();
        exit;
    }

    // Current time in UTC
    $now = new DateTime('now', new DateTimeZone('UTC'));

    // Determine new status and start_at based on action
    if ($action === 'publish' && $current_status === 'draft') {
        $new_status = 'published';
        // Keep existing start_at (set in manage_exam.php) or leave as is if null
        $new_start_at = $start_at ? $start_at->format('Y-m-d H:i:s') : null;
    } elseif ($action === 'republish') {
        $new_status = 'republished';
        // For republish: set start_at to NOW() if null or future, keep if past
        if (!$start_at || $start_at > $now) {
            $new_start_at = $now->format('Y-m-d H:i:s');
        } else {
            $new_start_at = $start_at->format('Y-m-d H:i:s');
        }
    } else {
        header('Location: dashboard.php?error=Invalid+action+for+current+exam+status');
        $conn->close();
        exit;
    }

    // Update exam status, published_at, and start_at
    $update_stmt = $conn->prepare("
        UPDATE exams
        SET status = ?, published_at = NOW(), start_at = ?
        WHERE id = ? AND teacher_id = ?
    ");
    $update_stmt->bind_param('ssii', $new_status, $new_start_at, $exam_id, $teacher_id);
    if ($update_stmt->execute() && $update_stmt->affected_rows > 0) {
        $message = ($new_status === 'published') ? 'Exam+published' : 'Exam+republished';
        header("Location: dashboard.php?success={$message}");

        // Notify students the exam is now available. Only on the first
        // publish (not every republish, which happens as part of normal
        // editing and would otherwise spam the same students repeatedly).
        if ($new_status === 'published') {
            notify_students_exam_published($conn, $exam_id);
        }

        $teacher_name_stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
        $teacher_name_stmt->bind_param('i', $teacher_id);
        $teacher_name_stmt->execute();
        $teacher_name = $teacher_name_stmt->get_result()->fetch_assoc()['username'] ?? 'Teacher';
        $teacher_name_stmt->close();
        log_audit_action($conn, $teacher_id, $teacher_name, $new_status === 'published' ? 'publish_exam' : 'republish_exam', "Exam id {$exam_id}");
    } else {
        header('Location: dashboard.php?error=Failed+to+update+exam+status');
    }
    $update_stmt->close();
} else {
    header('Location: dashboard.php?error=Invalid+exam+ID+or+action');
}

$conn->close();
exit;
