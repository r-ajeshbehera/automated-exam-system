<?php
/**
 * Admin: user management.
 *
 * Lists every account with search + role filter, and lets an admin delete
 * a user. Deletion is a plain link, so it carries a CSRF token and is
 * handled by delete_user.php (which re-checks the guards server-side);
 * this page only renders the list and the confirm prompt.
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

// Filters.
$role_filter = $_GET['role'] ?? '';
$search = trim($_GET['q'] ?? '');
$allowed_roles = ['super_admin', 'admin', 'hod', 'teacher', 'examiner', 'student', 'parent'];
if (!in_array($role_filter, $allowed_roles, true)) {
    $role_filter = '';
}

// Build the query with bound params (never string-concatenate user input).
$sql = "SELECT id, username, email, role, created_at FROM users WHERE 1=1";
$types = '';
$params = [];
if ($role_filter !== '') {
    $sql .= " AND role = ?";
    $types .= 's';
    $params[] = $role_filter;
}
if ($search !== '') {
    $sql .= " AND (username LIKE ? OR email LIKE ?)";
    $types .= 'ss';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
}
$sql .= " ORDER BY FIELD(role,'super_admin','admin','hod','teacher','examiner','student','parent'), username ASC";

$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$users = $stmt->get_result();

require_once __DIR__ . '/partials.php';
admin_layout_top('Manage Users', 'users');
?>

<?php if (isset($_GET['success'])): ?>
    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($_GET['success']); ?></div>
<?php endif; ?>
<?php if (isset($_GET['error'])): ?>
    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($_GET['error']); ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-header"><i class="bi bi-people"></i> Manage Users</div>
    <div class="card-body">
        <form method="GET" class="row g-2 mb-4">
            <div class="col-md-6">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" name="q" class="form-control" placeholder="Search username or email" value="<?php echo htmlspecialchars($search); ?>">
                </div>
            </div>
            <div class="col-md-4">
                <select name="role" class="form-select">
                    <option value="">All roles</option>
                    <?php foreach ($allowed_roles as $r): ?>
                        <option value="<?php echo $r; ?>" <?php echo $role_filter === $r ? 'selected' : ''; ?>><?php echo htmlspecialchars(role_display_label($r)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-grid">
                <button type="submit" class="btn btn-primary"><i class="bi bi-funnel"></i> Filter</button>
            </div>
        </form>

        <div class="text-end mb-3">
            <a href="create_staff_account.php" class="btn btn-sm btn-primary">
                <i class="bi bi-person-plus"></i> Create Staff Account
            </a>
            <a href="export_users.php?role=<?php echo urlencode($role_filter); ?>&q=<?php echo urlencode($search); ?>" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-file-earmark-spreadsheet"></i> Export CSV
            </a>
        </div>

        <?php if ($users->num_rows === 0): ?>
            <div class="text-center text-muted py-4">
                <i class="bi bi-inbox" style="font-size: 2rem;"></i>
                <p class="mb-0 mt-2">No users match your filters.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr><th>#</th><th>Username</th><th>Email</th><th>Role</th><th>Joined</th><th class="text-end">Action</th></tr>
                    </thead>
                    <tbody>
                        <?php $i = 1; while ($u = $users->fetch_assoc()):
                            $is_self = ((int) $u['id'] === $admin_id);
                        ?>
                            <tr>
                                <td><?php echo $i++; ?></td>
                                <td>
                                    <?php echo htmlspecialchars($u['username']); ?>
                                    <?php if ($is_self): ?><span class="badge bg-info">You</span><?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($u['email'] ?: '—'); ?></td>
                                <td><span class="role-pill role-<?php echo htmlspecialchars($u['role']); ?>"><?php echo htmlspecialchars(role_display_label($u['role'])); ?></span></td>
                                <td><?php echo $u['created_at'] ? date('M j, Y', strtotime($u['created_at'])) : '—'; ?></td>
                                <td class="text-end">
                                    <?php if ($is_self): ?>
                                        <button class="btn btn-sm btn-outline-secondary" disabled title="You can't delete your own account">
                                            <i class="bi bi-lock"></i> Protected
                                        </button>
                                    <?php else: ?>
                                        <a href="<?php echo SITE_URL; ?>/admin/delete_user.php?id=<?php echo (int) $u['id']; ?>&csrf_token=<?php echo urlencode(csrf_token()); ?>"
                                           class="btn btn-sm btn-danger"
                                           onclick="return confirm('Delete user \'<?php echo htmlspecialchars(addslashes($u['username'])); ?>\'? This also removes their exams, questions and submissions. This cannot be undone.');">
                                            <i class="bi bi-trash"></i> Delete
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php
admin_layout_bottom();
$stmt->close();
$conn->close();
