<?php
/**
 * Shared "Change Password" page, for any logged-in role.
 *
 * Reuses change_user_password() from includes/functions.php -- the same
 * function the inline password-change forms on the teacher/student
 * dashboards already call, so behavior (minimum length, mismatch check,
 * etc.) stays identical. This just gives every role, including admin
 * (which previously had no password-change UI at all), a real
 * /change_password.php URL, reachable from the header user menu.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();

$conn = db_connect();
$user_id = (int) $_SESSION['user_id'];
$role = $_SESSION['role'];
$forced = !empty($_GET['forced']) || !empty($_SESSION['must_change_password']);

$message = '';
$message_class = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $result = change_user_password(
        $conn,
        $user_id,
        $_POST['old_password'] ?? '',
        $_POST['new_password'] ?? '',
        $_POST['confirm_password'] ?? ''
    );
    $message = $result['message'];
    $message_class = $result['success'] ? 'alert-success' : 'alert-danger';

    if ($result['success'] && !empty($_SESSION['must_change_password'])) {
        $clear_stmt = $conn->prepare("UPDATE users SET must_change_password = 0 WHERE id = ?");
        $clear_stmt->bind_param('i', $user_id);
        $clear_stmt->execute();
        $clear_stmt->close();
        $_SESSION['must_change_password'] = false;
        $forced = false;

        $conn->close();
        header('Location: ' . dashboard_url_for_role($role) . '?success=' . urlencode('Password updated. Welcome!'));
        exit;
    }
}

$conn->close();
$dashboard_url = dashboard_url_for_role($role);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <nav class="navbar navbar-expand-lg">
        <div class="container-fluid">
            <a class="navbar-brand" href="<?php echo $forced ? '#' : $dashboard_url; ?>">AES &mdash; Change Password</a>
            <?php if (!$forced): ?>
                <div class="ms-auto">
                    <a href="<?php echo SITE_URL; ?>/profile.php" class="nav-link"><i class="bi bi-person-circle"></i> My Profile</a>
                </div>
            <?php endif; ?>
        </div>
    </nav>

    <div class="container py-4">
        <div class="row justify-content-center">
            <div class="col-md-5">
                <h2 class="mb-4"><i class="bi bi-key"></i> Change Password</h2>

                <?php if ($forced): ?>
                    <div class="alert alert-warning">
                        <i class="bi bi-shield-lock"></i> For security, you must set your own password before continuing. Use the temporary password you were given as your "Current Password".
                    </div>
                <?php endif; ?>

                <?php if ($message): ?>
                    <div class="alert <?php echo $message_class; ?>" id="alertMessage"><?php echo htmlspecialchars($message); ?></div>
                <?php endif; ?>

                <div class="card">
                    <div class="card-body p-4">
                        <form method="POST" class="profile-form">
                            <?php csrf_field(); ?>
                            <div class="mb-3">
                                <label for="old_password" class="form-label">Current Password</label>
                                <input type="password" name="old_password" id="old_password" class="form-control" placeholder="Enter current password" required>
                            </div>
                            <div class="mb-3">
                                <label for="new_password" class="form-label">New Password</label>
                                <input type="password" name="new_password" id="new_password" class="form-control" placeholder="Enter new password" minlength="6" required>
                            </div>
                            <div class="mb-3">
                                <label for="confirm_password" class="form-label">Confirm New Password</label>
                                <input type="password" name="confirm_password" id="confirm_password" class="form-control" placeholder="Confirm new password" minlength="6" required>
                            </div>
                            <button type="submit" class="btn btn-primary btn-custom w-100"><i class="bi bi-key"></i> Update Password</button>
                        </form>
                        <?php if (!$forced): ?>
                            <a href="<?php echo $dashboard_url; ?>" class="btn btn-outline-secondary btn-custom w-100 mt-2"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
</body>
</html>
