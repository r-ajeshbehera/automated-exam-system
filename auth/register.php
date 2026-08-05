<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
// This page renders its own full <html> document below, so it deliberately
// does not also include includes/header.php (see auth/login.php for why).

if (is_logged_in()) {
    header('Location: ' . SITE_URL . (is_teacher() ? '/teacher/dashboard.php' : '/student/dashboard.php'));
    exit;
}

$conn = db_connect();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $username = trim(htmlspecialchars($_POST['username'] ?? ''));
    $raw_password = $_POST['password'] ?? '';
    $role = in_array($_POST['role'] ?? '', ['teacher', 'student'], true) ? $_POST['role'] : null;

    if ($username === '' || $raw_password === '') {
        $error = 'Username and password are required';
    } elseif (strlen($raw_password) < 6) {
        $error = 'Password must be at least 6 characters long';
    } elseif (!$role) {
        $error = 'Invalid role selected';
    } else {
        $password = password_hash($raw_password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("INSERT INTO users (username, password, role) VALUES (?, ?, ?)");
        $stmt->bind_param('sss', $username, $password, $role);

        try {
            $stmt->execute();
            header('Location: ' . SITE_URL . '/auth/login.php?success=Registration+successful,+please+login');
            exit;
        } catch (mysqli_sql_exception $e) {
            $error = 'Username already exists';
        }
        $stmt->close();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <div class="register-container">
        <button class="back-btn" onclick="goBack()">
            <i class="bi bi-arrow-left"></i>
        </button>

        <div class="register-card">
            <h2 class="register-title text-center">Join Us</h2>
            <div class="register-indicator text-center">Register Here</div>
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
                        <input type="text" name="username" id="username" class="form-control" placeholder="Choose a username" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-lock"></i></span>
                        <input type="password" name="password" id="password" class="form-control" placeholder="Create a password (min 6 characters)" minlength="6" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="role" class="form-label">Role</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person-badge"></i></span>
                        <select name="role" id="role" class="form-select" required>
                            <option value="" disabled selected>I am a...</option>
                            <option value="teacher">Teacher</option>
                            <option value="student">Student</option>
                        </select>
                    </div>
                </div>
                <button type="submit" class="btn btn-register w-100">Sign Up</button>
            </form>
            <p class="text-center mt-3">Already a member? <a href="<?php echo SITE_URL; ?>/auth/login.php" class="login-link">Sign In</a></p>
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
            window.location.href = '<?php echo SITE_URL; ?>/auth/login.php';
        }
    </script>
</body>
</html>
