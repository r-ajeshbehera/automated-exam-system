<?php
/**
 * Admin: classes/sections.
 *
 * The biggest structural gap flagged in ROADMAP.md Tier 1 -- exams and
 * students weren't scoped to anything, so every student saw every exam on
 * the platform forever. A class here is deliberately minimal (name +
 * academic year); students are enrolled via users.class_id (see
 * manage_class_roster.php for the roster/CSV-import side of this), and
 * teachers are linked via class_teachers so teacher/create_exam.php can
 * offer "which of my classes is this exam for" instead of every teacher
 * being able to target every class.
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';

    if ($action === 'create_class') {
        $name = trim($_POST['name'] ?? '');
        $academic_year = trim($_POST['academic_year'] ?? '') ?: null;
        $department_id = filter_var($_POST['department_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
        $semester_id = filter_var($_POST['semester_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
        if ($name === '') {
            $error = 'Please provide a class name.';
        } else {
            // department_id/semester_id only exist once migration_tier5.sql
            // has been run; fall back to the plain insert (same as before
            // that migration existed) if it hasn't, rather than fatally
            // erroring on an "Unknown column".
            try {
                $stmt = $conn->prepare("INSERT INTO classes (name, academic_year, department_id, semester_id, created_by) VALUES (?, ?, ?, ?, ?)");
                $stmt->bind_param('ssiii', $name, $academic_year, $department_id, $semester_id, $admin_id);
                $stmt->execute();
            } catch (mysqli_sql_exception $e) {
                error_log('manage_classes.php: department_id/semester_id unavailable (has migration_tier5.sql been run?): ' . $e->getMessage());
                $stmt = $conn->prepare("INSERT INTO classes (name, academic_year, created_by) VALUES (?, ?, ?)");
                $stmt->bind_param('ssi', $name, $academic_year, $admin_id);
                $stmt->execute();
            }
            if ($stmt->affected_rows > 0) {
                log_audit_action($conn, $admin_id, $admin_name, 'create_class', "Created class \"{$name}\"");
                $success = "Class '{$name}' created.";
            } else {
                $error = 'Failed to create class: ' . $stmt->error;
            }
            $stmt->close();
        }
    } elseif ($action === 'assign_teacher') {
        $class_id = filter_var($_POST['class_id'] ?? '', FILTER_VALIDATE_INT);
        $teacher_id = filter_var($_POST['teacher_id'] ?? '', FILTER_VALIDATE_INT);
        if ($class_id && $teacher_id) {
            $stmt = $conn->prepare("INSERT IGNORE INTO class_teachers (class_id, teacher_id) VALUES (?, ?)");
            $stmt->bind_param('ii', $class_id, $teacher_id);
            $stmt->execute();
            $stmt->close();
            log_audit_action($conn, $admin_id, $admin_name, 'assign_teacher', "Assigned teacher id {$teacher_id} to class id {$class_id}");
            $success = 'Teacher assigned to class.';
        } else {
            $error = 'Please choose both a class and a teacher.';
        }
    } elseif ($action === 'unassign_teacher') {
        $class_id = filter_var($_POST['class_id'] ?? '', FILTER_VALIDATE_INT);
        $teacher_id = filter_var($_POST['teacher_id'] ?? '', FILTER_VALIDATE_INT);
        if ($class_id && $teacher_id) {
            $stmt = $conn->prepare("DELETE FROM class_teachers WHERE class_id = ? AND teacher_id = ?");
            $stmt->bind_param('ii', $class_id, $teacher_id);
            $stmt->execute();
            $stmt->close();
            log_audit_action($conn, $admin_id, $admin_name, 'unassign_teacher', "Removed teacher id {$teacher_id} from class id {$class_id}");
            $success = 'Teacher removed from class.';
        }
    }
}

$classes = $conn->query("
    SELECT c.id, c.name, c.academic_year, c.created_at,
           (SELECT COUNT(*) FROM users WHERE users.class_id = c.id AND users.role = 'student') AS student_count
    FROM classes c
    ORDER BY c.name
")->fetch_all(MYSQLI_ASSOC);

$teachers_by_class = [];
$ct_result = $conn->query("
    SELECT ct.class_id, u.id AS teacher_id, u.username
    FROM class_teachers ct
    JOIN users u ON ct.teacher_id = u.id
    ORDER BY u.username
");
while ($row = $ct_result->fetch_assoc()) {
    $teachers_by_class[$row['class_id']][] = $row;
}

$all_teachers = $conn->query("SELECT id, username FROM users WHERE role = 'teacher' ORDER BY username")->fetch_all(MYSQLI_ASSOC);

// Optional -- only populated once migration_tier5.sql has been run.
$departments = [];
$semesters = [];
try {
    $departments = $conn->query("SELECT id, name FROM departments ORDER BY name")->fetch_all(MYSQLI_ASSOC);
    $semesters = $conn->query("SELECT id, name FROM semesters ORDER BY sort_order")->fetch_all(MYSQLI_ASSOC);
} catch (mysqli_sql_exception $e) {
    error_log('manage_classes.php: academic hierarchy tables unavailable (has migration_tier5.sql been run?): ' . $e->getMessage());
}

require_once __DIR__ . '/partials.php';
admin_layout_top('Manage Classes', 'classes');
?>

<?php if ($success): ?>
    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-plus-circle"></i> Create a Class</div>
    <div class="card-body">
        <form method="POST" class="row g-2 align-items-end">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="create_class">
            <div class="col-md-5">
                <label class="form-label">Class Name</label>
                <input type="text" name="name" class="form-control" placeholder="e.g. Grade 10 - A" required>
            </div>
            <div class="col-md-4">
                <label class="form-label">Academic Year (optional)</label>
                <input type="text" name="academic_year" class="form-control" placeholder="e.g. 2026-2027">
            </div>
            <?php if (!empty($departments)): ?>
                <div class="col-md-4">
                    <label class="form-label">Department (optional)</label>
                    <select name="department_id" class="form-select">
                        <option value="">-- None --</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?php echo (int) $d['id']; ?>"><?php echo htmlspecialchars($d['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Semester (optional)</label>
                    <select name="semester_id" class="form-select">
                        <option value="">-- None --</option>
                        <?php foreach ($semesters as $s): ?>
                            <option value="<?php echo (int) $s['id']; ?>"><?php echo htmlspecialchars($s['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-md-3 d-grid">
                <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Create Class</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><i class="bi bi-building"></i> Classes</div>
    <div class="card-body">
        <?php if (empty($classes)): ?>
            <div class="text-center text-muted py-4">
                <i class="bi bi-inbox" style="font-size: 2rem;"></i>
                <p class="mb-0 mt-2">No classes yet. Create one above.</p>
            </div>
        <?php else: ?>
            <?php foreach ($classes as $class): ?>
                <div class="border rounded p-3 mb-3">
                    <div class="d-flex justify-content-between flex-wrap gap-2 align-items-center mb-2">
                        <div>
                            <strong><?php echo htmlspecialchars($class['name']); ?></strong>
                            <?php if ($class['academic_year']): ?><span class="text-muted"> &middot; <?php echo htmlspecialchars($class['academic_year']); ?></span><?php endif; ?>
                            <span class="badge bg-secondary ms-2"><?php echo (int) $class['student_count']; ?> student(s)</span>
                        </div>
                        <a href="manage_class_roster.php?class_id=<?php echo (int) $class['id']; ?>" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-people"></i> Manage Roster
                        </a>
                    </div>

                    <div class="mb-2">
                        <strong class="small text-muted">Teachers:</strong>
                        <?php if (empty($teachers_by_class[$class['id']])): ?>
                            <span class="text-muted small">None assigned yet.</span>
                        <?php else: ?>
                            <?php foreach ($teachers_by_class[$class['id']] as $t): ?>
                                <span class="badge bg-light text-dark border me-1">
                                    <?php echo htmlspecialchars($t['username']); ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Remove this teacher from the class?');">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="action" value="unassign_teacher">
                                        <input type="hidden" name="class_id" value="<?php echo (int) $class['id']; ?>">
                                        <input type="hidden" name="teacher_id" value="<?php echo (int) $t['teacher_id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-link text-danger p-0 ms-1" title="Remove"><i class="bi bi-x-circle"></i></button>
                                    </form>
                                </span>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <form method="POST" class="row g-2">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="assign_teacher">
                        <input type="hidden" name="class_id" value="<?php echo (int) $class['id']; ?>">
                        <div class="col-md-6">
                            <select name="teacher_id" class="form-select form-select-sm" required>
                                <option value="" disabled selected>Assign a teacher...</option>
                                <?php foreach ($all_teachers as $t): ?>
                                    <option value="<?php echo (int) $t['id']; ?>"><?php echo htmlspecialchars($t['username']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-plus"></i> Assign</button>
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
