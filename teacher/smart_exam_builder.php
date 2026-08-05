<?php
/**
 * Teacher: smart exam builder.
 *
 * Instead of hand-picking every question (the only option on
 * manage_exam.php), a teacher gives a topic, how many questions they want
 * per difficulty tier, and an optional question-type filter -- this page
 * randomly selects matching questions from their own question bank and
 * assigns them to a new or existing draft exam, the same
 * question_id/exam_questions assignment mechanics generate_questions.php
 * and manage_exam.php already use.
 *
 * Deliberately matched against `topic` (a free-text field every question
 * already has) rather than requiring the newer subjects/chapters hierarchy
 * (migration_tier5.sql) to be fully populated first -- most existing
 * question banks won't have chapter_id set yet, and this needs to work
 * against data that already exists today.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_teacher();

$conn = db_connect();
$teacher_id = (int) $_SESSION['user_id'];

$name_stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
$name_stmt->bind_param('i', $teacher_id);
$name_stmt->execute();
$teacher_name = $name_stmt->get_result()->fetch_assoc()['username'] ?? 'Teacher';
$name_stmt->close();

$error = '';
$success = '';
$warning = '';

// Distinct topics this teacher has questions under, for a pick-list.
$topics_stmt = $conn->prepare("
    SELECT DISTINCT topic FROM questions
    WHERE teacher_id = ? AND deleted_at IS NULL AND topic IS NOT NULL AND topic != ''
    ORDER BY topic
");
$topics_stmt->bind_param('i', $teacher_id);
$topics_stmt->execute();
$topics = array_column($topics_stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'topic');
$topics_stmt->close();

$exams_stmt = $conn->prepare("SELECT id, title FROM exams WHERE teacher_id = ? AND status = 'draft' ORDER BY created_at DESC");
$exams_stmt->bind_param('i', $teacher_id);
$exams_stmt->execute();
$draft_exams = $exams_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$exams_stmt->close();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $topic = trim($_POST['topic'] ?? '');
    $type_filter = in_array($_POST['type_filter'] ?? '', ['any', 'mcq', 'true_false', 'text'], true) ? $_POST['type_filter'] : 'any';
    $easy_count = max(0, (int) ($_POST['easy_count'] ?? 0));
    $medium_count = max(0, (int) ($_POST['medium_count'] ?? 0));
    $hard_count = max(0, (int) ($_POST['hard_count'] ?? 0));
    $exam_action = $_POST['exam_action'] ?? 'new';

    if ($topic === '') {
        $error = 'Please choose a topic.';
    } elseif ($easy_count + $medium_count + $hard_count === 0) {
        $error = 'Please request at least one question in some difficulty tier.';
    } else {
        // Pull every not-yet-assigned, not-deleted question matching topic
        // (+ type filter), grouped by difficulty. difficulty defaults to
        // 'medium' for any question created before migration_tier6.sql, so
        // older banks still work here.
        try {
            $sql = "
                SELECT id, difficulty FROM questions
                WHERE teacher_id = ? AND topic = ? AND deleted_at IS NULL
                  AND exam_id IS NULL AND id NOT IN (SELECT question_id FROM exam_questions)
            ";
            $types = 'is';
            $params = [$teacher_id, $topic];
            if ($type_filter !== 'any') {
                $sql .= " AND question_type = ?";
                $types .= 's';
                $params[] = $type_filter;
            }
            $pool_stmt = $conn->prepare($sql);
            $pool_stmt->bind_param($types, ...$params);
            $pool_stmt->execute();
            $pool = $pool_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $pool_stmt->close();
        } catch (mysqli_sql_exception $e) {
            error_log('smart_exam_builder.php: difficulty column unavailable (has migration_tier6.sql been run?): ' . $e->getMessage());
            $error = 'This feature needs migration_tier6.sql to be run against the database first (adds question difficulty).';
            $pool = [];
        }

        if (!$error) {
            $by_difficulty = ['easy' => [], 'medium' => [], 'hard' => []];
            foreach ($pool as $q) {
                $d = in_array($q['difficulty'], ['easy', 'medium', 'hard'], true) ? $q['difficulty'] : 'medium';
                $by_difficulty[$d][] = (int) $q['id'];
            }

            $selected_ids = [];
            $shortfall = [];
            foreach (['easy' => $easy_count, 'medium' => $medium_count, 'hard' => $hard_count] as $tier => $wanted) {
                if ($wanted <= 0) {
                    continue;
                }
                $available = $by_difficulty[$tier];
                shuffle($available);
                $take = array_slice($available, 0, $wanted);
                $selected_ids = array_merge($selected_ids, $take);
                if (count($take) < $wanted) {
                    $shortfall[] = "{$tier} (wanted {$wanted}, found " . count($take) . ")";
                }
            }

            if (empty($selected_ids)) {
                $error = "No matching, unassigned questions found for topic \"{$topic}\" with those filters.";
            } else {
                $conn->begin_transaction();
                try {
                    if ($exam_action === 'existing') {
                        $exam_id = filter_var($_POST['exam_id'] ?? '', FILTER_VALIDATE_INT);
                        $title_stmt = $conn->prepare("SELECT title FROM exams WHERE id = ? AND teacher_id = ? AND status = 'draft'");
                        $title_stmt->bind_param('ii', $exam_id, $teacher_id);
                        $title_stmt->execute();
                        $exam_row = $title_stmt->get_result()->fetch_assoc();
                        $title_stmt->close();
                        if (!$exam_row) {
                            throw new Exception('Please select a valid existing draft exam.');
                        }
                        $exam_title = $exam_row['title'];
                    } else {
                        $new_title = trim($_POST['new_exam_title'] ?? '') ?: ("{$topic} - Auto-generated Exam");
                        $exam_stmt = $conn->prepare("INSERT INTO exams (teacher_id, title, status, category) VALUES (?, ?, 'draft', ?)");
                        $exam_stmt->bind_param('iss', $teacher_id, $new_title, $topic);
                        $exam_stmt->execute();
                        $exam_id = $conn->insert_id;
                        $exam_title = $new_title;
                        $exam_stmt->close();
                    }

                    $assign_stmt = $conn->prepare("UPDATE questions SET exam_id = ? WHERE id = ? AND teacher_id = ?");
                    foreach ($selected_ids as $qid) {
                        $assign_stmt->bind_param('iii', $exam_id, $qid, $teacher_id);
                        $assign_stmt->execute();
                    }
                    $assign_stmt->close();

                    $placeholders = implode(',', array_fill(0, count($selected_ids), '(?, ?)'));
                    $link_stmt = $conn->prepare("INSERT INTO exam_questions (exam_id, question_id) VALUES $placeholders ON DUPLICATE KEY UPDATE question_id = question_id");
                    $link_params = [];
                    foreach ($selected_ids as $qid) {
                        $link_params[] = $exam_id;
                        $link_params[] = $qid;
                    }
                    $link_stmt->bind_param(str_repeat('ii', count($selected_ids)), ...$link_params);
                    $link_stmt->execute();
                    $link_stmt->close();

                    $conn->commit();
                    log_audit_action($conn, $teacher_id, $teacher_name, 'smart_exam_builder', count($selected_ids) . " question(s) assigned to exam \"{$exam_title}\" via smart builder");
                    $success = count($selected_ids) . " question(s) assigned to \"{$exam_title}\". Review and publish it from Manage Exam.";
                    if (!empty($shortfall)) {
                        $warning = 'Could not fully satisfy the request: ' . implode(', ', $shortfall) . '.';
                    }
                } catch (Exception $e) {
                    $conn->rollback();
                    $error = $e->getMessage();
                }
            }
        }
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Smart Exam Builder - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <?php $page_header_title = 'Smart Exam Builder'; require __DIR__ . '/../includes/page_header.php'; ?>

    <div class="container page-card">
        <?php if ($error): ?>
            <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        <?php if ($warning): ?>
            <div class="alert alert-warning" id="alertMessage"><?php echo htmlspecialchars($warning); ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <?php if (empty($topics)): ?>
            <div class="alert alert-info">
                You don't have any questions with a topic set yet. <a href="generate_questions.php">Add some questions</a> first, then come back here.
            </div>
        <?php else: ?>
            <form method="POST">
                <?php csrf_field(); ?>
                <div class="mb-3">
                    <label for="topic" class="form-label">Topic</label>
                    <select name="topic" id="topic" class="form-select" required>
                        <?php foreach ($topics as $t): ?>
                            <option value="<?php echo htmlspecialchars($t); ?>"><?php echo htmlspecialchars($t); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="type_filter" class="form-label">Question Type</label>
                    <select name="type_filter" id="type_filter" class="form-select">
                        <option value="any">Any</option>
                        <option value="mcq">Multiple Choice</option>
                        <option value="true_false">True / False</option>
                        <option value="text">Text (manually graded)</option>
                    </select>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label for="easy_count" class="form-label">Easy questions</label>
                        <input type="number" name="easy_count" id="easy_count" class="form-control" min="0" value="0">
                    </div>
                    <div class="col-md-4">
                        <label for="medium_count" class="form-label">Medium questions</label>
                        <input type="number" name="medium_count" id="medium_count" class="form-control" min="0" value="0">
                    </div>
                    <div class="col-md-4">
                        <label for="hard_count" class="form-label">Hard questions</label>
                        <input type="number" name="hard_count" id="hard_count" class="form-control" min="0" value="0">
                    </div>
                    <div class="form-text">If a tier doesn't have enough matching questions, you'll get however many are available plus a warning -- nothing silently fails.</div>
                </div>

                <h5 class="mt-4">Assign to</h5>
                <div class="mb-3">
                    <div class="form-check">
                        <input type="radio" name="exam_action" value="new" class="form-check-input" id="actionNew" checked onchange="toggleExamAction()">
                        <label class="form-check-label" for="actionNew">A new draft exam</label>
                    </div>
                    <div id="newExamFields" class="ms-4 mt-2">
                        <input type="text" name="new_exam_title" class="form-control" placeholder="Exam title (optional -- defaults to the topic name)">
                    </div>
                </div>
                <?php if (!empty($draft_exams)): ?>
                    <div class="mb-3">
                        <div class="form-check">
                            <input type="radio" name="exam_action" value="existing" class="form-check-input" id="actionExisting" onchange="toggleExamAction()">
                            <label class="form-check-label" for="actionExisting">An existing draft exam</label>
                        </div>
                        <div id="existingExamFields" class="ms-4 mt-2" style="display:none;">
                            <select name="exam_id" class="form-select">
                                <?php foreach ($draft_exams as $e): ?>
                                    <option value="<?php echo (int) $e['id']; ?>"><?php echo htmlspecialchars($e['title']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary btn-custom"><i class="bi bi-magic"></i> Build Exam</button>
                <a href="dashboard.php" class="btn btn-secondary btn-custom">Back to Dashboard</a>
            </form>
        <?php endif; ?>
    </div>

    <?php require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    <script>
        function toggleExamAction() {
            const isNew = document.getElementById('actionNew').checked;
            document.getElementById('newExamFields').style.display = isNew ? 'block' : 'none';
            const existingFields = document.getElementById('existingExamFields');
            if (existingFields) existingFields.style.display = isNew ? 'none' : 'block';
        }
    </script>
</body>
</html>
