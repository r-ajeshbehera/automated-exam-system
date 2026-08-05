<?php
/**
 * Teacher: CSV export of one exam's results.
 *
 * ROADMAP.md Tier 1 "Exports" called for this alongside PDF report cards
 * -- report cards are one student at a time; this is the "whole class at
 * once, for my own records / to import into a spreadsheet" counterpart.
 * Reuses compute_exam_score() so the numbers always match what
 * view_results.php shows on-screen.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_teacher();

$conn = db_connect();
$teacher_id = (int) $_SESSION['user_id'];
$exam_id = filter_input(INPUT_GET, 'exam_id', FILTER_VALIDATE_INT);

if (!$exam_id) {
    header('Location: view_results.php?error=' . urlencode('Invalid exam.'));
    exit;
}

$exam_stmt = $conn->prepare("SELECT title, pass_percentage FROM exams WHERE id = ? AND teacher_id = ?");
$exam_stmt->bind_param('ii', $exam_id, $teacher_id);
$exam_stmt->execute();
$exam = $exam_stmt->get_result()->fetch_assoc();
$exam_stmt->close();

if (!$exam) {
    $conn->close();
    header('Location: view_results.php?error=' . urlencode('Exam not found.'));
    exit;
}

$submissions_stmt = $conn->prepare("
    SELECT es.id, u.username, u.email, es.submitted_at
    FROM exam_submissions es
    JOIN users u ON es.student_id = u.id
    WHERE es.exam_id = ? AND es.status IN ('submitted', 'graded')
    ORDER BY u.username ASC
");
$submissions_stmt->bind_param('i', $exam_id);
$submissions_stmt->execute();
$rows = $submissions_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$submissions_stmt->close();

// Build the CSV body before sending any headers, so a mid-generation error
// doesn't leave a half-written file with a 200 status.
$csv_rows = [['Student', 'Email', 'Submitted At', 'Marks Earned', 'Marks Total', 'Percentage', 'Grade', 'Result']];
foreach ($rows as $row) {
    $score = compute_exam_score($conn, $exam_id, (int) $row['id']);
    $pass = exam_pass_status($score['percent'], (float) $exam['pass_percentage']);
    $csv_rows[] = [
        $row['username'],
        $row['email'] ?? '',
        $row['submitted_at'],
        number_format($score['earned'], 2),
        number_format($score['total'], 2),
        $score['fully_graded'] ? number_format($score['percent'], 2) . '%' : 'Pending grading',
        $score['fully_graded'] ? exam_grade_letter($score['percent']) : '',
        $score['fully_graded'] ? $pass['label'] : '',
    ];
}
$conn->close();

$filename = 'results_' . preg_replace('/[^a-zA-Z0-9_-]+/', '_', $exam['title']) . '.csv';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
// UTF-8 BOM so Excel (which otherwise guesses the wrong encoding) opens
// this correctly instead of mangling names with accented characters.
fwrite($out, "\xEF\xBB\xBF");
foreach ($csv_rows as $csv_row) {
    fputcsv($out, $csv_row);
}
fclose($out);
exit;
