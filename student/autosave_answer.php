<?php
/**
 * AJAX endpoint: upsert a single answer against an in-progress submission.
 *
 * Called from take_exam.php on every answer change (see the autosaveAnswer()
 * JS helper there). Deliberately minimal: one question's answer per call,
 * upserted via the UNIQUE(submission_id, question_id) key on
 * student_answers so repeated saves of the same question just update the
 * same row instead of accumulating duplicates.
 *
 * Returns a plain HTTP status (200/4xx) rather than a JSON body -- the
 * caller only checks response.ok, so there's nothing meaningful to return
 * beyond success/failure.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_student();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

csrf_verify($_POST['csrf_token'] ?? '');

$conn = db_connect();
$student_id = (int) $_SESSION['user_id'];
$submission_id = filter_input(INPUT_POST, 'submission_id', FILTER_VALIDATE_INT);
$question_id = filter_input(INPUT_POST, 'question_id', FILTER_VALIDATE_INT);
$type = $_POST['type'] ?? '';
$value = $_POST['value'] ?? '';

if (!$submission_id || !$question_id || !in_array($type, ['mcq', 'text'], true)) {
    http_response_code(400);
    exit('Invalid request');
}

// Ownership + state check: only the student who owns this in-progress
// submission may write to it.
$stmt = $conn->prepare("SELECT id FROM exam_submissions WHERE id = ? AND student_id = ? AND status = 'in_progress'");
$stmt->bind_param('ii', $submission_id, $student_id);
$stmt->execute();
$owned = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$owned) {
    http_response_code(403);
    exit('Not allowed');
}

// Confirm the question actually belongs to this submission's exam.
$q_check = $conn->prepare("
    SELECT q.question_type
    FROM questions q
    JOIN exam_submissions es ON es.id = ?
    WHERE q.id = ? AND (q.exam_id = es.exam_id OR q.id IN (SELECT question_id FROM exam_questions WHERE exam_id = es.exam_id))
");
$q_check->bind_param('ii', $submission_id, $question_id);
$q_check->execute();
$question = $q_check->get_result()->fetch_assoc();
$q_check->close();

if (!$question) {
    http_response_code(404);
    exit('Question not found for this exam');
}

if ($type === 'mcq' && question_is_option_based($question['question_type'])) {
    $option_id = filter_var($value, FILTER_VALIDATE_INT);
    if (!$option_id) {
        http_response_code(400);
        exit('Invalid option');
    }
    // Confirm the option belongs to this question (defense in depth).
    $opt_check = $conn->prepare("SELECT id FROM question_options WHERE id = ? AND question_id = ?");
    $opt_check->bind_param('ii', $option_id, $question_id);
    $opt_check->execute();
    if (!$opt_check->get_result()->fetch_assoc()) {
        $opt_check->close();
        http_response_code(400);
        exit('Option does not belong to this question');
    }
    $opt_check->close();

    $stmt = $conn->prepare("
        INSERT INTO student_answers (submission_id, question_id, selected_option_id)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE selected_option_id = VALUES(selected_option_id), answer_text = NULL
    ");
    $stmt->bind_param('iii', $submission_id, $question_id, $option_id);
} elseif ($type === 'text' && !question_is_option_based($question['question_type'])) {
    $text_value = trim((string) $value);
    $stmt = $conn->prepare("
        INSERT INTO student_answers (submission_id, question_id, answer_text)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE answer_text = VALUES(answer_text)
    ");
    $stmt->bind_param('iis', $submission_id, $question_id, $text_value);
} else {
    http_response_code(400);
    exit('Answer type does not match question type');
}

$ok = $stmt->execute();
$stmt->close();
$conn->close();

if ($ok) {
    http_response_code(200);
    echo 'saved';
} else {
    http_response_code(500);
    echo 'save failed';
}
