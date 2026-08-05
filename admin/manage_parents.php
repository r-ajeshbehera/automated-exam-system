<?php
/**
 * Admin: parent/guardian accounts.
 *
 * The single most-requested feature once a school actually adopts a
 * system like this (per ROADMAP.md). A parent account is read-only --
 * parent/dashboard.php and parent/view_child_result.php only ever SELECT,
 * never let a parent touch an exam or a grade. Linking is many-to-many
 * (parent_student_links) so a parent with two kids, or a student with two
 * registered guardians, both work without any schema change.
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
$success = '';
$new_credentials = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';

    if ($action === 'create_parent') {
        $email = trim($_POST['email'] ?? '');
        $username_hint = trim($_POST['username'] ?? '') ?: (explode('@', $email)[0] ?? 'parent');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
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
            $base = strtolower(preg_replace('/[^a-z0-9._-]/i', '', $username_hint)) ?: 'parent';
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
                VALUES (?, ?, 'parent', ?, 1)
            ");
            $insert_stmt->bind_param('sss', $username, $hash, $email);
            if ($insert_stmt->execute()) {
                send_app_email(
                    $email,
                    'Your AES parent account',
                    "A parent/guardian account has been created for you on the Automated Exam System.\n\nUsername: {$username}\nTemporary password: {$temp_password}\n\nYou'll be asked to set your own password the first time you log in."
                );
                log_audit_action($conn, $admin_id, $admin_name, 'create_parent', "Created parent account \"{$username}\" ({$email})");
                $new_credentials = ['username' => $username, 'password' => $temp_password, 'email' => $email];
                $success = "Parent account created for {$email}.";
            } else {
                $error = 'Failed to create parent account: ' . $insert_stmt->error;
            }
            $insert_stmt->close();
        }
    } elseif ($action === 'link_student') {
        $parent_id = filter_var($_POST['parent_id'] ?? '', FILTER_VALIDATE_INT);
        $student_username = trim($_POST['student_username'] ?? '');

        $student_stmt = $conn->prepare("SELECT id FROM users WHERE username = ? AND role = 'student'");
        $student_stmt->bind_param('s', $student_username);
        $student_stmt->execute();
        $student = $student_stmt->get_result()->fetch_assoc();
        $student_stmt->close();

        if (!$parent_id || !$student) {
            $error = 'Please choose a parent and a valid student username.';
        } else {
            $link_stmt = $conn->prepare("INSERT IGNORE INTO parent_student_links (parent_id, student_id) VALUES (?, ?)");
            $link_stmt->bind_param('ii', $parent_id, $student['id']);
            $link_stmt->execute();
            $link_stmt->close();

            notify_user(
                $conn,
                (int) $student['id'],
                'parent_linked',
                'A parent/guardian account was linked to your results.'
            );
            log_audit_action($conn, $admin_id, $admin_name, 'link_parent_student', "Linked parent id {$parent_id} to student \"{$student_username}\"");
            $success = 'Student linked to parent account.';
        }
    } elseif ($action === 'unlink_student') {
        $parent_id = filter_var($_POST['parent_id'] ?? '', FILTER_VALIDATE_INT);
        $student_id = filter_var($_POST['student_id'] ?? '', FILTER_VALIDATE_INT);
        if ($parent_id && $student_id) {
            $stmt = $conn->prepare("DELETE FROM parent_student_links WHERE parent_id = ? AND student_id = ?");
            $stmt->bind_param('ii', $parent_id, $student_id);
            $stmt->execute();
            $stmt->close();
            log_audit_action($conn, $admin_id, $admin_name, 'unlink_parent_student', "Unlinked parent id {$parent_id} from student id {$student_id}");
            $success = 'Link removed.';
        }
    }
}

$parents = $conn->query("SELECT id, username, email FROM users WHERE role = 'parent' ORDER BY username")->fetch_all(MYSQLI_ASSOC);

$links_by_parent = [];
$link_result = $conn->query("
    SELECT psl.parent_id, u.id AS student_id, u.username
    FROM parent_student_links psl
    JOIN users u ON psl.student_id = u.id
    ORDER BY u.username
");
while ($row = $link_result->fetch_assoc()) {
    $links_by_parent[$row['parent_id']][] = $row;
}

require_once __DIR__ . '/partials.php';
admin_layout_top('Parent Accounts', 'parents');
?>

<?php if ($success): ?>
    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<?php if ($new_credentials): ?>
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-clipboard-check"></i> New Parent Credentials (shown once)</div>
        <div class="card-body">
            <table class="table table-sm mb-0">
                <tr><th>Username</th><td><?php echo htmlspecialchars($new_credentials['username']); ?></td></tr>
                <tr><th>Temp Password</th><td><code><?php echo htmlspecialchars($new_credentials['password']); ?></code></td></tr>
                <tr><th>Email</th><td><?php echo htmlspecialchars($new_credentials['email']); ?></td></tr>
            </table>
        </div>
    </div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-person-plus"></i> Create a Parent Account</div>
    <div class="card-body">
        <form method="POST" class="row g-2 align-items-end">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="create_parent">
            <div class="col-md-5">
                <label class="form-label">Email</label>
                <input type="email" name="email" class="form-control" required>
            </div>
            <div class="col-md-4">
                <label class="form-label">Username (optional)</label>
                <input type="text" name="username" class="form-control" placeholder="auto-generated if blank">
            </div>
            <div class="col-md-3 d-grid">
                <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Create</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><i class="bi bi-person-hearts"></i> Parent Accounts &amp; Linked Students</div>
    <div class="card-body">
        <?php if (empty($parents)): ?>
            <div class="text-center text-muted py-4">
                <i class="bi bi-inbox" style="font-size: 2rem;"></i>
                <p class="mb-0 mt-2">No parent accounts yet. Create one above.</p>
            </div>
        <?php else: ?>
            <?php foreach ($parents as $parent): ?>
                <div class="border rounded p-3 mb-3">
                    <div class="mb-2">
                        <strong><?php echo htmlspecialchars($parent['username']); ?></strong>
                        <span class="text-muted"> &middot; <?php echo htmlspecialchars($parent['email'] ?: '—'); ?></span>
                    </div>

                    <div class="mb-2">
                        <strong class="small text-muted">Linked students:</strong>
                        <?php if (empty($links_by_parent[$parent['id']])): ?>
                            <span class="text-muted small">None yet.</span>
                        <?php else: ?>
                            <?php foreach ($links_by_parent[$parent['id']] as $link): ?>
                                <span class="badge bg-light text-dark border me-1">
                                    <?php echo htmlspecialchars($link['username']); ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Remove this link?');">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="action" value="unlink_student">
                                        <input type="hidden" name="parent_id" value="<?php echo (int) $parent['id']; ?>">
                                        <input type="hidden" name="student_id" value="<?php echo (int) $link['student_id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-link text-danger p-0 ms-1" title="Remove"><i class="bi bi-x-circle"></i></button>
                                    </form>
                                </span>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <form method="POST" class="row g-2">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="link_student">
                        <input type="hidden" name="parent_id" value="<?php echo (int) $parent['id']; ?>">
                        <div class="col-md-6">
                            <input type="text" name="student_username" class="form-control form-control-sm" placeholder="Student username" required>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-link-45deg"></i> Link Student</button>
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
