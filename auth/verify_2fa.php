<?php
/**
 * Second login step for an account with 2FA enabled (2fa_setup.php,
 * migration_tier9.sql). Reached only via auth/login.php stashing
 * $_SESSION['2fa_pending_user_id'] after a correct password -- nothing
 * privileged (role, permissions) is granted until the code here checks
 * out, so this page can't be used to skip the password step.
 *
 * Same session-based throttle pattern as the password step itself
 * (auth/login.php): 5 wrong codes locks this out for 5 minutes.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/totp.php';

if (is_logged_in()) {
    header('Location: ' . dashboard_url_for_role($_SESSION['role']));
    exit;
}

if (empty($_SESSION['2fa_pending_user_id'])) {
    header('Location: ' . SITE_URL . '/auth/login.php');
    exit;
}

$conn = db_connect();
$pending_user_id = (int) $_SESSION['2fa_pending_user_id'];
$error = '';

define('TOTP_MAX_ATTEMPTS', 5);
define('TOTP_LOCKOUT_SECONDS', 300);

if (isset($_GET['cancel'])) {
    unset($_SESSION['2fa_pending_user_id'], $_SESSION['totp_attempts'], $_SESSION['totp_lockout_until']);
    header('Location: ' . SITE_URL . '/auth/login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $locked_out = isset($_SESSION['totp_lockout_until']) && time() < $_SESSION['totp_lockout_until'];
    if ($locked_out) {
        $wait_minutes = (int) ceil(($_SESSION['totp_lockout_until'] - time()) / 60);
        $error = "Too many failed codes. Please try again in {$wait_minutes} minute(s).";
    } else {
        $code = trim($_POST['code'] ?? '');
        $stmt = $conn->prepare("SELECT id, role, must_change_password, totp_secret, totp_enabled FROM users WHERE id = ?");
        $stmt->bind_param('i', $pending_user_id);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($user && !empty($user['totp_enabled']) && !empty($user['totp_secret']) && totp_verify($user['totp_secret'], $code)) {
            unset($_SESSION['2fa_pending_user_id'], $_SESSION['totp_attempts'], $_SESSION['totp_lockout_until']);
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['must_change_password'] = !empty($user['must_change_password']);
            if ($_SESSION['must_change_password']) {
                header('Location: ' . SITE_URL . '/change_password.php?forced=1');
            } else {
                header('Location: ' . dashboard_url_for_role($user['role']) . '?success=' . urlencode('Logged in successfully'));
            }
            exit;
        } else {
            $_SESSION['totp_attempts'] = ($_SESSION['totp_attempts'] ?? 0) + 1;
            if ($_SESSION['totp_attempts'] >= TOTP_MAX_ATTEMPTS) {
                $_SESSION['totp_lockout_until'] = time() + TOTP_LOCKOUT_SECONDS;
                $_SESSION['totp_attempts'] = 0;
                $error = 'Too many failed codes. Please try again in ' . (int) ceil(TOTP_LOCKOUT_SECONDS / 60) . ' minute(s).';
            } else {
                $error = 'Invalid code. Please try again.';
            }
        }
    }
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Two-Factor Verification - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <div class="login-container">
        <div class="login-card">
            <h2 class="login-title text-center">Two-Factor Verification</h2>
            <div class="login-indicator text-center">Enter the 6-digit code from your authenticator app</div>
            <?php if ($error): ?>
                <div class="alert alert-danger text-center" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>
            <form method="POST">
                <?php csrf_field(); ?>
                <div class="mb-3">
                    <label for="code" class="form-label">Authentication Code</label>
                    <input type="text" name="code" id="code" class="form-control text-center" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" placeholder="000000" required autofocus>
                </div>
                <button type="submit" class="btn btn-login w-100">Verify</button>
            </form>
            <p class="text-center mt-3"><a href="verify_2fa.php?cancel=1" class="register-link">Cancel and go back to login</a></p>
        </div>
    </div>

    <footer class="footer">
        <div class="container text-center">
            <p class="footer-text mb-0">© <?php echo date('Y'); ?> AES | All Rights Reserved</p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
</body>
</html>
