<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
// Note: this page renders its own full <html> document below, so it
// deliberately does NOT also include includes/header.php (which renders a
// second, separate <html> document). The original code included both,
// producing two nested <!DOCTYPE html> documents in one response.

if (is_logged_in()) {
    header('Location: ' . dashboard_url_for_role($_SESSION['role']));
    exit;
}

$conn = db_connect();
$error = '';

// Simple session-based login throttle: after LOGIN_MAX_ATTEMPTS failures in
// a row, lock out further attempts (from that browser session) for
// LOGIN_LOCKOUT_SECONDS. This has no database schema requirement and
// resets if the visitor clears cookies, so it isn't a substitute for
// server/network-level rate limiting -- but it stops the cheapest,
// scriptable password-guessing attempts, which the app had zero
// protection against before.
define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_SECONDS', 300);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $locked_out = isset($_SESSION['login_lockout_until']) && time() < $_SESSION['login_lockout_until'];

    if ($locked_out) {
        $wait_minutes = (int) ceil(($_SESSION['login_lockout_until'] - time()) / 60);
        $error = "Too many failed login attempts. Please try again in {$wait_minutes} minute(s).";
    } else {
        $username = filter_input(INPUT_POST, 'username', FILTER_SANITIZE_SPECIAL_CHARS);
        $password = $_POST['password'] ?? '';

        $stmt = $conn->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($user && password_verify($password, $user['password']) && !in_array($user['role'], ['admin', 'super_admin'], true) && get_setting($conn, 'maintenance_mode', '0') === '1') {
            // Maintenance mode (migration_tier9.sql, admin/system_settings.php):
            // blocks every role except admin/super_admin from logging in, with
            // a friendly message instead of the generic "invalid credentials"
            // error -- correct credentials, just not allowed in right now.
            $error = 'The site is temporarily down for maintenance. Please try again shortly.';
        } elseif ($user && password_verify($password, $user['password'])) {
            unset($_SESSION['login_attempts'], $_SESSION['login_lockout_until']);
            // Regenerate the session ID on privilege change to prevent session fixation.
            session_regenerate_id(true);

            // 2FA (migration_tier9.sql, 2fa_setup.php): if this account has
            // it enabled, credentials alone aren't enough yet -- stash a
            // *pending* id (nothing privileged like role is set) and hand
            // off to auth/verify_2fa.php, which completes the login the
            // same way this branch used to, only after the code checks out.
            if (!empty($user['totp_enabled'])) {
                $_SESSION['2fa_pending_user_id'] = $user['id'];
                header('Location: ' . SITE_URL . '/auth/verify_2fa.php');
                exit;
            }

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
            $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
            if ($_SESSION['login_attempts'] >= LOGIN_MAX_ATTEMPTS) {
                $_SESSION['login_lockout_until'] = time() + LOGIN_LOCKOUT_SECONDS;
                $_SESSION['login_attempts'] = 0;
                $error = 'Too many failed login attempts. Please try again in ' . (int) ceil(LOGIN_LOCKOUT_SECONDS / 60) . ' minute(s).';
            } else {
                $error = 'Invalid username or password';
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <div class="login-container">
        <button class="back-btn" onclick="goBack()">
            <i class="bi bi-arrow-left"></i>
        </button>

        <div class="login-card">
            <h2 class="login-title text-center">Welcome Back</h2>
            <div class="login-indicator text-center">Login Here</div>
            <?php if ($error): ?>
                <div class="alert alert-danger text-center" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>
            <?php if (isset($_GET['success'])): ?>
                <div class="alert alert-success text-center" id="alertMessage"><?php echo htmlspecialchars($_GET['success']); ?></div>
            <?php endif; ?>
            <form method="POST">
                <?php csrf_field(); ?>
                <div class="mb-3">
                    <label for="username" class="form-label">Username</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person"></i></span>
                        <input type="text" name="username" id="username" class="form-control" placeholder="Enter your username" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-lock"></i></span>
                        <input type="password" name="password" id="password" class="form-control" placeholder="Enter your password" required>
                    </div>
                </div>
                <button type="submit" class="btn btn-login w-100">Sign In</button>
            </form>
            <p class="text-center mt-3"><a href="<?php echo SITE_URL; ?>/auth/forgot_password.php" class="register-link">Forgot your password?</a></p>
            <p class="text-center mt-2">New here? <a href="<?php echo SITE_URL; ?>/auth/register.php" class="register-link">Create an Account</a></p>
        </div>
    </div>

    <footer class="footer">
        <div class="container text-center">
            <p class="footer-text mb-0">© <?php echo date('Y'); ?> AES | All Rights Reserved | Designed by <a href="https://github.com/r-ajeshbehera" target="_blank"><u>Rajesh Behera.</u></a></p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    <script>
        function goBack() {
            window.location.href = '<?php echo SITE_URL; ?>/index.php';
        }
    </script>
</body>
</html>
