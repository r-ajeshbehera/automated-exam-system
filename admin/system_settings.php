<?php
/**
 * Admin: system settings (migration_tier9.sql) + a one-click database
 * backup download.
 *
 * Deliberately scoped to a handful of settings that are actually wired
 * into real behavior, rather than every piece of site branding text
 * (site name in every page <title>, email templates, report cards,
 * certificates, etc.) -- see README.md's "tenth pass" section for why:
 *   - maintenance_mode: blocks student/teacher/hod/examiner/parent logins
 *     with a friendly message (auth/login.php). Admin/Super Admin can
 *     always still log in, so enabling this can't lock every admin out.
 *   - default_pass_percentage: seeds the default value on
 *     teacher/create_exam.php's "Pass Percentage" field.
 *   - site_name / support_email: shown on this page and available to any
 *     future page via get_setting() -- not yet threaded into every
 *     template, since that's a much bigger, purely-cosmetic change.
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
$admin_name = $stmt->get_result()->fetch_assoc()['username'] ?? 'Administrator';
$_SESSION['admin_name'] = $admin_name;
$stmt->close();

$error = '';
$success = $_GET['success'] ?? '';

try {
    $conn->query("SELECT 1 FROM settings LIMIT 1");
    $has_settings_table = true;
} catch (mysqli_sql_exception $e) {
    $has_settings_table = false;
}

if (!$has_settings_table) {
    require_once __DIR__ . '/partials.php';
    admin_layout_top('System Settings', 'settings');
    echo '<div class="alert alert-warning">The settings table doesn\'t exist yet. Run <code>migration_tier9.sql</code> against this database, then reload this page.</div>';
    admin_layout_bottom();
    $conn->close();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';

    if ($action === 'save_settings') {
        $site_name = trim($_POST['site_name'] ?? '') ?: 'Automated Exam System';
        $support_email = trim($_POST['support_email'] ?? '');
        $maintenance_mode = isset($_POST['maintenance_mode']) ? '1' : '0';
        $default_pass_percentage = filter_input(INPUT_POST, 'default_pass_percentage', FILTER_VALIDATE_INT);
        if ($default_pass_percentage === false || $default_pass_percentage === null || $default_pass_percentage < 0 || $default_pass_percentage > 100) {
            $default_pass_percentage = 40;
        }
        if ($support_email !== '' && !filter_var($support_email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please provide a valid support email, or leave it blank.';
        } else {
            set_setting($conn, 'site_name', $site_name);
            set_setting($conn, 'support_email', $support_email);
            set_setting($conn, 'maintenance_mode', $maintenance_mode);
            set_setting($conn, 'default_pass_percentage', (string) $default_pass_percentage);
            log_audit_action($conn, $admin_id, $admin_name, 'update_settings', "maintenance_mode={$maintenance_mode}, default_pass_percentage={$default_pass_percentage}");
            $success = 'Settings saved.';
        }
    }
}

$site_name = get_setting($conn, 'site_name', 'Automated Exam System');
$support_email = get_setting($conn, 'support_email', '');
$maintenance_mode = get_setting($conn, 'maintenance_mode', '0') === '1';
$default_pass_percentage = (int) get_setting($conn, 'default_pass_percentage', '40');

require_once __DIR__ . '/partials.php';
admin_layout_top('System Settings', 'settings');
?>

<?php if ($error): ?><div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-gear"></i> Site Settings</div>
    <div class="card-body">
        <form method="POST">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="save_settings">
            <div class="mb-3">
                <label class="form-label">Site Name</label>
                <input type="text" name="site_name" class="form-control" value="<?php echo htmlspecialchars($site_name); ?>">
            </div>
            <div class="mb-3">
                <label class="form-label">Support Email</label>
                <input type="email" name="support_email" class="form-control" value="<?php echo htmlspecialchars($support_email); ?>" placeholder="e.g. support@yourschool.edu">
            </div>
            <div class="mb-3">
                <label class="form-label">Default Pass Percentage</label>
                <input type="number" name="default_pass_percentage" class="form-control" min="0" max="100" value="<?php echo $default_pass_percentage; ?>">
                <div class="form-text">Pre-fills the "Pass Percentage" field when a teacher creates a new exam.</div>
            </div>
            <div class="form-check mb-3">
                <input type="checkbox" name="maintenance_mode" id="maintenance_mode" class="form-check-input" <?php echo $maintenance_mode ? 'checked' : ''; ?>>
                <label class="form-check-label" for="maintenance_mode">Maintenance mode</label>
                <div class="form-text">Blocks student/teacher/HOD/examiner/parent logins with a friendly message. Admin and Super Admin accounts can always still log in.</div>
            </div>
            <button type="submit" class="btn btn-primary btn-custom">Save Settings</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><i class="bi bi-hdd"></i> Database Backup</div>
    <div class="card-body">
        <p class="text-muted">Downloads a full logical backup (every table's data as SQL <code>INSERT</code> statements) that can be restored with the same <code>mysql</code> command used for the migration files. No server-side scheduling -- run this whenever you want a snapshot.</p>
        <a href="backup_database.php" class="btn btn-outline-primary btn-custom"><i class="bi bi-download"></i> Download Backup (.sql)</a>
    </div>
</div>

<?php
admin_layout_bottom();
$conn->close();
