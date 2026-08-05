<?php
/**
 * Admin: departments -- the top of the academic hierarchy
 * (Department > Semester > Subject > Chapter, see migration_tier5.sql).
 *
 * A department can have an HOD assigned (a user with role = 'hod'; see
 * admin/create_staff_account.php for how those accounts get created) --
 * hod/dashboard.php reads departments.hod_id to scope that HOD's view to
 * just their own department.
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

// If migration_tier5.sql hasn't been run yet, `departments` won't exist --
// fail with one clear, actionable message rather than a raw SQL error,
// since this whole page's job is managing that table.
try {
    $conn->query("SELECT 1 FROM departments LIMIT 1");
} catch (mysqli_sql_exception $e) {
    require_once __DIR__ . '/partials.php';
    admin_layout_top('Manage Departments', 'departments');
    echo '<div class="alert alert-warning">The academic hierarchy tables don\'t exist yet. Run <code>migration_tier5.sql</code> against this database, then reload this page.</div>';
    admin_layout_bottom();
    $conn->close();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';

    if ($action === 'create_department') {
        $name = trim($_POST['name'] ?? '');
        if ($name === '') {
            $error = 'Please provide a department name.';
        } else {
            $stmt = $conn->prepare("INSERT INTO departments (name) VALUES (?)");
            $stmt->bind_param('s', $name);
            if ($stmt->execute()) {
                log_audit_action($conn, $admin_id, $admin_name, 'create_department', "Created department \"{$name}\"");
                $success = "Department '{$name}' created.";
            } else {
                $error = 'Failed to create department: ' . $stmt->error;
            }
            $stmt->close();
        }
    } elseif ($action === 'assign_hod') {
        $department_id = filter_var($_POST['department_id'] ?? '', FILTER_VALIDATE_INT);
        $hod_id = filter_var($_POST['hod_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
        if ($department_id) {
            $stmt = $conn->prepare("UPDATE departments SET hod_id = ? WHERE id = ?");
            $stmt->bind_param('ii', $hod_id, $department_id);
            $stmt->execute();
            $stmt->close();
            log_audit_action($conn, $admin_id, $admin_name, 'assign_hod', "Set HOD for department id {$department_id}" . ($hod_id ? " to user id {$hod_id}" : ' to none'));
            $success = 'HOD assignment updated.';
        }
    } elseif ($action === 'delete_department') {
        $department_id = filter_var($_POST['department_id'] ?? '', FILTER_VALIDATE_INT);
        if ($department_id) {
            $stmt = $conn->prepare("DELETE FROM departments WHERE id = ?");
            $stmt->bind_param('i', $department_id);
            $stmt->execute();
            $stmt->close();
            log_audit_action($conn, $admin_id, $admin_name, 'delete_department', "Deleted department id {$department_id}");
            $success = 'Department deleted.';
        }
    }
}

$departments = $conn->query("
    SELECT d.id, d.name, d.hod_id, u.username AS hod_name,
           (SELECT COUNT(*) FROM subjects WHERE subjects.department_id = d.id) AS subject_count,
           (SELECT COUNT(*) FROM classes WHERE classes.department_id = d.id) AS class_count
    FROM departments d
    LEFT JOIN users u ON d.hod_id = u.id
    ORDER BY d.name
")->fetch_all(MYSQLI_ASSOC);

$hod_users = $conn->query("SELECT id, username FROM users WHERE role = 'hod' ORDER BY username")->fetch_all(MYSQLI_ASSOC);

require_once __DIR__ . '/partials.php';
admin_layout_top('Manage Departments', 'departments');
?>

<?php if ($success): ?>
    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-plus-circle"></i> Create a Department</div>
    <div class="card-body">
        <form method="POST" class="row g-2 align-items-end">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="create_department">
            <div class="col-md-8">
                <label class="form-label">Department Name</label>
                <input type="text" name="name" class="form-control" placeholder="e.g. Computer Science" required>
            </div>
            <div class="col-md-4 d-grid">
                <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Create Department</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><i class="bi bi-building"></i> Departments</div>
    <div class="card-body">
        <?php if (empty($departments)): ?>
            <div class="text-center text-muted py-4">
                <i class="bi bi-inbox" style="font-size: 2rem;"></i>
                <p class="mb-0 mt-2">No departments yet. Create one above.</p>
            </div>
        <?php else: ?>
            <?php foreach ($departments as $dept): ?>
                <div class="border rounded p-3 mb-3">
                    <div class="d-flex justify-content-between flex-wrap gap-2 align-items-center mb-2">
                        <div>
                            <strong><?php echo htmlspecialchars($dept['name']); ?></strong>
                            <span class="badge bg-secondary ms-2"><?php echo (int) $dept['subject_count']; ?> subject(s)</span>
                            <span class="badge bg-secondary"><?php echo (int) $dept['class_count']; ?> class(es)</span>
                        </div>
                        <div>
                            <a href="manage_subjects.php?department_id=<?php echo (int) $dept['id']; ?>" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-journal-bookmark"></i> Subjects
                            </a>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Delete this department? Subjects under it will also be removed.');">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="action" value="delete_department">
                                <input type="hidden" name="department_id" value="<?php echo (int) $dept['id']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                            </form>
                        </div>
                    </div>
                    <form method="POST" class="row g-2 align-items-end">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="assign_hod">
                        <input type="hidden" name="department_id" value="<?php echo (int) $dept['id']; ?>">
                        <div class="col-md-6">
                            <label class="form-label small text-muted">HOD</label>
                            <select name="hod_id" class="form-select form-select-sm">
                                <option value="">-- None --</option>
                                <?php foreach ($hod_users as $h): ?>
                                    <option value="<?php echo (int) $h['id']; ?>" <?php echo (int) $dept['hod_id'] === (int) $h['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($h['username']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-check-lg"></i> Save</button>
                        </div>
                        <?php if (empty($hod_users)): ?>
                            <div class="col-12"><span class="text-muted small">No HOD accounts exist yet -- <a href="create_staff_account.php">create one</a>.</span></div>
                        <?php endif; ?>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php
admin_layout_bottom();
$conn->close();
