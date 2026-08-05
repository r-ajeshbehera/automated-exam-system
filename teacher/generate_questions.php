<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_teacher();

$conn = db_connect();

// Fetch user's profile photo (still needed for session validation, though not displayed)
$user_stmt = $conn->prepare("SELECT profile_photo FROM users WHERE id = ?");
$user_stmt->bind_param('i', $_SESSION['user_id']);
$user_stmt->execute();
$user_result = $user_stmt->get_result()->fetch_assoc();
$profile_photo = $user_result['profile_photo'] ?: 'https://via.placeholder.com/40';
$user_stmt->close();

$error = '';
$success = '';
$questions = '';
$generated_questions = [];

date_default_timezone_set('UTC'); // Ensure consistent timezone

// Clear generated questions if coming from dashboard or revisiting the page without a POST action
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || isset($_GET['from_dashboard'])) {
    unset($_SESSION['generated_questions']);
    unset($_SESSION['topic']);
    unset($_SESSION['question_type']);
    unset($_SESSION['manual_question']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    if (isset($_POST['manual_add'])) {
        $topic = filter_input(INPUT_POST, 'topic', FILTER_SANITIZE_SPECIAL_CHARS);
        $question_text = filter_input(INPUT_POST, 'question_text', FILTER_SANITIZE_SPECIAL_CHARS);
        $question_type = filter_input(INPUT_POST, 'question_type', FILTER_SANITIZE_SPECIAL_CHARS);
        $teacher_id = $_SESSION['user_id'];
        $difficulty = in_array($_POST['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $_POST['difficulty'] : 'medium';
        $negative_marks = filter_input(INPUT_POST, 'negative_marks', FILTER_VALIDATE_FLOAT);
        if ($negative_marks === false || $negative_marks === null || $negative_marks < 0) {
            $negative_marks = 0.0;
        }
        $explanation = trim($_POST['explanation'] ?? '') ?: null;

        if (!$topic || !$question_text) {
            $error = 'Please provide topic and question text.';
        } else {
            $manual_question = [
                'text' => $question_text,
                'type' => $question_type,
                'topic' => $topic,
                'difficulty' => $difficulty,
                'negative_marks' => $negative_marks,
                'explanation' => $explanation,
            ];
            if ($question_type === 'mcq') {
                $options = [
                    filter_input(INPUT_POST, 'option1', FILTER_SANITIZE_SPECIAL_CHARS),
                    filter_input(INPUT_POST, 'option2', FILTER_SANITIZE_SPECIAL_CHARS),
                    filter_input(INPUT_POST, 'option3', FILTER_SANITIZE_SPECIAL_CHARS),
                    filter_input(INPUT_POST, 'option4', FILTER_SANITIZE_SPECIAL_CHARS),
                ];
                $correct_option = filter_input(INPUT_POST, 'correct_option', FILTER_VALIDATE_INT);
                if (count(array_filter($options)) < 4 || $correct_option === false || $correct_option < 1 || $correct_option > 4) {
                    $error = "Please provide 4 valid options and select a correct one.";
                } else {
                    $manual_question['options'] = $options;
                    $manual_question['correct_option'] = $correct_option;
                    $_SESSION['manual_question'] = $manual_question;
                    $success = "Question ready for assignment. Choose an option below.";
                }
            } elseif ($question_type === 'true_false') {
                // A true_false question is just an MCQ with exactly two
                // fixed options under the hood -- see
                // includes/functions.php's question_is_option_based() and
                // the save_questions handler below, which inserts these
                // exactly like an MCQ's options.
                $correct_tf = (($_POST['correct_true_false'] ?? '') === 'true') ? 1 : 2;
                $manual_question['options'] = ['True', 'False'];
                $manual_question['correct_option'] = $correct_tf;
                $_SESSION['manual_question'] = $manual_question;
                $success = "Question ready for assignment. Choose an option below.";
            } else {
                $_SESSION['manual_question'] = $manual_question;
                $success = "Question ready for assignment. Choose an option below.";
            }
        }
    } elseif (isset($_POST['generate']) || isset($_POST['refresh'])) {
        $topic = filter_input(INPUT_POST, 'topic', FILTER_SANITIZE_SPECIAL_CHARS);
        $num_questions = filter_input(INPUT_POST, 'num_questions', FILTER_VALIDATE_INT);
        $question_type = filter_input(INPUT_POST, 'question_type', FILTER_SANITIZE_SPECIAL_CHARS);

        if (!$topic || !$num_questions || !$question_type || $num_questions <= 0) {
            $error = 'Please provide a valid topic, number of questions, and question type.';
        } else {
            $templates_file = __DIR__ . '/question_templates.json';
            if (!file_exists($templates_file)) {
                $error = "Question templates file not found. Run 'php generate_large_dataset.php' from the project root once to create it.";
            } else {
                $templates_data = json_decode(file_get_contents($templates_file), true);
                $templates = $templates_data['templates'][$question_type] ?? [];
                $template_count = count($templates);

                if ($template_count === 0) {
                    $error = "No templates available for $question_type.";
                } elseif ($num_questions > $template_count) {
                    $error = "Requested $num_questions questions, but only $template_count templates available. Generating maximum possible.";
                    $num_questions = $template_count;
                }

                $questions = "Generated questions for topic: <strong>$topic</strong><br>";
                $generated_questions = [];

                $selected_indices = array_rand($templates, $num_questions);
                if (!is_array($selected_indices)) {
                    $selected_indices = [$selected_indices];
                }

                foreach ($selected_indices as $i) {
                    $template = $templates[$i];
                    $question_text = str_replace('{topic}', $topic, $template['question']);

                    if ($question_type === 'mcq') {
                        $options = $template['options'];
                        $correct_option = $template['correct'] + 1;

                        $questions .= "Q" . (count($generated_questions) + 1) . ": $question_text<br>";
                        foreach ($options as $j => $opt) {
                            $questions .= chr(65 + $j) . ": $opt" . ($j + 1 === $correct_option ? " (Correct)" : "") . "<br>";
                        }
                        $questions .= "<br>";

                        $generated_questions[] = [
                            'text' => $question_text,
                            'options' => $options,
                            'correct_option' => $correct_option
                        ];
                    } else {
                        $questions .= "Q" . (count($generated_questions) + 1) . ": $question_text<br><br>";
                        $generated_questions[] = [
                            'text' => $question_text
                        ];
                    }
                }

                $_SESSION['generated_questions'] = $generated_questions;
                $_SESSION['topic'] = $topic;
                $_SESSION['question_type'] = $question_type;
            }
        }
    } elseif (isset($_POST['save_questions'])) {
        $teacher_id = $_SESSION['user_id'];
        $selected_questions = $_POST['selected_questions'] ?? [];
        $exam_action = $_POST['exam_action'] ?? 'none';

        if (!isset($_SESSION['generated_questions']) && !isset($_SESSION['manual_question'])) {
            $error = 'No questions to save. Generate or add a question first.';
        } else {
            $conn->begin_transaction();
            $has_error = false;
            $question_ids = [];
            $exam_id = null;
            $exam_title = null;

            try {
                $stmt = $conn->prepare("INSERT INTO questions (teacher_id, topic, question_text, question_type) VALUES (?, ?, ?, ?)");

                // Handle generated questions
                if (isset($_SESSION['generated_questions']) && !isset($_SESSION['manual_question'])) {
                    $topic = $_SESSION['topic'];
                    $question_type = $_SESSION['question_type'];
                    foreach ($_SESSION['generated_questions'] as $index => $q) {
                        $question_text = $q['text'];
                        $stmt->bind_param('isss', $teacher_id, $topic, $question_text, $question_type);
                        if ($stmt->execute()) {
                            $question_ids[$index] = $conn->insert_id;
                            if ($question_type === 'mcq') {
                                $option_stmt = $conn->prepare("INSERT INTO question_options (question_id, option_text, is_correct) VALUES (?, ?, ?)");
                                foreach ($q['options'] as $i => $option_text) {
                                    $is_correct = ($i + 1 === $q['correct_option']) ? 1 : 0;
                                    $option_stmt->bind_param('isi', $question_ids[$index], $option_text, $is_correct);
                                    if (!$option_stmt->execute()) {
                                        throw new Exception("Failed to save option: " . $option_stmt->error);
                                    }
                                }
                                $option_stmt->close();
                            }
                        } else {
                            throw new Exception("Failed to save question: " . $stmt->error);
                        }
                    }
                }

                // Handle manual question. Tries to save difficulty/
                // negative_marks/explanation (migration_tier6.sql); falls
                // back to the plain 4-column insert if that migration
                // hasn't been run yet, same defensive pattern used
                // elsewhere for not-yet-migrated databases.
                if (isset($_SESSION['manual_question'])) {
                    $manual_q = $_SESSION['manual_question'];
                    $topic = $manual_q['topic'];
                    $question_text = $manual_q['text'];
                    $question_type = $manual_q['type'];
                    $difficulty = $manual_q['difficulty'] ?? 'medium';
                    $negative_marks = (float) ($manual_q['negative_marks'] ?? 0);
                    $explanation = $manual_q['explanation'] ?? null;

                    try {
                        $manual_stmt = $conn->prepare("INSERT INTO questions (teacher_id, topic, question_text, question_type, difficulty, negative_marks, explanation) VALUES (?, ?, ?, ?, ?, ?, ?)");
                        $manual_stmt->bind_param('issssds', $teacher_id, $topic, $question_text, $question_type, $difficulty, $negative_marks, $explanation);
                        $manual_stmt->execute();
                    } catch (mysqli_sql_exception $e) {
                        error_log('generate_questions.php: difficulty/negative_marks/explanation unavailable (has migration_tier6.sql been run?): ' . $e->getMessage());
                        $manual_stmt = $conn->prepare("INSERT INTO questions (teacher_id, topic, question_text, question_type) VALUES (?, ?, ?, ?)");
                        $manual_stmt->bind_param('isss', $teacher_id, $topic, $question_text, $question_type);
                        $manual_stmt->execute();
                    }
                    $question_ids[0] = $conn->insert_id;
                    $manual_stmt->close();

                    if (question_is_option_based($question_type)) {
                        $option_stmt = $conn->prepare("INSERT INTO question_options (question_id, option_text, is_correct) VALUES (?, ?, ?)");
                        foreach ($manual_q['options'] as $i => $option_text) {
                            $is_correct = ($i + 1 === $manual_q['correct_option']) ? 1 : 0;
                            $option_stmt->bind_param('isi', $question_ids[0], $option_text, $is_correct);
                            if (!$option_stmt->execute()) {
                                throw new Exception("Failed to save option: " . $option_stmt->error);
                            }
                        }
                        $option_stmt->close();
                    }
                }

                $stmt->close();

                if (empty($question_ids)) {
                    throw new Exception("No questions were saved.");
                }

                if ($exam_action === 'new' && !empty($selected_questions)) {
                    $new_exam_title = filter_input(INPUT_POST, 'new_exam_title', FILTER_SANITIZE_SPECIAL_CHARS);
                    $deadline_raw = filter_input(INPUT_POST, 'deadline', FILTER_SANITIZE_SPECIAL_CHARS) ?: null;
                    $start_at_raw = filter_input(INPUT_POST, 'start_at', FILTER_SANITIZE_SPECIAL_CHARS) ?: null;
                    $duration_raw = filter_input(INPUT_POST, 'duration_minutes', FILTER_VALIDATE_INT);
                    $new_duration_minutes = ($duration_raw && $duration_raw > 0) ? $duration_raw : null;
                    $publish_immediately = isset($_POST['publish_immediately']) ? 1 : 0;

                    $now = new DateTime('now', new DateTimeZone('UTC'));

                    // Convert IST inputs to UTC for storage
                    $start_at = $start_at_raw ? DateTime::createFromFormat('Y-m-d\TH:i', $start_at_raw, new DateTimeZone('Asia/Kolkata')) : null;
                    if ($start_at) {
                        $start_at->setTimezone(new DateTimeZone('UTC'));
                    }
                    $deadline = $deadline_raw ? DateTime::createFromFormat('Y-m-d\TH:i', $deadline_raw, new DateTimeZone('Asia/Kolkata')) : null;
                    if ($deadline) {
                        $deadline->setTimezone(new DateTimeZone('UTC'));
                    }

                    if (!$new_exam_title) {
                        throw new Exception("Please provide a title for the new exam.");
                    }
                    if ($start_at && $start_at < $now) {
                        throw new Exception("Start time cannot be in the past.");
                    }
                    if ($deadline && $deadline < $now) {
                        throw new Exception("Deadline cannot be in the past.");
                    }
                    if ($start_at && $deadline && $start_at >= $deadline) {
                        throw new Exception("Start time must be before the deadline.");
                    }

                    $status = $publish_immediately ? 'published' : 'draft';
                    $start_at_db = $start_at ? $start_at->format('Y-m-d H:i:s') : null;
                    $deadline_db = $deadline ? $deadline->format('Y-m-d H:i:s') : null;

                    $exam_stmt = $conn->prepare("INSERT INTO exams (teacher_id, title, deadline, start_at, duration_minutes, status) VALUES (?, ?, ?, ?, ?, ?)");
                    $exam_stmt->bind_param('isssis', $teacher_id, $new_exam_title, $deadline_db, $start_at_db, $new_duration_minutes, $status);
                    if (!$exam_stmt->execute()) {
                        throw new Exception("Failed to create exam: " . $exam_stmt->error);
                    }
                    $exam_id = $conn->insert_id;
                    $exam_title = $new_exam_title;
                    $exam_stmt->close();
                } elseif ($exam_action === 'existing' && !empty($selected_questions)) {
                    $exam_id = filter_input(INPUT_POST, 'exam_id', FILTER_VALIDATE_INT);
                    if (!$exam_id || $exam_id <= 0) {
                        throw new Exception("Please select a valid existing exam.");
                    }
                    $title_stmt = $conn->prepare("SELECT title FROM exams WHERE id = ? AND teacher_id = ? AND status = 'draft'");
                    $title_stmt->bind_param('ii', $exam_id, $teacher_id);
                    $title_stmt->execute();
                    $title_result = $title_stmt->get_result()->fetch_assoc();
                    if (!$title_result) {
                        throw new Exception("Selected exam is not a draft exam or does not exist.");
                    }
                    $exam_title = $title_result['title'];
                    $title_stmt->close();
                }

                if ($exam_id && !empty($selected_questions)) {
                    $assign_stmt = $conn->prepare("UPDATE questions SET exam_id = ? WHERE id = ?");
                    foreach ($selected_questions as $index) {
                        if (isset($question_ids[$index])) {
                            $qid = $question_ids[$index];
                            $assign_stmt->bind_param('ii', $exam_id, $qid);
                            if (!$assign_stmt->execute()) {
                                throw new Exception("Failed to assign question ID $qid to exam: " . $assign_stmt->error);
                            }
                        }
                    }
                    $assign_stmt->close();
                }

                $conn->commit();

                if ($exam_action === 'new' && !empty($publish_immediately) && $exam_id) {
                    notify_students_exam_published($conn, $exam_id);
                }

                unset($_SESSION['generated_questions']);
                unset($_SESSION['topic']);
                unset($_SESSION['question_type']);
                unset($_SESSION['manual_question']);

                if ($exam_id && !empty($selected_questions)) {
                    if ($exam_action === 'new') {
                        $success = "Selected questions assigned to new exam '$exam_title' successfully! Status: " . ($publish_immediately ? 'Published' : 'Draft');
                    } else {
                        $success = "Selected questions assigned to existing exam '$exam_title' successfully!";
                    }
                } else {
                    $success = "Question saved successfully!";
                }
            } catch (Exception $e) {
                $conn->rollback();
                $error = $e->getMessage();
            }
        }
    }
}

// Fetch only draft exams for the dropdown
$exams_stmt = $conn->prepare("SELECT id, title FROM exams WHERE teacher_id = ? AND status = 'draft'");
$exams_stmt->bind_param('i', $_SESSION['user_id']);
$exams_stmt->execute();
$exams = $exams_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$exams_stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AES - Generate question</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <?php $page_header_title = 'Add/Generate Question'; $page_header_back = 'dashboard.php?from_dashboard=1'; require __DIR__ . '/../includes/page_header.php'; ?>

    <div class="container page-card">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        <?php if ($success && !isset($_SESSION['manual_question']) && !isset($_SESSION['generated_questions'])): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <?php if (!empty($_SESSION['generated_questions'])): ?>
            <div class="question-list">
                <h4>Generated Questions</h4>
                <form method="POST" id="assignForm">
                    <?php csrf_field(); ?>
                    <div class="form-check mb-3">
                        <input type="checkbox" class="form-check-input" id="selectAll" onchange="toggleSelectAll()">
                        <label class="form-check-label" for="selectAll">Select All</label>
                    </div>
                    <?php foreach ($_SESSION['generated_questions'] as $index => $q): ?>
                        <div class="form-check mb-2">
                            <input type="checkbox" name="selected_questions[]" value="<?php echo $index; ?>" class="form-check-input question-checkbox" id="q<?php echo $index; ?>">
                            <label class="form-check-label" for="q<?php echo $index; ?>">
                                <strong>Q<?php echo $index + 1; ?>:</strong> <?php echo htmlspecialchars($q['text']); ?>
                                <?php if ($_SESSION['question_type'] === 'mcq'): ?>
                                    <br>
                                    <?php foreach ($q['options'] as $i => $opt): ?>
                                        <?php echo chr(65 + $i) . ": " . htmlspecialchars($opt) . ($i + 1 === $q['correct_option'] ? " (Correct)" : ""); ?><br>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </label>
                        </div>
                    <?php endforeach; ?>

                    <div class="mt-4">
                        <button type="submit" name="refresh" class="btn btn-success btn-custom mb-3"
                                onclick="document.getElementById('refreshTopic').value = '<?php echo htmlspecialchars($_SESSION['topic']); ?>';
                                         document.getElementById('refreshNum').value = '<?php echo count($_SESSION['generated_questions']); ?>';
                                         document.getElementById('refreshType').value = '<?php echo htmlspecialchars($_SESSION['question_type']); ?>';">
                            <i class="bi bi-arrow-repeat"></i> Refresh
                        </button>
                        <input type="hidden" name="topic" id="refreshTopic">
                        <input type="hidden" name="num_questions" id="refreshNum">
                        <input type="hidden" name="question_type" id="refreshType">

                        <h5>Exam Assignment Options</h5>
                        <div class="mb-3">
                            <div class="form-check">
                                <input type="radio" name="exam_action" value="none" class="form-check-input" id="noExam" onchange="toggleExamFields()">
                                <label class="form-check-label" for="noExam">Save Without Assigning to Exam</label>
                            </div>
                        </div>
                        <div class="mb-3">
                            <div class="form-check">
                                <input type="radio" name="exam_action" value="existing" class="form-check-input" id="existingExam" onchange="toggleExamFields()">
                                <label class="form-check-label" for="existingExam">Assign Selected to Existing Draft Exam</label>
                            </div>
                            <div id="existing_exam_fields" style="display: none;" class="ms-4 mt-2">
                                <select name="exam_id" class="form-select">
                                    <option value="">Select a Draft Exam</option>
                                    <?php foreach ($exams as $exam): ?>
                                        <option value="<?php echo $exam['id']; ?>"><?php echo htmlspecialchars($exam['title']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="mb-3">
                            <div class="form-check">
                                <input type="radio" name="exam_action" value="new" class="form-check-input" id="newExam" onchange="toggleExamFields()">
                                <label class="form-check-label" for="newExam">Create New Exam for Selected</label>
                            </div>
                            <div id="new_exam_fields" style="display: none;" class="ms-4 mt-2">
                                <div class="mb-3">
                                    <label for="new_exam_title" class="form-label">Exam Title</label>
                                    <input type="text" name="new_exam_title" id="new_exam_title" class="form-control">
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
                                </div>
                                <div class="form-check mb-3">
                                    <input type="checkbox" name="publish_immediately" id="publish_immediately" class="form-check-input">
                                    <label class="form-check-label" for="publish_immediately">Publish Immediately</label>
                                </div>
                            </div>
                        </div>
                        <button type="submit" name="save_questions" class="btn btn-primary btn-custom" id="actionButton">Save Questions</button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <?php if (isset($_SESSION['manual_question']) && !$error): ?>
            <div class="question-list">
                <h4>Manually Added Question</h4>
                <form method="POST" id="manualAssignForm">
                    <?php csrf_field(); ?>
                    <div class="form-check mb-3">
                        <input type="checkbox" class="form-check-input" id="selectManual" onchange="toggleSelectManual()" checked>
                        <label class="form-check-label" for="selectManual">Select</label>
                    </div>
                    <div class="form-check mb-2">
                        <input type="checkbox" name="selected_questions[]" value="0" class="form-check-input question-checkbox" id="manualQ" checked>
                        <label class="form-check-label" for="manualQ">
                            <strong>Q1:</strong> <?php echo htmlspecialchars($_SESSION['manual_question']['text']); ?>
                            <?php if (question_is_option_based($_SESSION['manual_question']['type'])): ?>
                                <br>
                                <?php $is_mcq_preview = $_SESSION['manual_question']['type'] === 'mcq'; ?>
                                <?php foreach ($_SESSION['manual_question']['options'] as $i => $opt): ?>
                                    <?php echo ($is_mcq_preview ? chr(65 + $i) . ": " : '') . htmlspecialchars($opt) . ($i + 1 === $_SESSION['manual_question']['correct_option'] ? " (Correct)" : ""); ?><br>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </label>
                    </div>

                    <div class="mt-4">
                        <h5>Exam Assignment Options</h5>
                        <div class="mb-3">
                            <div class="form-check">
                                <input type="radio" name="exam_action" value="none" class="form-check-input" id="manualNoExam" onchange="toggleManualExamFields()">
                                <label class="form-check-label" for="manualNoExam">Save Without Assigning to Exam</label>
                            </div>
                        </div>
                        <div class="mb-3">
                            <div class="form-check">
                                <input type="radio" name="exam_action" value="existing" class="form-check-input" id="manualExistingExam" onchange="toggleManualExamFields()">
                                <label class="form-check-label" for="manualExistingExam">Assign to Existing Draft Exam</label>
                            </div>
                            <div id="manual_existing_exam_fields" style="display: none;" class="ms-4 mt-2">
                                <select name="exam_id" class="form-select">
                                    <option value="">Select a Draft Exam</option>
                                    <?php foreach ($exams as $exam): ?>
                                        <option value="<?php echo $exam['id']; ?>"><?php echo htmlspecialchars($exam['title']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="mb-3">
                            <div class="form-check">
                                <input type="radio" name="exam_action" value="new" class="form-check-input" id="manualNewExam" onchange="toggleManualExamFields()">
                                <label class="form-check-label" for="manualNewExam">Create New Exam</label>
                            </div>
                            <div id="manual_new_exam_fields" style="display: none;" class="ms-4 mt-2">
                                <div class="mb-3">
                                    <label for="new_exam_title" class="form-label">Exam Title</label>
                                    <input type="text" name="new_exam_title" id="new_exam_title" class="form-control">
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
                                </div>
                                <div class="form-check mb-3">
                                    <input type="checkbox" name="publish_immediately" id="publish_immediately" class="form-check-input">
                                    <label class="form-check-label" for="publish_immediately">Publish Immediately</label>
                                </div>
                            </div>
                        </div>
                        <button type="submit" name="save_questions" class="btn btn-primary btn-custom" id="manualActionButton">Save Question</button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <h3 class="mt-4">Generate Questions Automatically</h3>
        <form method="POST">
            <?php csrf_field(); ?>
            <div class="mb-3">
                <label for="topic" class="form-label">Topic</label>
                <input type="text" name="topic" id="topic" class="form-control" required>
            </div>
            <div class="mb-3">
                <label for="num_questions" class="form-label">Number of Questions</label>
                <input type="number" name="num_questions" id="num_questions" class="form-control" min="1" required>
            </div>
            <div class="mb-3">
                <label for="question_type" class="form-label">Question Type</label>
                <select name="question_type" id="question_type" class="form-select" required>
                    <option value="text">Text</option>
                    <option value="mcq">Multiple Choice</option>
                </select>
            </div>
            <button type="submit" name="generate" class="btn btn-primary btn-custom">Generate Questions</button>
        </form>

        <h3 class="mt-4">Add Question Manually</h3>
        <form method="POST">
            <?php csrf_field(); ?>
            <div class="mb-3">
                <label for="manual_topic" class="form-label">Topic</label>
                <input type="text" name="topic" id="manual_topic" class="form-control" required>
            </div>
            <div class="mb-3">
                <label for="question_text" class="form-label">Question Text</label>
                <textarea name="question_text" id="question_text" class="form-control" rows="3" required></textarea>
            </div>
            <div class="mb-3">
                <label for="manual_question_type" class="form-label">Question Type</label>
                <select name="question_type" id="manual_question_type" class="form-select" onchange="toggleMCQFields(this)" required>
                    <option value="text">Text (manually graded)</option>
                    <option value="mcq">Multiple Choice</option>
                    <option value="true_false">True / False</option>
                </select>
            </div>
            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label for="manual_difficulty" class="form-label">Difficulty</label>
                    <select name="difficulty" id="manual_difficulty" class="form-select">
                        <option value="easy">Easy</option>
                        <option value="medium" selected>Medium</option>
                        <option value="hard">Hard</option>
                    </select>
                </div>
                <div class="col-md-4 negative-marks-field" id="negativeMarksField" style="display:none;">
                    <label for="manual_negative_marks" class="form-label">Negative Marks</label>
                    <input type="number" name="negative_marks" id="manual_negative_marks" class="form-control" min="0" step="0.25" value="0">
                    <small class="form-text text-muted">Deducted for a wrong answer. 0 = none.</small>
                </div>
            </div>
            <div class="mb-3">
                <label for="manual_explanation" class="form-label">Explanation (optional)</label>
                <textarea name="explanation" id="manual_explanation" class="form-control" rows="2" placeholder="Shown to the student alongside their graded result"></textarea>
            </div>
            <div class="mcq-fields" id="mcqFields">
                <div class="mb-3">
                    <label for="option1" class="form-label">Option A</label>
                    <input type="text" name="option1" id="option1" class="form-control">
                </div>
                <div class="mb-3">
                    <label for="option2" class="form-label">Option B</label>
                    <input type="text" name="option2" id="option2" class="form-control">
                </div>
                <div class="mb-3">
                    <label for="option3" class="form-label">Option C</label>
                    <input type="text" name="option3" id="option3" class="form-control">
                </div>
                <div class="mb-3">
                    <label for="option4" class="form-label">Option D</label>
                    <input type="text" name="option4" id="option4" class="form-control">
                </div>
                <div class="mb-3">
                    <label class="form-label">Correct Option</label>
                    <select name="correct_option" class="form-select">
                        <option value="1">A</option>
                        <option value="2">B</option>
                        <option value="3">C</option>
                        <option value="4">D</option>
                    </select>
                </div>
            </div>
            <div class="true-false-fields" id="trueFalseFields" style="display:none;">
                <div class="mb-3">
                    <label class="form-label">Correct Answer</label>
                    <select name="correct_true_false" class="form-select">
                        <option value="true">True</option>
                        <option value="false">False</option>
                    </select>
                </div>
            </div>
            <button type="submit" name="manual_add" class="btn btn-primary btn-custom">Add Question</button>
        </form>
    </div>

    <footer>
        <p>© <?php echo date('Y'); ?> AES | All Rights Reserved | Designed by <a href="https://github.com/r-ajeshbehera" target="_blank">Rajesh Behera.</a></p>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function toggleSelectAll() {
            const selectAll = document.getElementById('selectAll');
            const checkboxes = document.querySelectorAll('#assignForm .question-checkbox');
            for (let checkbox of checkboxes) {
                checkbox.checked = selectAll.checked;
            }
        }

        function toggleSelectManual() {
            const selectManual = document.getElementById('selectManual');
            const checkbox = document.getElementById('manualQ');
            checkbox.checked = selectManual.checked;
        }

        function toggleExamFields() {
            const noExam = document.getElementById('noExam');
            const existingExam = document.getElementById('existingExam');
            const newExam = document.getElementById('newExam');
            const actionButton = document.getElementById('actionButton');
            const existingFields = document.getElementById('existing_exam_fields');
            const newFields = document.getElementById('new_exam_fields');
            const newExamTitle = document.getElementById('new_exam_title');

            existingFields.style.display = existingExam.checked ? 'block' : 'none';
            newFields.style.display = newExam.checked ? 'block' : 'none';
            newExamTitle.required = newExam.checked;

            if (noExam.checked) {
                actionButton.textContent = 'Save Questions';
            } else if (existingExam.checked) {
                actionButton.textContent = 'Assign Questions';
            } else if (newExam.checked) {
                actionButton.textContent = 'Create Exam';
            }
        }

        function toggleManualExamFields() {
            const noExam = document.getElementById('manualNoExam');
            const existingExam = document.getElementById('manualExistingExam');
            const newExam = document.getElementById('manualNewExam');
            const actionButton = document.getElementById('manualActionButton');
            const existingFields = document.getElementById('manual_existing_exam_fields');
            const newFields = document.getElementById('manual_new_exam_fields');
            const newExamTitle = document.getElementById('new_exam_title');

            existingFields.style.display = existingExam.checked ? 'block' : 'none';
            newFields.style.display = newExam.checked ? 'block' : 'none';
            newExamTitle.required = newExam.checked;

            if (noExam.checked) {
                actionButton.textContent = 'Save Question';
            } else if (existingExam.checked) {
                actionButton.textContent = 'Assign Question';
            } else if (newExam.checked) {
                actionButton.textContent = 'Create Exam';
            }
        }

        function toggleMCQFields(select) {
            const mcqFields = document.getElementById('mcqFields');
            const tfFields = document.getElementById('trueFalseFields');
            const negField = document.getElementById('negativeMarksField');
            const isMCQ = select.value === 'mcq';
            const isTrueFalse = select.value === 'true_false';
            mcqFields.style.display = isMCQ ? 'block' : 'none';
            const inputs = mcqFields.querySelectorAll('input');
            inputs.forEach(input => input.required = isMCQ);
            if (tfFields) tfFields.style.display = isTrueFalse ? 'block' : 'none';
            if (negField) negField.style.display = (isMCQ || isTrueFalse) ? 'block' : 'none';
        }

        document.addEventListener('DOMContentLoaded', () => {
            toggleMCQFields(document.getElementById('manual_question_type'));
            const radios = document.querySelectorAll('#assignForm input[name="exam_action"]');
            radios.forEach(radio => radio.checked = false);
            toggleExamFields();

            const manualRadios = document.querySelectorAll('#manualAssignForm input[name="exam_action"]');
            manualRadios.forEach(radio => radio.checked = false);
            toggleManualExamFields();
        });
    </script>
</body>
</html>

<?php
$conn->close();
?>
