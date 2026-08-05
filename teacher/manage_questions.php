<?php
/**
 * Deprecated: this file was an older, unlinked duplicate of manage_exam.php
 * (same job -- assign/add questions to a draft exam -- slightly different
 * implementation, never referenced from the dashboard or any other page).
 * Kept as a redirect rather than deleted outright, since my tools here
 * can't delete files and some external link might still point at it.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

require_teacher();

$exam_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
header('Location: ' . SITE_URL . '/teacher/manage_exam.php' . ($exam_id ? '?id=' . $exam_id : ''));
exit;
