<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_teacher();

$conn = db_connect();
$teacher_id = $_SESSION['user_id'];
$error = '';
$success = '';

$available_questions_stmt = $conn->prepare("SELECT id, topic, question_text FROM questions WHERE teacher_id = ? AND exam_id IS NULL");
$available_questions_stmt->bind_param('i', $teacher_id);
$available_questions_stmt->execute();
$available_questions_result = $available_questions_stmt->get_result();

// Classes this teacher is assigned to (see admin/manage_classes.php). An
// exam with no class selected stays visible to every student, same as
// before classes existed.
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

// Tier 9: admin-configured default (admin/system_settings.php), falls back
// to 40 on a database that predates migration_tier9.sql.
$default_pass_percentage = (int) get_setting($conn, 'default_pass_percentage', '40');

// Tier 8 (HOD exam-approval + examiner result-review workflow) probe. If
// these columns don't exist yet (migration_tier8.sql not run), the Subject
// picker and "require examiner review" control are hidden entirely and
// publishing behaves exactly as it did before this feature existed -- same
// defensive pattern as every other optional-tier feature in this app.
$has_approval_workflow = false;
try {
    $conn->query("SELECT subject_id, approval_status, requires_examiner_review FROM exams LIMIT 1");
    $has_approval_workflow = true;
} catch (mysqli_sql_exception $e) {
    error_log('create_exam.php: exam approval-workflow columns unavailable (has migration_tier8.sql been run?): ' . $e->getMessage());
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
        error_log('create_exam.php: subjects unavailable (has migration_tier5.sql been run?): ' . $e->getMessage());
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $title = filter_input(INPUT_POST, 'title', FILTER_SANITIZE_SPECIAL_CHARS);
    $deadline_raw = filter_input(INPUT_POST, 'deadline', FILTER_SANITIZE_SPECIAL_CHARS);
    $start_at_raw = filter_input(INPUT_POST, 'start_at', FILTER_SANITIZE_SPECIAL_CHARS);
    $duration_raw = filter_input(INPUT_POST, 'duration_minutes', FILTER_VALIDATE_INT);
    $duration_minutes = ($duration_raw && $duration_raw > 0) ? $duration_raw : null;
    $pass_percentage_raw = filter_input(INPUT_POST, 'pass_percentage', FILTER_VALIDATE_INT);
    $pass_percentage = ($pass_percentage_raw !== false && $pass_percentage_raw !== null && $pass_percentage_raw >= 0 && $pass_percentage_raw <= 100)
        ? $pass_percentage_raw
        : $default_pass_percentage;
    $class_id_raw = filter_input(INPUT_POST, 'class_id', FILTER_VALIDATE_INT);
    // Only honor a class_id the teacher is actually assigned to -- prevents
    // a crafted POST from scoping an exam to a class this teacher can't see.
    $my_class_ids = array_column($my_classes, 'id');
    $class_id = ($class_id_raw && in_array($class_id_raw, $my_class_ids, true)) ? $class_id_raw : null;
    $publish = isset($_POST['publish']);
    $manual_questions = isset($_POST['questions']) ? $_POST['questions'] : [];
    $assigned_questions = isset($_POST['assigned_questions']) ? $_POST['assigned_questions'] : [];

    $subject_id = null;
    $requires_examiner_review = 0;
    if ($has_approval_workflow) {
        $subject_id_raw = filter_input(INPUT_POST, 'subject_id', FILTER_VALIDATE_INT);
        $subject_ids = array_column($subjects, 'id');
        $subject_id = ($subject_id_raw && in_array($subject_id_raw, $subject_ids, true)) ? $subject_id_raw : null;
        $requires_examiner_review = isset($_POST['requires_examiner_review']) ? 1 : 0;
    }

    $deadline = !empty($deadline_raw) ? $deadline_raw : null;
    $start_at = !empty($start_at_raw) ? $start_at_raw : null;

    // Convert IST to UTC
    $now = new DateTime('now', new DateTimeZone('UTC'));
    $start_at_dt = $start_at ? DateTime::createFromFormat('Y-m-d\TH:i', $start_at, new DateTimeZone('Asia/Kolkata')) : null;
    if ($start_at_dt) {
        $start_at_dt->setTimezone(new DateTimeZone('UTC'));
    }
    $deadline_dt = $deadline ? DateTime::createFromFormat('Y-m-d\TH:i', $deadline, new DateTimeZone('Asia/Kolkata')) : null;
    if ($deadline_dt) {
        $deadline_dt->setTimezone(new DateTimeZone('UTC'));
    }

    if (!$title) {
        $error = 'Please provide an exam title.';
    } elseif ($start_at_dt && $start_at_dt < $now) {
        $error = 'Start time cannot be in the past.';
    } elseif ($deadline_dt && $deadline_dt < $now) {
        $error = 'Deadline cannot be in the past.';
    } elseif ($start_at_dt && $deadline_dt && $start_at_dt >= $deadline_dt) {
        $error = 'Start time must be before the deadline.';
    } else {
        $start_at_db = $start_at_dt ? $start_at_dt->format('Y-m-d H:i:s') : null;
        $deadline_db = $deadline_dt ? $deadline_dt->format('Y-m-d H:i:s') : null;

        // HOD approval gate: if publish was requested and this exam's
        // subject belongs to a department with an assigned HOD, hold it in
        // draft (not actually live) until the HOD approves it on
        // hod/approve_exams.php, instead of publishing immediately.
        $approval_status = 'not_required';
        $hod_id_for_approval = $publish ? get_required_hod_for_subject($conn, $subject_id) : null;
        if ($hod_id_for_approval) {
            $status = 'draft';
            $approval_status = 'pending';
        } else {
            $status = $publish ? 'published' : 'draft';
        }

        $conn->begin_transaction();

        try {
            if ($has_approval_workflow) {
                $stmt = $conn->prepare("INSERT INTO exams (teacher_id, title, status, deadline, start_at, duration_minutes, pass_percentage, class_id, subject_id, approval_status, requires_examiner_review) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param('issssiiiisi', $teacher_id, $title, $status, $deadline_db, $start_at_db, $duration_minutes, $pass_percentage, $class_id, $subject_id, $approval_status, $requires_examiner_review);
            } else {
                $stmt = $conn->prepare("INSERT INTO exams (teacher_id, title, status, deadline, start_at, duration_minutes, pass_percentage, class_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param('issssiii', $teacher_id, $title, $status, $deadline_db, $start_at_db, $duration_minutes, $pass_percentage, $class_id);
            }

            if (!$stmt->execute()) {
                throw new Exception("Failed to create exam: " . $stmt->error);
            }

            $exam_id = $conn->insert_id;
            $stmt->close();

            $questions_stmt = $conn->prepare("INSERT INTO questions (teacher_id, exam_id, topic, question_text, question_type, max_marks) VALUES (?, ?, ?, ?, ?, ?)");
            $update_questions_stmt = $conn->prepare("UPDATE questions SET exam_id = ? WHERE id = ? AND teacher_id = ?");
            $option_stmt = $conn->prepare("INSERT INTO question_options (question_id, option_text, is_correct) VALUES (?, ?, ?)");

            if (!empty($manual_questions)) {
                foreach ($manual_questions as $q) {
                    $topic = filter_var($q['topic'], FILTER_SANITIZE_SPECIAL_CHARS);
                    $question_text = filter_var($q['text'], FILTER_SANITIZE_SPECIAL_CHARS);
                    $question_type = filter_var($q['type'], FILTER_SANITIZE_SPECIAL_CHARS);
                    $max_marks = isset($q['max_marks']) ? filter_var($q['max_marks'], FILTER_VALIDATE_FLOAT) : false;
                    if ($max_marks === false || $max_marks <= 0) {
                        $max_marks = 1.0;
                    }
                    $questions_stmt->bind_param('iisssd', $teacher_id, $exam_id, $topic, $question_text, $question_type, $max_marks);

                    if (!$questions_stmt->execute()) {
                        throw new Exception("Failed to save question: " . $questions_stmt->error);
                    }

                    $question_id = $conn->insert_id;
                    if ($question_type === 'mcq' && isset($q['options'])) {
                        foreach ($q['options'] as $i => $option) {
                            $option_text = filter_var($option['text'], FILTER_SANITIZE_SPECIAL_CHARS);
                            $is_correct = isset($q['correct']) && $q['correct'] == $i ? 1 : 0;
                            $option_stmt->bind_param('isi', $question_id, $option_text, $is_correct);
                            if (!$option_stmt->execute()) {
                                throw new Exception("Failed to save option: " . $option_stmt->error);
                            }
                        }
                    }
                }
            }

            if (!empty($assigned_questions)) {
                foreach ($assigned_questions as $question_id) {
                    $question_id = (int)$question_id;
                    $update_questions_stmt->bind_param('iii', $exam_id, $question_id, $teacher_id);
                    if (!$update_questions_stmt->execute()) {
                        throw new Exception("Failed to assign question ID $question_id: " . $update_questions_stmt->error);
                    }
                }
            }

            $questions_stmt->close();
            $option_stmt->close();
            $update_questions_stmt->close();

            $conn->commit();

            $question_count = count($manual_questions) + count($assigned_questions);
            if ($status === 'published') {
                notify_students_exam_published($conn, $exam_id);
                $success = "Exam '$title' created and published with $question_count question(s)!";
            } elseif ($approval_status === 'pending' && $hod_id_for_approval) {
                notify_user(
                    $conn,
                    $hod_id_for_approval,
                    'exam_approval_needed',
                    'Exam "' . $title . '" is awaiting your approval.',
                    'hod/approve_exams.php',
                    'An exam needs your approval',
                    'The exam "' . $title . '" needs your approval before it can go live.'
                );
                $success = "Exam '$title' created with $question_count question(s) and submitted for HOD approval.";
            } else {
                $success = "Exam '$title' created with $question_count question(s)!";
            }
            header("Location: dashboard.php?success=" . urlencode($success));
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
    <title>AES - Create New Exam </title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <?php $page_header_title = 'Create New Exam'; require __DIR__ . '/../includes/page_header.php'; ?>

    <div class="container page-card">
        <h2>Create New Exam</h2>

        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        <?php if (isset($_GET['success'])): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($_GET['success']); ?></div>
        <?php endif; ?>

        <form method="POST" id="examForm">
            <?php csrf_field(); ?>
            <div class="mb-3">
                <label for="title" class="form-label">Exam Title</label>
                <input type="text" name="title" id="title" class="form-control" required>
            </div>
            <div class="mb-3">
                <label for="start_at" class="form-label">Start Time (IST, Optional)</label>
                <input type="datetime-local" name="start_at" id="start_at" class="form-control">
            </div>
            <div class="mb-3">
                <label for="deadline" class="form-label">Deadline (IST, Optional)</label>
                <input type="datetime-local" name="deadline" id="deadline" class="form-control">
            </div>
            <div class="mb-3">
                <label for="duration_minutes" class="form-label">Exam Duration (minutes, Optional)</label>
                <input type="number" name="duration_minutes" id="duration_minutes" class="form-control" min="1" placeholder="Leave blank for 1 minute per question">
                <small class="form-text text-muted">Controls the countdown timer students see. If left blank, duration defaults to 1 minute per question (the original behavior).</small>
            </div>
            <div class="mb-3">
                <label for="pass_percentage" class="form-label">Pass Percentage</label>
                <input type="number" name="pass_percentage" id="pass_percentage" class="form-control" min="0" max="100" value="<?php echo (int) $default_pass_percentage; ?>">
                <small class="form-text text-muted">Minimum score a student needs to be marked "Pass" on results pages. Defaults to 40%.</small>
            </div>
            <div class="mb-3">
                <label for="class_id" class="form-label">Class</label>
                <select name="class_id" id="class_id" class="form-select">
                    <option value="">All students (no class restriction)</option>
                    <?php foreach ($my_classes as $c): ?>
                        <option value="<?php echo (int) $c['id']; ?>"><?php echo htmlspecialchars($c['name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="form-text text-muted">Restrict this exam to one of your assigned classes, or leave as "All students" to keep the old behavior.</small>
            </div>

            <?php if ($has_approval_workflow): ?>
            <div class="mb-3">
                <label for="subject_id" class="form-label">Subject</label>
                <select name="subject_id" id="subject_id" class="form-select">
                    <option value="">No subject (no HOD approval required)</option>
                    <?php foreach ($subjects as $s): ?>
                        <option value="<?php echo (int) $s['id']; ?>"><?php echo htmlspecialchars($s['department_name'] . ' — ' . $s['name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="form-text text-muted">If this subject's department has an assigned HOD, publishing will submit this exam for their approval instead of going live immediately.</small>
            </div>
            <div class="form-check mb-3">
                <input type="checkbox" name="requires_examiner_review" id="requires_examiner_review" class="form-check-input">
                <label class="form-check-label" for="requires_examiner_review">Require examiner approval before students see their results</label>
                <small class="form-text text-muted d-block">Once every submission is graded, an Examiner must approve it on their review queue before the student can see their score.</small>
            </div>
            <?php endif; ?>

            <div class="assign-section">
                <h4>Available Questions to Assign</h4>
                <?php if ($available_questions_result->num_rows > 0): ?>
                    <?php while ($q = $available_questions_result->fetch_assoc()): ?>
                        <div class="form-check">
                            <input type="checkbox" name="assigned_questions[]" value="<?php echo $q['id']; ?>" class="form-check-input" id="assign_q<?php echo $q['id']; ?>">
                            <label class="form-check-label" for="assign_q<?php echo $q['id']; ?>">
                                <?php echo htmlspecialchars($q['topic']) . ": " . htmlspecialchars($q['question_text']); ?>
                            </label>
                        </div>
                    <?php endwhile; ?>
                <?php else: ?>
                    <p>No available questions to assign.</p>
                <?php endif; ?>
            </div>

            <div id="questionsContainer">
                <h4>Add New Questions</h4>
            </div>
            <button type="button" class="btn btn-outline-primary btn-custom mb-3" onclick="addQuestion()">Add Question</button>

            <div class="form-check mb-3">
                <input type="checkbox" name="publish" id="publish" class="form-check-input">
                <label class="form-check-label" for="publish">Publish Immediately</label>
            </div>
            <button type="submit" class="btn btn-primary btn-custom">Create Exam</button>
        </form>
    </div>

    <footer class="footer">
        <p>© <?php echo date('Y'); ?> AES | All Rights Reserved | Designed by <a href="https://github.com/r-ajeshbehera" target="_blank">Rajesh Behera.</a></p>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        let questionCounter = 0;

        function addQuestion() {
            questionCounter++;
            const container = document.getElementById('questionsContainer');
            const questionBlock = document.createElement('div');
            questionBlock.className = 'question-block';
            questionBlock.innerHTML = `
                <div class="mb-3">
                    <label class="form-label">Topic</label>
                    <input type="text" name="questions[${questionCounter}][topic]" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Question Text</label>
                    <textarea name="questions[${questionCounter}][text]" class="form-control" rows="2" required></textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label">Question Type</label>
                    <select name="questions[${questionCounter}][type]" class="form-select" onchange="toggleOptions(this, ${questionCounter})" required>
                        <option value="text">Text</option>
                        <option value="mcq">Multiple Choice</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Marks</label>
                    <input type="number" name="questions[${questionCounter}][max_marks]" class="form-control" min="0.5" step="0.5" value="1">
                    <small class="form-text text-muted">How many marks this question is worth (used for MCQ auto-scoring and manual text grading).</small>
                </div>
                <div class="options-container" id="options_${questionCounter}" style="display: none;">
                    <div class="option-block">
                        <label class="form-label">Option A</label>
                        <input type="text" name="questions[${questionCounter}][options][0][text]" class="form-control">
                        <div class="form-check">
                            <input type="radio" name="questions[${questionCounter}][correct]" value="0" class="form-check-input">
                            <label class="form-check-label">Correct</label>
                        </div>
                    </div>
                    <div class="option-block">
                        <label class="form-label">Option B</label>
                        <input type="text" name="questions[${questionCounter}][options][1][text]" class="form-control">
                        <div class="form-check">
                            <input type="radio" name="questions[${questionCounter}][correct]" value="1" class="form-check-input">
                            <label class="form-check-label">Correct</label>
                        </div>
                    </div>
                    <div class="option-block">
                        <label class="form-label">Option C</label>
                        <input type="text" name="questions[${questionCounter}][options][2][text]" class="form-control">
                        <div class="form-check">
                            <input type="radio" name="questions[${questionCounter}][correct]" value="2" class="form-check-input">
                            <label class="form-check-label">Correct</label>
                        </div>
                    </div>
                    <div class="option-block">
                        <label class="form-label">Option D</label>
                        <input type="text" name="questions[${questionCounter}][options][3][text]" class="form-control">
                        <div class="form-check">
                            <input type="radio" name="questions[${questionCounter}][correct]" value="3" class="form-check-input">
                            <label class="form-check-label">Correct</label>
                        </div>
                    </div>
                </div>
                <button type="button" class="btn btn-danger btn-sm mt-2" onclick="this.parentElement.remove()">Remove Question</button>
            `;
            container.appendChild(questionBlock);
        }

        function toggleOptions(select, counter) {
            const optionsContainer = document.getElementById(`options_${counter}`);
            const isMCQ = select.value === 'mcq';
            optionsContainer.style.display = isMCQ ? 'block' : 'none';
            const inputs = optionsContainer.querySelectorAll('input[type="text"]');
            inputs.forEach(input => input.required = isMCQ);
            const radios = optionsContainer.querySelectorAll('input[type="radio"]');
            if (isMCQ) {
                radios[0].required = true;
            } else {
                radios.forEach(radio => radio.required = false);
            }
        }
    </script>
</body>
</html>

<?php
$available_questions_stmt->close();
$conn->close();
?>
