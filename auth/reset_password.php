<?php
/**
 * Consume a password-reset token (see auth/forgot_password.php) and let
 * the user set a new password. The token is single-use (used_at is set the
 * moment it's consumed) and time-limited (expires_at, 1 hour from request).
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

$conn = db_connect();

$uid = filter_input(INPUT_GET, 'uid', FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'uid', FILTER_VALIDATE_INT);
$raw_token = $_GET['token'] ?? $_POST['token'] ?? '';
$error = '';
$success = '';

function find_valid_token(mysqli $conn, int $uid, string $raw_token): ?array {
    if (!$uid || $raw_token === '') {
        return null;
    }
    $token_hash = hash('sha256', $raw_token);
    $stmt = $conn->prepare("
        SELECT id FROM password_reset_tokens
        WHERE user_id = ? AND token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->bind_param('is', $uid, $token_hash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

$token_row = find_valid_token($conn, (int) $uid, (string) $raw_token);

if (!$token_row) {
    $error = 'This password reset link is invalid or has expired. Please request a new one.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (strlen($new_password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($new_password !== $confirm_password) {
        $error = 'Passwords do not match.';
    } else {
        $hash = password_hash($new_password, PASSWORD_DEFAULT);
        $update_stmt = $conn->prepare("UPDATE users SET password = ?, must_change_password = 0 WHERE id = ?");
        $update_stmt->bind_param('si', $hash, $uid);
        $update_stmt->execute();
        $update_stmt->close();

        $used_stmt = $conn->prepare("UPDATE password_reset_tokens SET used_at = UTC_TIMESTAMP() WHERE id = ?");
        $used_stmt->bind_param('i', $token_row['id']);
        $used_stmt->execute();
        $used_stmt->close();

        $conn->close();
        header('Location: ' . SITE_URL . '/auth/login.php?success=' . urlencode('Password reset. Please sign in with your new password.'));
        exit;
    }
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <div class="login-container">
        <div class="login-card">
            <h2 class="login-title text-center">Reset Password</h2>
            <div class="login-indicator text-center">Choose a new password</div>

            <?php if ($error): ?>
                <div class="alert alert-danger text-center" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
                <p class="text-center mt-3"><a href="<?php echo SITE_URL; ?>/auth/forgot_password.php" class="register-link">Request a new link</a></p>
            <?php else: ?>
                <form method="POST">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="uid" value="<?php echo (int) $uid; ?>">
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($raw_token); ?>">
                    <div class="mb-3">
                        <label for="new_password" class="form-label">New Password</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-lock"></i></span>
                            <input type="password" name="new_password" id="new_password" class="form-control" minlength="6" required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="confirm_password" class="form-label">Confirm New Password</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-lock"></i></span>
                            <input type="password" name="confirm_password" id="confirm_password" class="form-control" minlength="6" required>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-login w-100">Reset Password</button>
                </form>
            <?php endif; ?>
            <p class="text-center mt-3"><a href="<?php echo SITE_URL; ?>/auth/login.php" class="login-link">Back to Sign In</a></p>
        </div>
    </div>

    <footer class="footer">
        <div class="container text-center">
            <p class="footer-text mb-0">© <?php echo date('Y'); ?> AES | All Rights Reserved | Designed by <a href="https://github.com/r-ajeshbehera" target="_blank"><u>Rajesh Behera.</u></a></p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
</body>
</html>
