<?php
/**
 * Enable/disable TOTP two-factor authentication (migration_tier9.sql,
 * includes/totp.php). Scoped to staff roles (super_admin/admin/hod/
 * teacher/examiner) for this pass -- see README.md's "tenth pass" section
 * for why student/parent accounts aren't offered this yet.
 *
 * Enrollment flow: generate a secret (kept in session only, not yet
 * written to the DB) -> show it for manual entry into an authenticator
 * app -> require one correct code back before actually enabling it, so a
 * typo'd or unsaved secret can never lock the account holder out.
 * Disabling requires re-entering the account's password, since 2FA is a
 * security control and shouldn't be turned off by anyone who merely has an
 * active session (e.g. an unattended logged-in browser).
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/totp.php';

require_login();

$staff_roles = ['super_admin', 'admin', 'hod', 'teacher', 'examiner'];
if (!in_array($_SESSION['role'], $staff_roles, true)) {
    header('Location: ' . dashboard_url_for_role($_SESSION['role']) . '?error=' . urlencode('Two-factor authentication is currently available for staff accounts only.'));
    exit;
}

$conn = db_connect();
$user_id = (int) $_SESSION['user_id'];

$has_2fa_columns = true;
try {
    $conn->query("SELECT totp_enabled, totp_secret FROM users LIMIT 1");
} catch (mysqli_sql_exception $e) {
    $has_2fa_columns = false;
}

if (!$has_2fa_columns) {
    // dashboard_url_for_role(), not a bare 'dashboard.php' -- this page
    // lives at the project root, not inside a role subfolder, so
    // page_header.php's default relative back-link would 404.
    $page_header_back = dashboard_url_for_role($_SESSION['role']);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
        <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
    </head>
    <body>
        <?php $page_header_title = 'Two-Factor Authentication'; require __DIR__ . '/includes/page_header.php'; ?>
        <div class="container py-4">
            <div class="alert alert-warning">This feature needs <code>migration_tier9.sql</code> to be run against this database. Run it, then reload this page.</div>
        </div>
        <?php require_once __DIR__ . '/includes/footer.php'; ?>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
        <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    </body>
    </html>
    <?php
    $conn->close();
    exit;
}

$stmt = $conn->prepare("SELECT username, totp_enabled FROM users WHERE id = ?");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

$error = '';
$success = '';
$pending_secret = $_SESSION['pending_totp_secret'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';

    if ($action === 'start_setup' && empty($user['totp_enabled'])) {
        $pending_secret = totp_generate_secret();
        $_SESSION['pending_totp_secret'] = $pending_secret;
    } elseif ($action === 'confirm_setup' && empty($user['totp_enabled'])) {
        $secret = $_SESSION['pending_totp_secret'] ?? '';
        $code = trim($_POST['code'] ?? '');
        if ($secret && totp_verify($secret, $code)) {
            $upd = $conn->prepare("UPDATE users SET totp_secret = ?, totp_enabled = 1 WHERE id = ?");
            $upd->bind_param('si', $secret, $user_id);
            $upd->execute();
            $upd->close();
            unset($_SESSION['pending_totp_secret']);
            $pending_secret = null;
            $user['totp_enabled'] = 1;
            $success = 'Two-factor authentication is now enabled on your account.';
            log_audit_action($conn, $user_id, $user['username'], 'enable_2fa', '');
        } else {
            $error = "That code didn't match. Please try again.";
        }
    } elseif ($action === 'cancel_setup') {
        unset($_SESSION['pending_totp_secret']);
        $pending_secret = null;
    } elseif ($action === 'disable') {
        $password = $_POST['password'] ?? '';
        $pw_stmt = $conn->prepare("SELECT password FROM users WHERE id = ?");
        $pw_stmt->bind_param('i', $user_id);
        $pw_stmt->execute();
        $hash = $pw_stmt->get_result()->fetch_assoc()['password'] ?? '';
        $pw_stmt->close();
        if ($hash && password_verify($password, $hash)) {
            $upd = $conn->prepare("UPDATE users SET totp_secret = NULL, totp_enabled = 0 WHERE id = ?");
            $upd->bind_param('i', $user_id);
            $upd->execute();
            $upd->close();
            $user['totp_enabled'] = 0;
            $success = 'Two-factor authentication has been disabled.';
            log_audit_action($conn, $user_id, $user['username'], 'disable_2fa', '');
        } else {
            $error = 'Incorrect password.';
        }
    }
}

$conn->close();
// dashboard_url_for_role(), not a bare 'dashboard.php' -- this page lives at
// the project root, not inside a role subfolder, so page_header.php's
// default relative back-link would 404.
$page_header_back = dashboard_url_for_role($_SESSION['role']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Two-Factor Authentication - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <?php $page_header_title = 'Two-Factor Authentication'; require __DIR__ . '/includes/page_header.php'; ?>

    <div class="container py-4" style="max-width: 640px;">
        <?php if ($error): ?><div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>

        <div class="card">
            <div class="card-header"><i class="bi bi-shield-lock"></i> Two-Factor Authentication</div>
            <div class="card-body">
                <?php if (!empty($user['totp_enabled'])): ?>
                    <p><span class="badge bg-success mb-2"><i class="bi bi-check-circle"></i> Enabled</span></p>
                    <p class="text-muted">Your account requires a code from your authenticator app at login, in addition to your password.</p>
                    <form method="POST" onsubmit="return confirm('Disable two-factor authentication on this account?');">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="disable">
                        <div class="mb-3">
                            <label class="form-label">Confirm your password to disable</label>
                            <input type="password" name="password" class="form-control" required>
                        </div>
                        <button type="submit" class="btn btn-danger btn-custom">Disable 2FA</button>
                    </form>
                <?php elseif ($pending_secret): ?>
                    <p class="text-muted">Add this account to your authenticator app (Google Authenticator, Authy, 1Password, etc.) using <strong>manual entry</strong> -- enter the key below as a "time-based" key:</p>
                    <div class="mb-3">
                        <label class="form-label">Secret Key</label>
                        <input type="text" class="form-control text-center" style="letter-spacing: 2px; font-family: monospace;" value="<?php echo htmlspecialchars($pending_secret); ?>" readonly onclick="this.select();">
                        <div class="form-text">Account name: <?php echo htmlspecialchars($user['username']); ?> &middot; Issuer: AES &middot; Type: Time-based &middot; Digits: 6</div>
                    </div>
                    <form method="POST">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="confirm_setup">
                        <div class="mb-3">
                            <label class="form-label">Enter the 6-digit code your app is now showing</label>
                            <input type="text" name="code" class="form-control text-center" inputmode="numeric" maxlength="6" placeholder="000000" required autofocus>
                        </div>
                        <button type="submit" class="btn btn-primary btn-custom">Confirm and Enable</button>
                    </form>
                    <form method="POST" class="mt-2">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="cancel_setup">
                        <button type="submit" class="btn btn-outline-secondary btn-custom btn-sm">Cancel</button>
                    </form>
                <?php else: ?>
                    <p><span class="badge bg-secondary mb-2">Not enabled</span></p>
                    <p class="text-muted">Add an extra layer of security: after your password, you'll also need a 6-digit code from an authenticator app.</p>
                    <form method="POST">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="start_setup">
                        <button type="submit" class="btn btn-primary btn-custom"><i class="bi bi-shield-plus"></i> Enable 2FA</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
</body>
</html>
