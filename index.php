<?php
require_once __DIR__ . '/config/config.php';
// This page renders its own full <html> document below, so it deliberately
// does not also include includes/header.php (see auth/login.php for why).
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AES - Automated Exam System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700&display=swap" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
    <style>
        /* Page-specific: index.php uses Poppins instead of the shared Segoe UI stack. */
        body { font-family: 'Poppins', sans-serif; }
    </style>
</head>
<body>
    <div class="overlay-logo">
        <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Background Logo">
    </div>

    <div class="hero-section">
        <a href="#" class="about-btn" id="aboutBtn">About</a>
        <div class="about-content" id="aboutContent">
            <button class="close-btn" id="closeAbout">×</button>
            <h3>About AES</h3>
            <p>Hi, I'm <strong>Rajesh Behera</strong>, the designer and developer of the Automated Exam System (AES). I'm passionate about creating tools that enhance education through technology.</p>
            <p>AES is a smart exam management system designed to simplify question creation, exam scheduling, and result tracking for teachers and students alike. It features automated question generation, timed exams, and secure user dashboards.</p>
            <p><strong>Technologies Used:</strong> PHP, MySQL, JavaScript, HTML5, CSS3 (Bootstrap 5), and a touch of creativity!</p>
            <p>Check out my work on <a href="https://github.com/r-ajeshbehera" target="_blank">GitHub</a>.</p>
        </div>

        <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Hero Logo" class="hero-logo">
        <h1 class="hero-title">Automated Exam System</h1>
        <p class="hero-subtitle">Elevate Your Exam Experience with Smart Technology</p>
        <div>
            <a href="auth/login.php" class="btn btn-login btn-custom">Login <br>(Registered user)</a>
            <a href="auth/register.php" class="btn btn-register btn-custom">Register <br>(New user)</a>
        </div>
        <ul class="feature-list">
            <li><i class="fas fa-check-circle"></i> Seamless Exam Creation & Management</li>
            <li><i class="fas fa-check-circle"></i> Timed Exams with Instant Results</li>
            <li><i class="fas fa-check-circle"></i> Intuitive Dashboards for All Users</li>
            <li><i class="fas fa-check-circle"></i> Secure & Modern Interface</li>
        </ul>
    </div>
    <div class="wave"></div>

    <?php if (isset($_GET['success'])): ?>
        <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($_GET['success']); ?></div>
    <?php endif; ?>
    <?php if (isset($_GET['error'])): ?>
        <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($_GET['error']); ?></div>
    <?php endif; ?>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const aboutBtn = document.getElementById('aboutBtn');
            const aboutContent = document.getElementById('aboutContent');
            const closeAbout = document.getElementById('closeAbout');

            aboutBtn.addEventListener('click', function(e) {
                e.preventDefault();
                aboutContent.classList.toggle('active');
            });

            closeAbout.addEventListener('click', function() {
                aboutContent.classList.remove('active');
            });

            document.addEventListener('click', function(e) {
                if (!aboutContent.contains(e.target) && !aboutBtn.contains(e.target)) {
                    aboutContent.classList.remove('active');
                }
            });

            // Flash-message auto-dismiss/toast styling is now handled
            // uniformly by assets/js/alerts.js (loaded above).
        });
    </script>
</body>
</html>
