<?php
/**
 * "Forgot password" request form.
 *
 * Previously there was no self-service password recovery at all -- a
 * locked-out student/teacher/parent needed an admin to manually reset
 * their password, which doesn't scale for a real school. This generates a
 * single-use, time-limited token (password_reset_tokens; only its SHA-256
 * hash is ever stored, same principle as password hashing itself) and
 * emails a reset link via includes/mailer.php.
 *
 * Deliberately shows the same "if that email exists..." message whether or
 * not the address is registered, so this can't be used to enumerate valid
 * accounts.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/mailer.php';

if (is_logged_in()) {
    header('Location: ' . dashboard_url_for_role($_SESSION['role']));
    exit;
}

$conn = db_connect();
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $email = trim($_POST['email'] ?? '');
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $stmt = $conn->prepare("SELECT id, username FROM users WHERE email = ?");
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($user) {
            $raw_token = bin2hex(random_bytes(32));
            $token_hash = hash('sha256', $raw_token);
            $expires_at = (new DateTime('+1 hour', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

            $insert_stmt = $conn->prepare("INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)");
            $insert_stmt->bind_param('iss', $user['id'], $token_hash, $expires_at);
            $insert_stmt->execute();
            $insert_stmt->close();

            $reset_link = SITE_URL . '/auth/reset_password.php?uid=' . $user['id'] . '&token=' . $raw_token;
            send_app_email(
                $email,
                'Reset your AES password',
                "Hi {$user['username']},\n\nSomeone (hopefully you) requested a password reset for your Automated Exam System account.\n\nReset link (valid for 1 hour): {$reset_link}\n\nIf you didn't request this, you can safely ignore this email."
            );
        }
    }

    $message = 'If that email address is registered, a password reset link has been sent.';
}

$conn->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <div class="login-container">
        <button class="back-btn" onclick="window.location.href='<?php echo SITE_URL; ?>/auth/login.php'">
            <i class="bi bi-arrow-left"></i>
        </button>

        <div class="login-card">
            <h2 class="login-title text-center">Forgot Password</h2>
            <div class="login-indicator text-center">We'll email you a reset link</div>

            <?php if ($message): ?>
                <div class="alert alert-success text-center" id="alertMessage"><?php echo htmlspecialchars($message); ?></div>
            <?php endif; ?>

            <form method="POST">
                <?php csrf_field(); ?>
                <div class="mb-3">
                    <label for="email" class="form-label">Email Address</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                        <input type="email" name="email" id="email" class="form-control" placeholder="Enter your account email" required>
                    </div>
                </div>
                <button type="submit" class="btn btn-login w-100">Send Reset Link</button>
            </form>
            <p class="text-center mt-3"><a href="<?php echo SITE_URL; ?>/auth/login.php" class="register-link">Back to Sign In</a></p>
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
