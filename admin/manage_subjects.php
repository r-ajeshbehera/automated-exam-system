<?php
/**
 * Admin: subjects (Department > Semester > Subject) and their chapters
 * (Subject > Chapter) -- see migration_tier5.sql. A subject belongs to one
 * department and, optionally, one semester; a chapter belongs to one
 * subject. Both link into questions.chapter_id / exams.subject_id so
 * teachers can eventually organize the question bank and exams by this
 * hierarchy instead of only by free-text topic/category.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_admin();

$conn = db_connect();
$admin_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
$stmt->bind_param('i', $admin_id);
$stmt->execute();
$_SESSION['admin_name'] = $stmt->get_result()->fetch_assoc()['username'] ?? 'Administrator';
$stmt->close();
$admin_name = $_SESSION['admin_name'];

$error = '';
$success = $_GET['success'] ?? '';
$department_filter = filter_input(INPUT_GET, 'department_id', FILTER_VALIDATE_INT) ?: null;

try {
    $conn->query("SELECT 1 FROM subjects LIMIT 1");
} catch (mysqli_sql_exception $e) {
    require_once __DIR__ . '/partials.php';
    admin_layout_top('Manage Subjects', 'departments');
    echo '<div class="alert alert-warning">The academic hierarchy tables don\'t exist yet. Run <code>migration_tier5.sql</code> against this database, then reload this page.</div>';
    admin_layout_bottom();
    $conn->close();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';

    if ($action === 'create_subject') {
        $name = trim($_POST['name'] ?? '');
        $code = trim($_POST['code'] ?? '') ?: null;
        $department_id = filter_var($_POST['department_id'] ?? '', FILTER_VALIDATE_INT);
        $semester_id = filter_var($_POST['semester_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
        if ($name === '' || !$department_id) {
            $error = 'Please provide a subject name and department.';
        } else {
            $stmt = $conn->prepare("INSERT INTO subjects (name, code, department_id, semester_id) VALUES (?, ?, ?, ?)");
            $stmt->bind_param('ssii', $name, $code, $department_id, $semester_id);
            if ($stmt->execute()) {
                log_audit_action($conn, $admin_id, $admin_name, 'create_subject', "Created subject \"{$name}\"");
                $success = "Subject '{$name}' created.";
            } else {
                $error = 'Failed to create subject: ' . $stmt->error;
            }
            $stmt->close();
        }
    } elseif ($action === 'delete_subject') {
        $subject_id = filter_var($_POST['subject_id'] ?? '', FILTER_VALIDATE_INT);
        if ($subject_id) {
            $stmt = $conn->prepare("DELETE FROM subjects WHERE id = ?");
            $stmt->bind_param('i', $subject_id);
            $stmt->execute();
            $stmt->close();
            log_audit_action($conn, $admin_id, $admin_name, 'delete_subject', "Deleted subject id {$subject_id}");
            $success = 'Subject deleted.';
        }
    } elseif ($action === 'create_chapter') {
        $subject_id = filter_var($_POST['subject_id'] ?? '', FILTER_VALIDATE_INT);
        $name = trim($_POST['name'] ?? '');
        if ($subject_id && $name !== '') {
            $stmt = $conn->prepare("INSERT INTO chapters (subject_id, name) VALUES (?, ?)");
            $stmt->bind_param('is', $subject_id, $name);
            $stmt->execute();
            $stmt->close();
            log_audit_action($conn, $admin_id, $admin_name, 'create_chapter', "Created chapter \"{$name}\" under subject id {$subject_id}");
            $success = 'Chapter added.';
        } else {
            $error = 'Please provide a chapter name.';
        }
    } elseif ($action === 'delete_chapter') {
        $chapter_id = filter_var($_POST['chapter_id'] ?? '', FILTER_VALIDATE_INT);
        if ($chapter_id) {
            $stmt = $conn->prepare("DELETE FROM chapters WHERE id = ?");
            $stmt->bind_param('i', $chapter_id);
            $stmt->execute();
            $stmt->close();
            log_audit_action($conn, $admin_id, $admin_name, 'delete_chapter', "Deleted chapter id {$chapter_id}");
            $success = 'Chapter deleted.';
        }
    }
}

$departments = $conn->query("SELECT id, name FROM departments ORDER BY name")->fetch_all(MYSQLI_ASSOC);
$semesters = $conn->query("SELECT id, name FROM semesters ORDER BY sort_order")->fetch_all(MYSQLI_ASSOC);

$sql = "SELECT s.id, s.name, s.code, s.department_id, d.name AS department_name, s.semester_id, sem.name AS semester_name
        FROM subjects s
        JOIN departments d ON s.department_id = d.id
        LEFT JOIN semesters sem ON s.semester_id = sem.id";
$sql .= $department_filter ? " WHERE s.department_id = ?" : "";
$sql .= " ORDER BY d.name, s.name";
$subjects_stmt = $conn->prepare($sql);
if ($department_filter) {
    $subjects_stmt->bind_param('i', $department_filter);
}
$subjects_stmt->execute();
$subjects = $subjects_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$subjects_stmt->close();

$chapters_by_subject = [];
$ch_result = $conn->query("SELECT id, subject_id, name FROM chapters ORDER BY name");
while ($row = $ch_result->fetch_assoc()) {
    $chapters_by_subject[$row['subject_id']][] = $row;
}

require_once __DIR__ . '/partials.php';
admin_layout_top('Manage Subjects', 'departments');
?>

<?php if ($success): ?>
    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<p><a href="manage_departments.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back to Departments</a></p>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-plus-circle"></i> Create a Subject</div>
    <div class="card-body">
        <?php if (empty($departments)): ?>
            <p class="text-muted">Create a department first on the <a href="manage_departments.php">Manage Departments</a> page.</p>
        <?php else: ?>
            <form method="POST" class="row g-2 align-items-end">
                <?php csrf_field(); ?>
                <input type="hidden" name="action" value="create_subject">
                <div class="col-md-4">
                    <label class="form-label">Subject Name</label>
                    <input type="text" name="name" class="form-control" placeholder="e.g. Java Programming" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Code (optional)</label>
                    <input type="text" name="code" class="form-control" placeholder="CS601">
                </div>
                <div class="col-md-3">
                    <label class="form-label">Department</label>
                    <select name="department_id" class="form-select" required>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?php echo (int) $d['id']; ?>" <?php echo $department_filter === (int) $d['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($d['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Semester</label>
                    <select name="semester_id" class="form-select">
                        <option value="">--</option>
                        <?php foreach ($semesters as $s): ?>
                            <option value="<?php echo (int) $s['id']; ?>"><?php echo htmlspecialchars($s['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-1 d-grid">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg"></i></button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-header"><i class="bi bi-journal-bookmark"></i> Subjects<?php echo $department_filter ? ' (filtered)' : ''; ?></div>
    <div class="card-body">
        <?php if (empty($subjects)): ?>
            <div class="text-center text-muted py-4">
                <i class="bi bi-inbox" style="font-size: 2rem;"></i>
                <p class="mb-0 mt-2">No subjects yet.</p>
            </div>
        <?php else: ?>
            <?php foreach ($subjects as $subj): ?>
                <div class="border rounded p-3 mb-3">
                    <div class="d-flex justify-content-between flex-wrap gap-2 align-items-center mb-2">
                        <div>
                            <strong><?php echo htmlspecialchars($subj['name']); ?></strong>
                            <?php if ($subj['code']): ?><span class="text-muted">(<?php echo htmlspecialchars($subj['code']); ?>)</span><?php endif; ?>
                            <span class="badge bg-light text-dark border ms-2"><?php echo htmlspecialchars($subj['department_name']); ?></span>
                            <?php if ($subj['semester_name']): ?><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($subj['semester_name']); ?></span><?php endif; ?>
                        </div>
                        <form method="POST" onsubmit="return confirm('Delete this subject? Its chapters and any linked exams will lose that link.');">
                            <?php csrf_field(); ?>
                            <input type="hidden" name="action" value="delete_subject">
                            <input type="hidden" name="subject_id" value="<?php echo (int) $subj['id']; ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                        </form>
                    </div>

                    <div class="mb-2">
                        <strong class="small text-muted">Chapters:</strong>
                        <?php if (empty($chapters_by_subject[$subj['id']])): ?>
                            <span class="text-muted small">None yet.</span>
                        <?php else: ?>
                            <?php foreach ($chapters_by_subject[$subj['id']] as $ch): ?>
                                <span class="badge bg-light text-dark border me-1">
                                    <?php echo htmlspecialchars($ch['name']); ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Delete this chapter?');">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="action" value="delete_chapter">
                                        <input type="hidden" name="chapter_id" value="<?php echo (int) $ch['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-link text-danger p-0 ms-1" title="Remove"><i class="bi bi-x-circle"></i></button>
                                    </form>
                                </span>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <form method="POST" class="row g-2">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="create_chapter">
                        <input type="hidden" name="subject_id" value="<?php echo (int) $subj['id']; ?>">
                        <div class="col-md-6">
                            <input type="text" name="name" class="form-control form-control-sm" placeholder="New chapter name" required>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-plus"></i> Add Chapter</button>
                        </div>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php
admin_layout_bottom();
$conn->close();
