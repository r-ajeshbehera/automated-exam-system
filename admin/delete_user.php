<?php
/**
 * Admin: delete a user.
 *
 * Reached only via a CSRF-tokened link from manage_users.php. Enforces the
 * two guards server-side (never trust the UI to hide the button):
 *   1. An admin cannot delete their own account.
 *   2. The last remaining admin cannot be deleted (never lock everyone out).
 *
 * Deleting a user cascades to their exams/questions/submissions via the
 * ON DELETE CASCADE foreign keys already defined in setup.sql.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_admin();

csrf_verify($_GET['csrf_token'] ?? '');

$admin_id = (int) $_SESSION['user_id'];
$target_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$target_id) {
    header('Location: ' . SITE_URL . '/admin/manage_users.php?error=' . urlencode('Invalid user.'));
    exit;
}

if ($target_id === $admin_id) {
    header('Location: ' . SITE_URL . '/admin/manage_users.php?error=' . urlencode('You cannot delete your own account.'));
    exit;
}

$conn = db_connect();

// Look up the target's role first.
$stmt = $conn->prepare("SELECT username, role FROM users WHERE id = ?");
$stmt->bind_param('i', $target_id);
$stmt->execute();
$target = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$target) {
    $conn->close();
    header('Location: ' . SITE_URL . '/admin/manage_users.php?error=' . urlencode('User not found.'));
    exit;
}

// Guard: don't delete the final admin.
if ($target['role'] === 'admin') {
    $admin_count = (int) $conn->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetch_row()[0];
    if ($admin_count <= 1) {
        $conn->close();
        header('Location: ' . SITE_URL . '/admin/manage_users.php?error=' . urlencode('Cannot delete the only remaining administrator.'));
        exit;
    }
}

$stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
$stmt->bind_param('i', $target_id);
$stmt->execute();
$stmt->close();

$admin_name_stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
$admin_name_stmt->bind_param('i', $admin_id);
$admin_name_stmt->execute();
$admin_name = $admin_name_stmt->get_result()->fetch_assoc()['username'] ?? 'Admin';
$admin_name_stmt->close();
log_audit_action($conn, $admin_id, $admin_name, 'delete_user', "Deleted {$target['role']} \"{$target['username']}\" (id {$target_id})");

$conn->close();

$name = $target['username'];
header('Location: ' . SITE_URL . '/admin/manage_users.php?success=' . urlencode("Deleted user \"{$name}\"."));
exit;
