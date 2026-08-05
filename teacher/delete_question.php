<?php
/**
 * Delete a question from the teacher's question bank.
 *
 * IMPORTANT: this is deliberately *not* always a hard DELETE. `questions`
 * has ON DELETE CASCADE relationships to exam_questions.question_id and
 * student_answers.question_id -- a hard delete on a question that's ever
 * been assigned to an exam would silently rip it out of that exam too,
 * including exams students have already taken, destroying their recorded
 * answers/marks along with it.
 *
 * So: a question that is currently assigned to an exam (legacy `exam_id`
 * column), linked via `exam_questions`, or has any submitted student
 * answers, is soft-deleted instead -- `deleted_at` is set so it disappears
 * from "my questions" / "assign more questions" listings, but the row and
 * everything referencing it is left completely untouched. A question
 * that's never been used anywhere is still hard-deleted, since nothing
 * depends on it and there's no reason to keep it around forever.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

require_teacher();
csrf_verify($_GET['csrf_token'] ?? '');

$conn = db_connect();
$teacher_id = $_SESSION['user_id'];
$question_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if ($question_id === false || $question_id <= 0) {
    header('Location: dashboard.php?error=Invalid+question+ID');
    exit;
}

try {
    // Confirm ownership and check whether this question is referenced
    // anywhere that a hard delete would damage.
    $check_stmt = $conn->prepare("
        SELECT
            q.id,
            q.exam_id,
            (SELECT COUNT(*) FROM exam_questions eq WHERE eq.question_id = q.id) AS link_count,
            (SELECT COUNT(*) FROM student_answers sa WHERE sa.question_id = q.id) AS answer_count
        FROM questions q
        WHERE q.id = ? AND q.teacher_id = ?
    ");
    $check_stmt->bind_param('ii', $question_id, $teacher_id);
    $check_stmt->execute();
    $question = $check_stmt->get_result()->fetch_assoc();
    $check_stmt->close();

    if (!$question) {
        header('Location: dashboard.php?error=Question+not+found+or+not+authorized');
        exit;
    }

    $is_referenced = $question['exam_id'] !== null || (int) $question['link_count'] > 0 || (int) $question['answer_count'] > 0;

    if ($is_referenced) {
        $stmt = $conn->prepare("UPDATE questions SET deleted_at = NOW() WHERE id = ? AND teacher_id = ?");
        $stmt->bind_param('ii', $question_id, $teacher_id);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        header('Location: dashboard.php?' . ($affected > 0
            ? 'success=' . urlencode('Question removed from your question bank. It stays attached to the exam(s)/results already using it.')
            : 'error=Question+not+found+or+not+authorized'));
    } else {
        $stmt = $conn->prepare("DELETE FROM questions WHERE id = ? AND teacher_id = ?");
        $stmt->bind_param('ii', $question_id, $teacher_id);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        header('Location: dashboard.php?' . ($affected > 0 ? 'success=Question+deleted' : 'error=Question+not+found+or+not+authorized'));
    }
} catch (mysqli_sql_exception $e) {
    error_log('delete_question.php: ' . $e->getMessage());
    header('Location: dashboard.php?error=Failed+to+delete+question:+Database+error');
} finally {
    $conn->close();
}
exit;
