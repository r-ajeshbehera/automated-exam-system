<?php
/**
 * Admin: create a staff account (HOD, Examiner, Teacher, or -- for a
 * super_admin only -- another Admin/Super Admin).
 *
 * Before this page existed there was no UI path to create anything but a
 * student (roster import), parent (manage_parents.php), or the original
 * seed.php admin account -- teacher accounts could only self-register via
 * the public auth/register.php. That's fine for a student/teacher signing
 * themselves up, but the new HOD/Examiner roles (and additional admins)
 * are staff-provisioned, not self-service, the same way 'admin' never was.
 *
 * Same temp-password + must_change_password + email pattern as
 * admin/manage_parents.php's create_parent action.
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

// A plain admin can create hod/examiner/teacher accounts. Only a
// super_admin (or an admin explicitly granted the create_admins
// permission) can create another admin/super_admin -- see user_can() in
// includes/auth.php and the role_permissions seed in migration_tier4.sql.
$can_create_admins = is_super_admin() || user_can($conn, $_SESSION['role'], 'create_admins');
$creatable_roles = $can_create_admins
    ? ['hod', 'examiner', 'teacher', 'admin', 'super_admin']
    : ['hod', 'examiner', 'teacher'];
$error = '';
$success = '';
$new_credentials = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $email = trim($_POST['email'] ?? '');
    $username_hint = trim($_POST['username'] ?? '') ?: (explode('@', $email)[0] ?? 'staff');
    $role = $_POST['role'] ?? '';

    if (!in_array($role, $creatable_roles, true)) {
        $error = 'Invalid or not-permitted role selected.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please provide a valid email address.';
    } else {
        $dup_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $dup_stmt->bind_param('s', $email);
        $dup_stmt->execute();
        if ($dup_stmt->get_result()->fetch_assoc()) {
            $error = 'That email is already registered.';
        }
        $dup_stmt->close();
    }

    if (!$error) {
        $base = strtolower(preg_replace('/[^a-z0-9._-]/i', '', $username_hint)) ?: 'staff';
        $username = $base;
        $suffix = 1;
        while (true) {
            $check = $conn->prepare("SELECT id FROM users WHERE username = ?");
            $check->bind_param('s', $username);
            $check->execute();
            if (!$check->get_result()->fetch_assoc()) {
                $check->close();
                break;
            }
            $check->close();
            $suffix++;
            $username = $base . $suffix;
        }

        $chars = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $temp_password = '';
        for ($i = 0; $i < 10; $i++) {
            $temp_password .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $hash = password_hash($temp_password, PASSWORD_DEFAULT);

        $insert_stmt = $conn->prepare("
            INSERT INTO users (username, password, role, email, must_change_password)
            VALUES (?, ?, ?, ?, 1)
        ");
        $insert_stmt->bind_param('ssss', $username, $hash, $role, $email);
        if ($insert_stmt->execute()) {
            $role_label = role_display_label($role);
            send_app_email(
                $email,
                'Your AES staff account',
                "A {$role_label} account has been created for you on the Automated Exam System.\n\nUsername: {$username}\nTemporary password: {$temp_password}\n\nYou'll be asked to set your own password the first time you log in."
            );
            log_audit_action($conn, $admin_id, $admin_name, 'create_staff_account', "Created {$role} account \"{$username}\" ({$email})");
            $new_credentials = ['username' => $username, 'password' => $temp_password, 'email' => $email, 'role' => $role];
            $success = "{$role_label} account created for {$email}.";
        } else {
            $error = 'Failed to create account: ' . $insert_stmt->error;
        }
        $insert_stmt->close();
    }
}

require_once __DIR__ . '/partials.php';
admin_layout_top('Create Staff Account', 'users');
?>

<?php if ($error): ?>
    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>
<?php if ($success): ?>
    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>

<?php if ($new_credentials): ?>
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-key"></i> New Account Credentials</div>
        <div class="card-body">
            <p class="mb-1">Share these with the new account holder -- they won't be shown again, and were also emailed to them.</p>
            <p class="mb-1"><strong>Username:</strong> <?php echo htmlspecialchars($new_credentials['username']); ?></p>
            <p class="mb-1"><strong>Temporary password:</strong> <code><?php echo htmlspecialchars($new_credentials['password']); ?></code></p>
            <p class="mb-0"><strong>Role:</strong> <?php echo htmlspecialchars(role_display_label($new_credentials['role'])); ?></p>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-header"><i class="bi bi-person-plus"></i> Create Staff Account</div>
    <div class="card-body">
        <?php if (!$can_create_admins): ?>
            <p class="text-muted small">You can create HOD, Examiner, and Teacher accounts. Creating another Admin account requires Super Admin.</p>
        <?php endif; ?>
        <form method="POST" class="row g-3">
            <?php csrf_field(); ?>
            <div class="col-md-6">
                <label for="email" class="form-label">Email</label>
                <input type="email" name="email" id="email" class="form-control" required>
            </div>
            <div class="col-md-6">
                <label for="username" class="form-label">Preferred username (optional)</label>
                <input type="text" name="username" id="username" class="form-control" placeholder="Defaults to the part before @ in the email">
            </div>
            <div class="col-md-6">
                <label for="role" class="form-label">Role</label>
                <select name="role" id="role" class="form-select" required>
                    <?php foreach ($creatable_roles as $r): ?>
                        <option value="<?php echo $r; ?>"><?php echo htmlspecialchars(role_display_label($r)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle"></i> Create Account</button>
                <a href="manage_users.php" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
admin_layout_bottom();
$conn->close();
?>
