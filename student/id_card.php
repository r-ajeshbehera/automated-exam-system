<?php
/**
 * Student: printable ID card, built from users + student_profiles
 * (migration_tier7.sql/migration_tier8.sql). Degrades gracefully to just
 * name/class if those tables/columns don't exist yet, same defensive
 * pattern as profile.php.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_student();

$conn = db_connect();
$student_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("
    SELECT u.username, u.profile_photo, c.name AS class_name
    FROM users u
    LEFT JOIN classes c ON u.class_id = c.id
    WHERE u.id = ?
");
$stmt->bind_param('i', $student_id);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$student) {
    $conn->close();
    header('Location: ' . SITE_URL . '/auth/login.php');
    exit;
}

$profile = [];
try {
    $sp_stmt = $conn->prepare("SELECT * FROM student_profiles WHERE user_id = ?");
    $sp_stmt->bind_param('i', $student_id);
    $sp_stmt->execute();
    $profile = $sp_stmt->get_result()->fetch_assoc() ?: [];
    $sp_stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('student/id_card.php: student_profiles unavailable (has migration_tier7.sql been run?): ' . $e->getMessage());
}

$conn->close();

$photo_url = !empty($student['profile_photo'])
    ? SITE_URL . '/' . $student['profile_photo']
    : 'https://ui-avatars.com/api/?name=' . urlencode($student['username']) . '&background=4f46e5&color=fff';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My ID Card - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <div class="no-print">
        <?php $page_header_title = 'My ID Card'; require __DIR__ . '/../includes/page_header.php'; ?>
    </div>

    <div class="container py-4">
        <div class="d-flex justify-content-between mb-3 no-print">
            <a href="dashboard.php" class="btn btn-outline-secondary btn-custom"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
            <button type="button" class="btn btn-primary btn-custom" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
        </div>

        <div class="id-card">
            <div class="id-card-header">
                <div class="org">Automated Exam System</div>
                <div class="doc-type">Student Identity Card</div>
            </div>
            <div class="id-card-body">
                <img src="<?php echo htmlspecialchars($photo_url); ?>" alt="" class="id-card-photo">
                <div class="id-card-fields">
                    <div class="name"><?php echo htmlspecialchars($student['username']); ?></div>
                    <dl>
                        <?php if (!empty($student['class_name'])): ?>
                            <dt>Class</dt><dd><?php echo htmlspecialchars($student['class_name']); ?></dd>
                        <?php endif; ?>
                        <?php if (!empty($profile['roll_number'])): ?>
                            <dt>Roll No.</dt><dd><?php echo htmlspecialchars($profile['roll_number']); ?></dd>
                        <?php endif; ?>
                        <?php if (!empty($profile['registration_number'])): ?>
                            <dt>Reg. No.</dt><dd><?php echo htmlspecialchars($profile['registration_number']); ?></dd>
                        <?php endif; ?>
                        <?php if (!empty($profile['batch'])): ?>
                            <dt>Batch</dt><dd><?php echo htmlspecialchars($profile['batch']); ?></dd>
                        <?php endif; ?>
                        <?php if (!empty($profile['blood_group'])): ?>
                            <dt>Blood Group</dt><dd><?php echo htmlspecialchars($profile['blood_group']); ?></dd>
                        <?php endif; ?>
                    </dl>
                </div>
            </div>
            <div class="id-card-footer">
                <?php if (!empty($profile['emergency_contact_name']) || !empty($profile['emergency_contact_phone'])): ?>
                    Emergency contact: <?php echo htmlspecialchars($profile['emergency_contact_name'] ?? ''); ?>
                    <?php if (!empty($profile['emergency_contact_phone'])): ?> — <?php echo htmlspecialchars($profile['emergency_contact_phone']); ?><?php endif; ?>
                <?php else: ?>
                    If found, please return to the school administration.
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php $footer_extra_class = 'no-print'; require_once __DIR__ . '/../includes/footer.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
