<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_teacher();

$conn = db_connect();
$teacher_id = $_SESSION['user_id'];
$exam_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$error = '';
$success = '';

if (!$exam_id) {
    header('Location: dashboard.php?error=Invalid+exam+ID');
    exit;
}

// Fetch exam details
$stmt = $conn->prepare("SELECT title, status, deadline, start_at, created_at, duration_minutes, pass_percentage, class_id FROM exams WHERE id = ? AND teacher_id = ?");
$stmt->bind_param('ii', $exam_id, $teacher_id);
$stmt->execute();
$stmt->bind_result($exam_title, $exam_status, $exam_deadline, $exam_start_at, $exam_created_at, $exam_duration_minutes, $exam_pass_percentage, $exam_class_id);
$stmt->fetch();
$stmt->close();

if (!$exam_title) {
    header('Location: dashboard.php?error=Exam+not+found');
    exit;
}

// Tier 8 (HOD exam-approval + examiner result-review workflow) fields,
// fetched separately so an un-migrated database (migration_tier8.sql not
// run) just doesn't get these controls instead of crashing this page.
$has_approval_workflow = false;
$exam_subject_id = null;
$exam_approval_status = 'not_required';
$exam_rejection_reason = null;
$exam_requires_examiner_review = 0;
try {
    $tier8_stmt = $conn->prepare("SELECT subject_id, approval_status, rejection_reason, requires_examiner_review FROM exams WHERE id = ?");
    $tier8_stmt->bind_param('i', $exam_id);
    $tier8_stmt->execute();
    $tier8_row = $tier8_stmt->get_result()->fetch_assoc();
    $tier8_stmt->close();
    if ($tier8_row) {
        $has_approval_workflow = true;
        $exam_subject_id = $tier8_row['subject_id'] !== null ? (int) $tier8_row['subject_id'] : null;
        $exam_approval_status = $tier8_row['approval_status'];
        $exam_rejection_reason = $tier8_row['rejection_reason'];
        $exam_requires_examiner_review = (int) $tier8_row['requires_examiner_review'];
    }
} catch (mysqli_sql_exception $e) {
    error_log('manage_exam.php: exam approval-workflow columns unavailable (has migration_tier8.sql been run?): ' . $e->getMessage());
}

$subjects = [];
if ($has_approval_workflow) {
    try {
        $subjects_stmt = $conn->prepare("
            SELECT sub.id, sub.name, dep.name AS department_name
            FROM subjects sub
            JOIN departments dep ON dep.id = sub.department_id
            ORDER BY dep.name, sub.name
        ");
        $subjects_stmt->execute();
        $subjects = $subjects_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $subjects_stmt->close();
    } catch (mysqli_sql_exception $e) {
        error_log('manage_exam.php: subjects unavailable (has migration_tier5.sql been run?): ' . $e->getMessage());
    }
}

// Classes this teacher is assigned to (see admin/manage_classes.php).
$my_classes_stmt = $conn->prepare("
    SELECT c.id, c.name FROM classes c
    JOIN class_teachers ct ON ct.class_id = c.id
    WHERE ct.teacher_id = ?
    ORDER BY c.name
");
$my_classes_stmt->bind_param('i', $teacher_id);
$my_classes_stmt->execute();
$my_classes = $my_classes_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$my_classes_stmt->close();

// Determine if the exam is editable (only draft status allows changes)
$is_draft = ($exam_status === 'draft');

// Fetch assigned questions. Deliberately NOT filtered by deleted_at: a
// question soft-deleted from the teacher's question bank (see
// teacher/delete_question.php) must still show up here if it's already
// assigned to this exam -- that's the whole point of soft-deleting instead
// of hard-deleting.
$assigned_stmt = $conn->prepare("
    SELECT q.id, q.topic, q.question_text, q.question_type, q.deleted_at
    FROM questions q
    WHERE q.teacher_id = ? AND (q.exam_id = ? OR q.id IN (
        SELECT question_id FROM exam_questions WHERE exam_id = ?
    ))
    ORDER BY q.id
");
$assigned_stmt->bind_param('iii', $teacher_id, $exam_id, $exam_id);
$assigned_stmt->execute();
$assigned_result = $assigned_stmt->get_result();

// Fetch available questions (only for draft exams)
//
// ANY_VALUE(e.title) below: MySQL 8's default sql_mode=only_full_group_by
// rejects a nonaggregated column from a joined table in the SELECT list
// unless it's provably functionally dependent on the GROUP BY column.
// q.topic/q.question_text are fine (functionally dependent on q.id, the
// question table's own primary key), but e.title comes from `exams` via a
// LEFT JOIN ... OR condition, which MySQL can't prove is single-valued per
// q.id even though in practice it always is (a question is assigned to at
// most one exam at a time). ANY_VALUE() tells MySQL to trust that.
// q.deleted_at IS NULL: a soft-deleted question (see
// teacher/delete_question.php) is hidden from "assign more questions" --
// it's still a real row (kept for whatever exam it was already on), but a
// teacher shouldn't be able to newly assign a question they deleted.
$questions_stmt = $conn->prepare("
    SELECT q.id, q.topic, q.question_text, ANY_VALUE(e.title) AS assigned_exam_title
    FROM questions q
    LEFT JOIN exam_questions eq ON q.id = eq.question_id AND eq.exam_id = ?
    LEFT JOIN exams e ON q.exam_id = e.id OR eq.exam_id = e.id
    WHERE q.teacher_id = ? AND q.deleted_at IS NULL AND (q.exam_id IS NULL OR q.exam_id != ?)
    AND (eq.exam_id IS NULL OR eq.exam_id != ?)
    GROUP BY q.id
    ORDER BY q.id
");
$questions_stmt->bind_param('iiii', $exam_id, $teacher_id, $exam_id, $exam_id);
$questions_stmt->execute();
$questions_result = $questions_stmt->get_result();

// Set timezones
$ist_timezone = new DateTimeZone('Asia/Kolkata');
$now_utc = new DateTime('now', new DateTimeZone('UTC'));
$now_ist = new DateTime('now', $ist_timezone);

// Prepare display values (IST)
$display_start_at = $exam_start_at ? (new DateTime($exam_start_at, new DateTimeZone('UTC')))->setTimezone($ist_timezone)->format('F j, Y, g:i a') : 'Immediate';
$display_deadline = $exam_deadline ? (new DateTime($exam_deadline, new DateTimeZone('UTC')))->setTimezone($ist_timezone)->format('F j, Y, g:i a') : 'Not set';

// Prepare input values (IST)
$input_start_at = $exam_start_at ? (new DateTime($exam_start_at, new DateTimeZone('UTC')))->setTimezone($ist_timezone)->format('Y-m-d\TH:i') : '';
$input_deadline = $exam_deadline ? (new DateTime($exam_deadline, new DateTimeZone('UTC')))->setTimezone($ist_timezone)->format('Y-m-d\TH:i') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['publish']) && $is_draft) {
    csrf_verify($_POST['csrf_token'] ?? '');

    $new_title = trim($_POST['exam_title']);
    $deadline_raw = $_POST['deadline'] ?: null;
    $start_at_raw = $_POST['start_at'] ?: null;
    $duration_raw = filter_input(INPUT_POST, 'duration_minutes', FILTER_VALIDATE_INT);
    $new_duration_minutes = ($duration_raw && $duration_raw > 0) ? $duration_raw : null;
    $pass_percentage_raw = filter_input(INPUT_POST, 'pass_percentage', FILTER_VALIDATE_INT);
    $new_pass_percentage = ($pass_percentage_raw !== false && $pass_percentage_raw !== null && $pass_percentage_raw >= 0 && $pass_percentage_raw <= 100)
        ? $pass_percentage_raw
        : 40;
    $question_ids = $_POST['question_ids'] ?? [];
    $delete_question_ids = $_POST['delete_question_ids'] ?? [];
    $class_id_raw = filter_input(INPUT_POST, 'class_id', FILTER_VALIDATE_INT);
    $my_class_ids = array_column($my_classes, 'id');
    $new_class_id = ($class_id_raw && in_array($class_id_raw, $my_class_ids, true)) ? $class_id_raw : null;

    $new_subject_id = $exam_subject_id;
    $new_requires_examiner_review = $exam_requires_examiner_review;
    if ($has_approval_workflow) {
        $subject_id_raw = filter_input(INPUT_POST, 'subject_id', FILTER_VALIDATE_INT);
        $subject_ids = array_column($subjects, 'id');
        $new_subject_id = ($subject_id_raw && in_array($subject_id_raw, $subject_ids, true)) ? $subject_id_raw : null;
        $new_requires_examiner_review = isset($_POST['requires_examiner_review']) ? 1 : 0;
    }

    // Handle start_at: explicit value if provided, otherwise NULL for immediate publishing
    if ($start_at_raw) {
        $start_at_dt = DateTime::createFromFormat('Y-m-d\TH:i', $start_at_raw, $ist_timezone);
    } else {
        $start_at_dt = null;
    }
    $start_at = $start_at_dt ? $start_at_dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null;

    // Handle deadline
    $deadline_dt = $deadline_raw ? DateTime::createFromFormat('Y-m-d\TH:i', $deadline_raw, $ist_timezone) : ($exam_deadline ? new DateTime($exam_deadline, new DateTimeZone('UTC')) : null);
    $deadline = $deadline_dt ? $deadline_dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null;

    // Validation
    if (empty($new_title)) {
        $error = 'Please provide an exam title.';
    } elseif ($start_at_dt && $start_at_dt < $now_utc) {
        $error = 'Start time cannot be in the past for a new exam.';
    } elseif ($deadline_dt && $deadline_dt < $now_utc) {
        $error = 'Deadline cannot be in the past.';
    } elseif ($start_at_dt && $deadline_dt && $start_at_dt >= $deadline_dt) {
        $error = 'Start time must be before the deadline.';
    } else {
        $conn->begin_transaction();
        try {
            // HOD approval gate: if this exam's subject belongs to a
            // department with an assigned HOD, hold it in draft (not
            // actually live) until the HOD approves it on
            // hod/approve_exams.php, instead of publishing immediately.
            $new_approval_status = 'not_required';
            $hod_id_for_approval = $has_approval_workflow ? get_required_hod_for_subject($conn, $new_subject_id) : null;
            if ($hod_id_for_approval) {
                $new_status = 'draft';
                $new_approval_status = 'pending';
            } else {
                $new_status = 'published';
            }

            if ($has_approval_workflow) {
                $update_exam_stmt = $conn->prepare("
                    UPDATE exams
                    SET title = ?, deadline = ?, start_at = ?, duration_minutes = ?, pass_percentage = ?, class_id = ?, status = ?,
                        subject_id = ?, approval_status = ?, requires_examiner_review = ?, approved_by = NULL, approved_at = NULL, rejection_reason = NULL,
                        published_at = IF(? = 'published', NOW(), published_at)
                    WHERE id = ? AND teacher_id = ?
                ");
                $update_exam_stmt->bind_param(
                    'sssiiisisisii',
                    $new_title, $deadline, $start_at, $new_duration_minutes, $new_pass_percentage, $new_class_id, $new_status,
                    $new_subject_id, $new_approval_status, $new_requires_examiner_review, $new_status,
                    $exam_id, $teacher_id
                );
            } else {
                $update_exam_stmt = $conn->prepare("
                    UPDATE exams
                    SET title = ?, deadline = ?, start_at = ?, duration_minutes = ?, pass_percentage = ?, class_id = ?, status = ?, published_at = NOW()
                    WHERE id = ? AND teacher_id = ?
                ");
                $update_exam_stmt->bind_param('sssiiisii', $new_title, $deadline, $start_at, $new_duration_minutes, $new_pass_percentage, $new_class_id, $new_status, $exam_id, $teacher_id);
            }
            if (!$update_exam_stmt->execute()) {
                throw new Exception("Failed to update exam: " . $update_exam_stmt->error);
            }
            $update_exam_stmt->close();

            // Assign new questions
            if (!empty($question_ids)) {
                $update_stmt = $conn->prepare("UPDATE questions SET exam_id = ? WHERE id = ? AND teacher_id = ?");
                foreach ($question_ids as $qid) {
                    $update_stmt->bind_param('iii', $exam_id, $qid, $teacher_id);
                    if (!$update_stmt->execute()) {
                        throw new Exception("Failed to update question: " . $update_stmt->error);
                    }
                }
                $update_stmt->close();

                $placeholders = implode(',', array_fill(0, count($question_ids), '(?, ?)'));
                $insert_stmt = $conn->prepare("INSERT INTO exam_questions (exam_id, question_id) VALUES $placeholders ON DUPLICATE KEY UPDATE question_id = question_id");
                $params = [];
                foreach ($question_ids as $qid) {
                    $params[] = $exam_id;
                    $params[] = $qid;
                }
                $types = str_repeat('ii', count($question_ids));
                $insert_stmt->bind_param($types, ...$params);
                if (!$insert_stmt->execute()) {
                    throw new Exception("Failed to assign questions: " . $insert_stmt->error);
                }
                $insert_stmt->close();
            }

            // Delete selected questions
            if (!empty($delete_question_ids)) {
                $placeholders = implode(',', array_fill(0, count($delete_question_ids), '?'));
                $delete_stmt = $conn->prepare("UPDATE questions SET exam_id = NULL WHERE id IN ($placeholders) AND exam_id = ? AND teacher_id = ?");
                $params = array_merge($delete_question_ids, [$exam_id, $teacher_id]);
                $types = str_repeat('i', count($delete_question_ids)) . 'ii';
                $delete_stmt->bind_param($types, ...$params);
                if (!$delete_stmt->execute()) {
                    throw new Exception("Failed to delete questions: " . $delete_stmt->error);
                }
                $delete_stmt->close();

                $delete_link_stmt = $conn->prepare("DELETE FROM exam_questions WHERE exam_id = ? AND question_id IN ($placeholders)");
                $params = array_merge([$exam_id], $delete_question_ids);
                $types = 'i' . str_repeat('i', count($delete_question_ids));
                $delete_link_stmt->bind_param($types, ...$params);
                if (!$delete_link_stmt->execute()) {
                    throw new Exception("Failed to remove question links: " . $delete_link_stmt->error);
                }
                $delete_link_stmt->close();
            }

            $conn->commit();
            if ($new_status === 'published') {
                notify_students_exam_published($conn, $exam_id);
                $success = "Exam updated and published successfully!";
            } elseif ($new_approval_status === 'pending' && $hod_id_for_approval) {
                notify_user(
                    $conn,
                    $hod_id_for_approval,
                    'exam_approval_needed',
                    'Exam "' . $new_title . '" is awaiting your approval.',
                    'hod/approve_exams.php',
                    'An exam needs your approval',
                    'The exam "' . $new_title . '" needs your approval before it can go live.'
                );
                $success = "Exam updated and submitted for HOD approval.";
            } else {
                $success = "Exam updated.";
            }
            header("Location: manage_exam.php?id=$exam_id&success=" . urlencode($success));
            exit;
        } catch (Exception $e) {
            $conn->rollback();
            $error = $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Exam - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
    <style>
        .deadline-info, .start-info { font-size: 1.1rem; margin-bottom: 10px; }
        .readonly-note { color: var(--text-muted); font-style: italic; margin-top: 10px; }
    </style>
</head>
<body>
    <?php $page_header_title = 'Manage Exam'; require __DIR__ . '/../includes/page_header.php'; ?>

    <div class="container py-4">
        <form method="POST">
            <?php csrf_field(); ?>
            <div class="card">
                <div class="card-header"><i class="bi bi-info-circle"></i> Exam Information</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="exam_title" class="form-label">Exam Title</label>
                        <input type="text" name="exam_title" id="exam_title" class="form-control"
                               value="<?php echo htmlspecialchars($exam_title); ?>"
                               <?php echo $is_draft ? 'required' : 'readonly'; ?>>
                        <p>Status: <span class="badge <?php echo $exam_status === 'published' ? 'bg-success' : ($exam_status === 'republished' ? 'bg-warning' : 'bg-secondary'); ?>">
                            <?php echo htmlspecialchars($exam_status); ?></span>
                            <?php if ($exam_approval_status === 'pending'): ?>
                                <span class="badge bg-info text-dark"><i class="bi bi-hourglass-split"></i> Awaiting HOD approval</span>
                            <?php elseif ($exam_approval_status === 'rejected'): ?>
                                <span class="badge bg-danger"><i class="bi bi-x-circle"></i> Rejected by HOD</span>
                            <?php endif; ?>
                        </p>
                        <?php if ($exam_approval_status === 'rejected' && $exam_rejection_reason): ?>
                            <div class="alert alert-danger py-2 mb-2"><strong>HOD's reason:</strong> <?php echo htmlspecialchars($exam_rejection_reason); ?> — edit and re-publish to resubmit for approval.</div>
                        <?php endif; ?>
                    </div>
                    <div class="mb-3">
                        <label for="start_at" class="form-label">Set New Start Time (IST)</label>
                        <input type="datetime-local" name="start_at" id="start_at" class="form-control"
                               value="<?php echo $input_start_at; ?>"
                               <?php echo $is_draft ? '' : 'readonly'; ?>>
                        <small class="form-text text-muted">Leave blank for immediate start upon publishing.</small>
                    </div>
                    <div class="mb-3">
                        <label for="deadline" class="form-label">Set New Deadline (IST)</label>
                        <input type="datetime-local" name="deadline" id="deadline" class="form-control"
                               value="<?php echo $input_deadline; ?>"
                               <?php echo $is_draft ? '' : 'readonly'; ?>>
                        <small class="form-text text-muted">Leave blank for no deadline.</small>
                    </div>
                    <div class="mb-3">
                        <label for="duration_minutes" class="form-label">Exam Duration (minutes)</label>
                        <input type="number" name="duration_minutes" id="duration_minutes" class="form-control" min="1"
                               value="<?php echo $exam_duration_minutes ?: ''; ?>"
                               placeholder="Leave blank for 1 minute per question"
                               <?php echo $is_draft ? '' : 'readonly'; ?>>
                        <small class="form-text text-muted">Controls the student-facing countdown timer.</small>
                    </div>
                    <div class="mb-3">
                        <label for="pass_percentage" class="form-label">Pass Percentage</label>
                        <input type="number" name="pass_percentage" id="pass_percentage" class="form-control" min="0" max="100"
                               value="<?php echo (int) $exam_pass_percentage; ?>"
                               <?php echo $is_draft ? '' : 'readonly'; ?>>
                        <small class="form-text text-muted">Minimum score a student needs to be marked "Pass" on results pages.</small>
                    </div>
                    <div class="mb-3">
                        <label for="class_id" class="form-label">Class</label>
                        <?php if ($is_draft): ?>
                            <select name="class_id" id="class_id" class="form-select">
                                <option value="">All students (no class restriction)</option>
                                <?php foreach ($my_classes as $c): ?>
                                    <option value="<?php echo (int) $c['id']; ?>" <?php echo (int) $exam_class_id === (int) $c['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($c['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input type="text" class="form-control" readonly value="<?php
                                $current_class_name = 'All students';
                                foreach ($my_classes as $c) {
                                    if ((int) $c['id'] === (int) $exam_class_id) { $current_class_name = $c['name']; break; }
                                }
                                echo htmlspecialchars($current_class_name);
                            ?>">
                        <?php endif; ?>
                    </div>
                    <?php if ($has_approval_workflow): ?>
                    <div class="mb-3">
                        <label for="subject_id" class="form-label">Subject</label>
                        <?php if ($is_draft): ?>
                            <select name="subject_id" id="subject_id" class="form-select">
                                <option value="">No subject (no HOD approval required)</option>
                                <?php foreach ($subjects as $s): ?>
                                    <option value="<?php echo (int) $s['id']; ?>" <?php echo $exam_subject_id === (int) $s['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($s['department_name'] . ' — ' . $s['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="form-text text-muted">If this subject's department has an assigned HOD, publishing will submit this exam for their approval instead of going live immediately.</small>
                        <?php else:
                            $current_subject_name = 'None';
                            foreach ($subjects as $s) {
                                if ((int) $s['id'] === (int) $exam_subject_id) { $current_subject_name = $s['department_name'] . ' — ' . $s['name']; break; }
                            }
                        ?>
                            <input type="text" class="form-control" readonly value="<?php echo htmlspecialchars($current_subject_name); ?>">
                        <?php endif; ?>
                    </div>
                    <div class="form-check mb-3">
                        <input type="checkbox" name="requires_examiner_review" id="requires_examiner_review" class="form-check-input"
                               <?php echo $exam_requires_examiner_review ? 'checked' : ''; ?>
                               <?php echo $is_draft ? '' : 'disabled'; ?>>
                        <label class="form-check-label" for="requires_examiner_review">Require examiner approval before students see their results</label>
                    </div>
                    <?php endif; ?>
                    <div class="start-info">
                        <strong>Current Start Time:</strong>
                        <?php echo $display_start_at; ?>
                        <?php if ($exam_start_at && strtotime($exam_start_at) > time()): ?>
                            <span class="badge bg-warning text-dark">Scheduled</span>
                        <?php elseif ($exam_start_at && strtotime($exam_start_at) <= time()): ?>
                            <span class="badge bg-success">Started</span>
                        <?php endif; ?>
                    </div>
                    <div class="deadline-info">
                        <strong>Current Deadline:</strong>
                        <?php echo $display_deadline; ?>
                        <?php if ($exam_deadline && strtotime($exam_deadline) < time()): ?>
                            <span class="badge bg-danger">Expired</span>
                        <?php elseif ($exam_deadline): ?>
                            <span class="badge bg-warning text-dark">Active</span>
                        <?php endif; ?>
                    </div>
                    <?php if (!$is_draft): ?>
                        <p class="readonly-note">This exam is published and cannot be modified.</p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($error): ?>
                <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>
            <?php if ($success || isset($_GET['success'])): ?>
                <div class="alert alert-success" id="alertMessage"><?php echo $success ?: htmlspecialchars($_GET['success']); ?></div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header"><i class="bi bi-list-check"></i> Assigned Questions</div>
                <div class="card-body">
                    <table class="table table-bordered">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>ID</th>
                                <th>Topic</th>
                                <th>Question Text</th>
                                <th>Type</th>
                                <?php if ($is_draft): ?>
                                    <th>Action</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($assigned_result->num_rows === 0): ?>
                                <tr><td colspan="<?php echo $is_draft ? 6 : 5; ?>" class="text-center">No questions assigned yet.</td></tr>
                            <?php else: ?>
                                <?php $question_number = 1; ?>
                                <?php while ($row = $assigned_result->fetch_assoc()): ?>
                                    <tr>
                                        <td><?php echo $question_number++; ?></td>
                                        <td><?php echo $row['id']; ?></td>
                                        <td><?php echo htmlspecialchars($row['topic']); ?></td>
                                        <td>
                                            <?php echo htmlspecialchars($row['question_text']); ?>
                                            <?php if (!empty($row['deleted_at'])): ?>
                                                <br><span class="badge bg-secondary" title="Removed from your question bank, but kept here since this exam already uses it">Removed from bank</span>
                                            <?php endif; ?>
                                            <?php if (question_is_option_based($row['question_type'])): ?>
                                                <?php
                                                $option_stmt = $conn->prepare("SELECT option_text, is_correct FROM question_options WHERE question_id = ?");
                                                $option_stmt->bind_param('i', $row['id']);
                                                $option_stmt->execute();
                                                $options_result = $option_stmt->get_result();
                                                while ($opt = $options_result->fetch_assoc()) {
                                                    echo "<br>- " . htmlspecialchars($opt['option_text']) . ($opt['is_correct'] ? " <span class='text-success'>(Correct)</span>" : "");
                                                }
                                                $option_stmt->close();
                                                ?>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($row['question_type']); ?></td>
                                        <?php if ($is_draft): ?>
                                            <td>
                                                <input type="checkbox" name="delete_question_ids[]" value="<?php echo $row['id']; ?>" class="form-check-input">
                                                <label class="form-check-label">Delete</label>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endwhile; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php if ($is_draft): ?>
                <div class="card">
                    <div class="card-header"><i class="bi bi-plus-circle"></i> Assign More Questions</div>
                    <div class="card-body">
                        <?php if ($questions_result->num_rows === 0): ?>
                            <p>No available questions to assign. Add more in <a href="generate_questions.php" class="btn btn-info btn-sm">Generate Questions</a>.</p>
                        <?php else: ?>
                            <table class="table table-bordered">
                                <thead>
                                    <tr>
                                        <th>Select</th>
                                        <th>ID</th>
                                        <th>Topic</th>
                                        <th>Question Text</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php while ($row = $questions_result->fetch_assoc()): ?>
                                        <tr>
                                            <td><input type="checkbox" name="question_ids[]" value="<?php echo $row['id']; ?>"></td>
                                            <td><?php echo $row['id']; ?></td>
                                            <td><?php echo htmlspecialchars($row['topic']); ?></td>
                                            <td><?php echo htmlspecialchars($row['question_text']); ?></td>
                                            <td>
                                                <?php if ($row['assigned_exam_title']): ?>
                                                    <span class="assigned-note">Assigned to <?php echo htmlspecialchars($row['assigned_exam_title']); ?></span>
                                                <?php else: ?>
                                                    Available
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($is_draft): ?>
                <button type="submit" name="publish" class="btn btn-publish btn-custom mt-3">Publish Exam</button>
            <?php endif; ?>
            <a href="dashboard.php" class="btn btn-secondary btn-custom mt-3"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
        </form>
    </div>

    <footer>
        <p>© <?php echo date('Y'); ?> AES | All Rights Reserved | Designed by <a href="https://github.com/r-ajeshbehera" target="_blank">Rajesh Behera.</a></p>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
</body>
</html>

<?php
$questions_stmt->close();
$assigned_stmt->close();
$conn->close();
?>
