<?php
/**
 * Teacher: edit an existing question.
 *
 * This page used to require includes/header.php -- which renders a
 * complete, self-closed <html>...</html> document (nav + closing
 * </body></html>) -- and then kept rendering its own content *after* that
 * closing tag, with includes/footer.php tacking on a second, unrelated
 * <footer> afterwards. The result was invalid, effectively double HTML
 * documents, the same bug the README already documents as fixed on
 * index.php/login.php/register.php but this file was missed. Now built as
 * a standalone page like the other teacher utility pages, using the same
 * shared includes/page_header.php bar the rest of this section uses.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_teacher();

$conn = db_connect();
$teacher_id = $_SESSION['user_id'];
$question_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$error = '';
$success = '';

if (!$question_id) {
    header('Location: dashboard.php?error=Invalid+question+ID');
    exit;
}

// Fetch question details. difficulty/negative_marks/explanation are
// optional metadata added alongside the true_false type (migration_tier6.sql)
// -- wrapped in try/catch so an un-migrated database still lets a teacher
// edit topic/text/marks, just without those newer fields.
try {
    $stmt = $conn->prepare("SELECT topic, question_text, question_type, max_marks, difficulty, negative_marks, explanation FROM questions WHERE id = ? AND teacher_id = ?");
    $stmt->bind_param('ii', $question_id, $teacher_id);
    $stmt->execute();
    $question = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $has_tier6_fields = true;
} catch (mysqli_sql_exception $e) {
    error_log('edit_question.php: difficulty/negative_marks/explanation unavailable (has migration_tier6.sql been run?): ' . $e->getMessage());
    $stmt = $conn->prepare("SELECT topic, question_text, question_type, max_marks FROM questions WHERE id = ? AND teacher_id = ?");
    $stmt->bind_param('ii', $question_id, $teacher_id);
    $stmt->execute();
    $question = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $has_tier6_fields = false;
}

if (!$question) {
    header('Location: dashboard.php?error=Question+not+found');
    exit;
}

// Fetch options if MCQ or True/False. A true_false question always has
// exactly two options ("True"/"False") -- see generate_questions.php's
// manual-add handling for where those two rows get created -- so it's
// edited with a single correct-answer select instead of the 4-option form.
$options = [];
$correct_option = null;
$true_false_correct = null;
if (question_is_option_based($question['question_type'])) {
    $option_stmt = $conn->prepare("SELECT id, option_text, is_correct FROM question_options WHERE question_id = ? ORDER BY id");
    $option_stmt->bind_param('i', $question_id);
    $option_stmt->execute();
    $result = $option_stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $options[] = $row;
        if ($row['is_correct']) {
            $correct_option = count($options); // 1-based index for form
            if ($question['question_type'] === 'true_false') {
                $true_false_correct = strtolower($row['option_text']) === 'true' ? 'true' : 'false';
            }
        }
    }
    $option_stmt->close();
    if (empty($options)) {
        $error = "No options found for this question. Please check the database.";
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $topic = filter_input(INPUT_POST, 'topic', FILTER_SANITIZE_SPECIAL_CHARS);
    $question_text = filter_input(INPUT_POST, 'question_text', FILTER_SANITIZE_SPECIAL_CHARS);
    $max_marks = filter_input(INPUT_POST, 'max_marks', FILTER_VALIDATE_FLOAT);
    if ($max_marks === false || $max_marks === null || $max_marks <= 0) {
        $max_marks = 1.0;
    }
    $difficulty = in_array($_POST['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $_POST['difficulty'] : 'medium';
    $negative_marks = filter_input(INPUT_POST, 'negative_marks', FILTER_VALIDATE_FLOAT);
    if ($negative_marks === false || $negative_marks === null || $negative_marks < 0) {
        $negative_marks = 0.0;
    }
    $explanation = trim($_POST['explanation'] ?? '') ?: null;

    if (!$topic || !$question_text) {
        $error = 'Please provide both topic and question text.';
    } else {
        // Update question details. difficulty/negative_marks/explanation
        // only exist once migration_tier6.sql has been run -- fall back to
        // the plain update (unchanged from before that migration existed)
        // if it hasn't.
        try {
            if (!$has_tier6_fields) {
                throw new mysqli_sql_exception('tier6 fields not loaded');
            }
            $stmt = $conn->prepare("UPDATE questions SET topic = ?, question_text = ?, max_marks = ?, difficulty = ?, negative_marks = ?, explanation = ? WHERE id = ? AND teacher_id = ?");
            $stmt->bind_param('ssdsdsii', $topic, $question_text, $max_marks, $difficulty, $negative_marks, $explanation, $question_id, $teacher_id);
            $stmt->execute();
        } catch (mysqli_sql_exception $e) {
            $stmt = $conn->prepare("UPDATE questions SET topic = ?, question_text = ?, max_marks = ? WHERE id = ? AND teacher_id = ?");
            $stmt->bind_param('ssdii', $topic, $question_text, $max_marks, $question_id, $teacher_id);
            $stmt->execute();
        }
        if ($stmt->affected_rows >= 0) {
            // Update options if MCQ or True/False.
            if ($question['question_type'] === 'mcq') {
                $new_options = [
                    filter_input(INPUT_POST, 'option1', FILTER_SANITIZE_SPECIAL_CHARS),
                    filter_input(INPUT_POST, 'option2', FILTER_SANITIZE_SPECIAL_CHARS),
                    filter_input(INPUT_POST, 'option3', FILTER_SANITIZE_SPECIAL_CHARS),
                    filter_input(INPUT_POST, 'option4', FILTER_SANITIZE_SPECIAL_CHARS),
                ];
                $correct_option_new = filter_input(INPUT_POST, 'correct_option', FILTER_VALIDATE_INT);

                if (count(array_filter($new_options)) < 4 || $correct_option_new === false || $correct_option_new < 1 || $correct_option_new > 4) {
                    $error = "Please provide 4 valid options and select a correct one.";
                } else {
                    // Delete existing options
                    $delete_stmt = $conn->prepare("DELETE FROM question_options WHERE question_id = ?");
                    $delete_stmt->bind_param('i', $question_id);
                    $delete_stmt->execute();
                    $delete_stmt->close();

                    // Insert new options
                    $option_stmt = $conn->prepare("INSERT INTO question_options (question_id, option_text, is_correct) VALUES (?, ?, ?)");
                    foreach ($new_options as $i => $option_text) {
                        $is_correct = ($i + 1 === $correct_option_new) ? 1 : 0;
                        $option_stmt->bind_param('isi', $question_id, $option_text, $is_correct);
                        if (!$option_stmt->execute()) {
                            $error = "Failed to update option: " . $option_stmt->error;
                            break;
                        }
                    }
                    $option_stmt->close();
                }
            } elseif ($question['question_type'] === 'true_false') {
                $tf_correct = ($_POST['true_false_correct'] ?? '') === 'true' ? 'True' : 'False';

                $delete_stmt = $conn->prepare("DELETE FROM question_options WHERE question_id = ?");
                $delete_stmt->bind_param('i', $question_id);
                $delete_stmt->execute();
                $delete_stmt->close();

                $option_stmt = $conn->prepare("INSERT INTO question_options (question_id, option_text, is_correct) VALUES (?, ?, ?)");
                foreach (['True', 'False'] as $opt_text) {
                    $is_correct = ($opt_text === $tf_correct) ? 1 : 0;
                    $option_stmt->bind_param('isi', $question_id, $opt_text, $is_correct);
                    $option_stmt->execute();
                }
                $option_stmt->close();
            }
            if (!$error) {
                $success = "Question updated successfully!";
            }
        } else {
            $error = "Failed to update question: " . $stmt->error;
        }
        $stmt->close();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Question - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <?php $page_header_title = 'Edit Question'; require __DIR__ . '/../includes/page_header.php'; ?>

    <div class="container page-card">
        <h2><i class="bi bi-pencil-square"></i> Edit Question</h2>
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>
        <form method="POST">
            <?php csrf_field(); ?>
            <div class="mb-3">
                <label for="topic" class="form-label">Topic</label>
                <input type="text" name="topic" id="topic" class="form-control" value="<?php echo htmlspecialchars($question['topic']); ?>" required>
            </div>
            <div class="mb-3">
                <label for="question_text" class="form-label">Question Text</label>
                <textarea name="question_text" id="question_text" class="form-control" required><?php echo htmlspecialchars($question['question_text']); ?></textarea>
            </div>
            <div class="mb-3">
                <label for="max_marks" class="form-label">Marks</label>
                <input type="number" name="max_marks" id="max_marks" class="form-control" min="0.5" step="0.5" value="<?php echo htmlspecialchars((string) $question['max_marks']); ?>">
                <small class="form-text text-muted">How many marks this question is worth.</small>
            </div>
            <?php if ($has_tier6_fields): ?>
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label for="difficulty" class="form-label">Difficulty</label>
                        <select name="difficulty" id="difficulty" class="form-select">
                            <?php foreach (['easy', 'medium', 'hard'] as $d): ?>
                                <option value="<?php echo $d; ?>" <?php echo ($question['difficulty'] ?? 'medium') === $d ? 'selected' : ''; ?>><?php echo ucfirst($d); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if (question_is_option_based($question['question_type'])): ?>
                        <div class="col-md-4">
                            <label for="negative_marks" class="form-label">Negative Marks</label>
                            <input type="number" name="negative_marks" id="negative_marks" class="form-control" min="0" step="0.25"
                                   value="<?php echo htmlspecialchars((string) ($question['negative_marks'] ?? 0)); ?>">
                            <small class="form-text text-muted">Deducted for a wrong answer. 0 = none.</small>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="mb-3">
                    <label for="explanation" class="form-label">Explanation (optional)</label>
                    <textarea name="explanation" id="explanation" class="form-control" rows="2" placeholder="Shown to the student alongside their graded result"><?php echo htmlspecialchars($question['explanation'] ?? ''); ?></textarea>
                </div>
            <?php endif; ?>
            <?php if ($question['question_type'] === 'true_false'): ?>
                <div class="mb-3">
                    <label class="form-label">Correct Answer</label>
                    <select name="true_false_correct" class="form-select" required>
                        <option value="true" <?php echo $true_false_correct === 'true' ? 'selected' : ''; ?>>True</option>
                        <option value="false" <?php echo $true_false_correct === 'false' ? 'selected' : ''; ?>>False</option>
                    </select>
                </div>
            <?php elseif ($question['question_type'] === 'mcq'): ?>
                <div class="mb-3">
                    <label class="form-label">Options</label>
                    <?php for ($i = 0; $i < 4; $i++): ?>
                        <div class="input-group mb-2">
                            <span class="input-group-text"><?php echo chr(65 + $i); ?></span>
                            <input type="text" name="option<?php echo $i + 1; ?>" class="form-control"
                                   value="<?php echo isset($options[$i]) ? htmlspecialchars($options[$i]['option_text']) : ''; ?>"
                                   placeholder="Option <?php echo chr(65 + $i); ?>" required>
                        </div>
                    <?php endfor; ?>
                </div>
                <div class="mb-3">
                    <label for="correct_option" class="form-label">Correct Option</label>
                    <select name="correct_option" id="correct_option" class="form-control" required>
                        <?php for ($i = 1; $i <= 4; $i++): ?>
                            <option value="<?php echo $i; ?>" <?php echo $correct_option === $i ? 'selected' : ''; ?>>
                                <?php echo chr(64 + $i); ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary btn-custom"><i class="bi bi-save"></i> Update Question</button>
            <a href="dashboard.php" class="btn btn-secondary btn-custom"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
        </form>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
