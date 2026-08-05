<?php
/**
 * Shared "My Profile" page, for any logged-in role (admin/teacher/student).
 *
 * Admin previously had no way at all to set an email or profile photo --
 * only teacher/student dashboards had an inline profile-edit form. Rather
 * than duplicate that form a third time inside admin/partials.php, this is
 * one page that works for all three roles off the shared users table and
 * the existing handle_profile_photo_upload() helper. It's additive: the
 * inline profile editors already on the teacher/student dashboards are
 * untouched and still work exactly as before -- this just gives every
 * role a real, bookmarkable /profile.php URL too, reachable from the new
 * header user menu (includes/user_menu.php).
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();

$conn = db_connect();
$user_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT username, email, role, profile_photo, created_at FROM users WHERE id = ?");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    $conn->close();
    header('Location: ' . SITE_URL . '/auth/login.php');
    exit;
}

$error = '';
$success = '';

// Extended, role-specific profile fields (migration_tier7.sql). Wrapped in
// try/catch so a database that hasn't had that migration run yet still
// loads this page fine -- just without these extra fields, same
// defensive pattern used throughout the app for optional schema.
$student_profile = null;
$teacher_profile = null;
$has_tier7_fields = true;
$departments_list = [];
try {
    if ($user['role'] === 'student') {
        $sp_stmt = $conn->prepare("SELECT * FROM student_profiles WHERE user_id = ?");
        $sp_stmt->bind_param('i', $user_id);
        $sp_stmt->execute();
        $student_profile = $sp_stmt->get_result()->fetch_assoc() ?: [];
        $sp_stmt->close();
    } elseif ($user['role'] === 'teacher') {
        $tp_stmt = $conn->prepare("SELECT * FROM teacher_profiles WHERE user_id = ?");
        $tp_stmt->bind_param('i', $user_id);
        $tp_stmt->execute();
        $teacher_profile = $tp_stmt->get_result()->fetch_assoc() ?: [];
        $tp_stmt->close();
        $departments_list = $conn->query("SELECT id, name FROM departments ORDER BY name")->fetch_all(MYSQLI_ASSOC);
    }
} catch (mysqli_sql_exception $e) {
    error_log('profile.php: student_profiles/teacher_profiles unavailable (has migration_tier7.sql been run?): ' . $e->getMessage());
    $has_tier7_fields = false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');

    $new_email = trim($_POST['email'] ?? '');
    $upload_ok = true;
    $new_profile_photo = $user['profile_photo'];

    if ($new_email !== '' && !filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email format.';
        $upload_ok = false;
    }

    if ($upload_ok) {
        $upload = handle_profile_photo_upload($_FILES['profile_photo'] ?? null, "user_{$user_id}", $user['profile_photo']);
        if (!$upload['ok']) {
            $error = $upload['message'];
            $upload_ok = false;
        } else {
            $new_profile_photo = $upload['path'];
        }
    }

    if ($upload_ok) {
        $update_stmt = $conn->prepare("UPDATE users SET email = ?, profile_photo = ? WHERE id = ?");
        $update_stmt->bind_param('ssi', $new_email, $new_profile_photo, $user_id);
        if ($update_stmt->execute()) {
            $success = 'Profile updated successfully!';
            $user['email'] = $new_email;
            $user['profile_photo'] = $new_profile_photo;
            if ($user['role'] === 'admin') {
                $_SESSION['admin_name'] = $user['username'];
            }

            // Extended role-specific fields (migration_tier7.sql). Note
            // current_status/employee_id are deliberately NOT editable
            // here -- current_status is an institution-controlled state
            // (active/graduated/suspended), and employee_id is an
            // institution-assigned identifier; both would be admin-set in
            // a future admin UI, not self-service.
            if ($has_tier7_fields && $user['role'] === 'student') {
                $roll_number = trim($_POST['roll_number'] ?? '') ?: null;
                $registration_number = trim($_POST['registration_number'] ?? '') ?: null;
                $batch = trim($_POST['batch'] ?? '') ?: null;
                $admission_year = filter_input(INPUT_POST, 'admission_year', FILTER_VALIDATE_INT) ?: null;
                $gender = in_array($_POST['gender'] ?? '', ['male', 'female', 'other', 'prefer_not_to_say'], true) ? $_POST['gender'] : null;
                $phone = trim($_POST['phone'] ?? '') ?: null;
                $guardian_name = trim($_POST['guardian_name'] ?? '') ?: null;
                $guardian_phone = trim($_POST['guardian_phone'] ?? '') ?: null;
                $blood_group = trim($_POST['blood_group'] ?? '') ?: null;
                $emergency_contact_name = trim($_POST['emergency_contact_name'] ?? '') ?: null;
                $emergency_contact_phone = trim($_POST['emergency_contact_phone'] ?? '') ?: null;

                // blood_group/emergency_contact_* are migration_tier8.sql
                // columns (newer than the rest of student_profiles, tier7)
                // -- try the full upsert first, fall back to the tier7-only
                // column list if they don't exist yet.
                try {
                    $sp_upsert = $conn->prepare("
                        INSERT INTO student_profiles (user_id, roll_number, registration_number, batch, admission_year, gender, phone, guardian_name, guardian_phone, blood_group, emergency_contact_name, emergency_contact_phone)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE roll_number = VALUES(roll_number), registration_number = VALUES(registration_number),
                            batch = VALUES(batch), admission_year = VALUES(admission_year), gender = VALUES(gender),
                            phone = VALUES(phone), guardian_name = VALUES(guardian_name), guardian_phone = VALUES(guardian_phone),
                            blood_group = VALUES(blood_group), emergency_contact_name = VALUES(emergency_contact_name), emergency_contact_phone = VALUES(emergency_contact_phone)
                    ");
                    $sp_upsert->bind_param('isssisssssss', $user_id, $roll_number, $registration_number, $batch, $admission_year, $gender, $phone, $guardian_name, $guardian_phone, $blood_group, $emergency_contact_name, $emergency_contact_phone);
                    $sp_upsert->execute();
                    $sp_upsert->close();
                } catch (mysqli_sql_exception $e) {
                    error_log('profile.php: student_profiles blood_group/emergency_contact columns unavailable (has migration_tier8.sql been run?): ' . $e->getMessage());
                    $sp_upsert = $conn->prepare("
                        INSERT INTO student_profiles (user_id, roll_number, registration_number, batch, admission_year, gender, phone, guardian_name, guardian_phone)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE roll_number = VALUES(roll_number), registration_number = VALUES(registration_number),
                            batch = VALUES(batch), admission_year = VALUES(admission_year), gender = VALUES(gender),
                            phone = VALUES(phone), guardian_name = VALUES(guardian_name), guardian_phone = VALUES(guardian_phone)
                    ");
                    $sp_upsert->bind_param('isssissss', $user_id, $roll_number, $registration_number, $batch, $admission_year, $gender, $phone, $guardian_name, $guardian_phone);
                    $sp_upsert->execute();
                    $sp_upsert->close();
                }
                $student_profile = compact('roll_number', 'registration_number', 'batch', 'admission_year', 'gender', 'phone', 'guardian_name', 'guardian_phone', 'blood_group', 'emergency_contact_name', 'emergency_contact_phone') + ($student_profile ?: []);
            } elseif ($has_tier7_fields && $user['role'] === 'teacher') {
                $designation = trim($_POST['designation'] ?? '') ?: null;
                $office_hours = trim($_POST['office_hours'] ?? '') ?: null;
                $phone = trim($_POST['phone'] ?? '') ?: null;
                $department_id = filter_var($_POST['department_id'] ?? '', FILTER_VALIDATE_INT) ?: null;

                $tp_upsert = $conn->prepare("
                    INSERT INTO teacher_profiles (user_id, designation, office_hours, phone, department_id)
                    VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE designation = VALUES(designation), office_hours = VALUES(office_hours),
                        phone = VALUES(phone), department_id = VALUES(department_id)
                ");
                $tp_upsert->bind_param('isssi', $user_id, $designation, $office_hours, $phone, $department_id);
                $tp_upsert->execute();
                $tp_upsert->close();
                $teacher_profile = compact('designation', 'office_hours', 'phone', 'department_id') + ($teacher_profile ?: []);
            }
        } else {
            $error = 'Failed to update profile. Please try again.';
        }
        $update_stmt->close();
    }
}

$conn->close();

$photo_url = $user['profile_photo'] ? SITE_URL . '/' . $user['profile_photo'] : 'https://ui-avatars.com/api/?name=' . urlencode($user['username']) . '&background=4f46e5&color=fff&size=128';
$dashboard_url = dashboard_url_for_role($user['role']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <nav class="navbar navbar-expand-lg">
        <div class="container-fluid">
            <a class="navbar-brand" href="<?php echo $dashboard_url; ?>">AES &mdash; My Profile</a>
            <div class="ms-auto">
                <a href="<?php echo $dashboard_url; ?>" class="nav-link"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
            </div>
        </div>
    </nav>

    <div class="container py-4">
        <div class="row justify-content-center">
            <div class="col-md-6">
                <h2 class="mb-4"><i class="bi bi-person-circle"></i> My Profile</h2>

                <?php if ($error): ?>
                    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
                <?php endif; ?>
                <?php if ($success): ?>
                    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div>
                <?php endif; ?>

                <div class="card">
                    <div class="card-body p-4">
                        <div class="text-center mb-4">
                            <img src="<?php echo htmlspecialchars($photo_url); ?>" class="profile-photo-preview" alt="Profile photo" style="display:block;margin:0 auto;">
                            <span class="role-pill role-<?php echo htmlspecialchars($user['role']); ?> mt-2 d-inline-block"><?php echo htmlspecialchars(role_display_label($user['role'])); ?></span>
                        </div>
                        <form method="POST" enctype="multipart/form-data" class="profile-form">
                            <?php csrf_field(); ?>
                            <div class="mb-3">
                                <label class="form-label">Username</label>
                                <input type="text" class="form-control" value="<?php echo htmlspecialchars($user['username']); ?>" disabled>
                                <div class="form-text">Username cannot be changed.</div>
                            </div>
                            <div class="mb-3">
                                <label for="email" class="form-label">Email</label>
                                <input type="email" name="email" id="email" class="form-control" value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" placeholder="Enter email">
                            </div>
                            <div class="mb-3">
                                <label for="profile_photo" class="form-label">Profile Photo</label>
                                <input type="file" name="profile_photo" id="profile_photo" class="form-control" accept="image/jpeg,image/png">
                                <div class="form-text">JPG or PNG, up to 2MB.</div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Member Since</label>
                                <input type="text" class="form-control" value="<?php echo $user['created_at'] ? date('F j, Y', strtotime($user['created_at'])) : 'Unknown'; ?>" disabled>
                            </div>

                            <?php if ($has_tier7_fields && $user['role'] === 'student'): ?>
                                <hr>
                                <h5 class="mb-3">Student Details</h5>
                                <div class="row g-3 mb-3">
                                    <div class="col-md-6">
                                        <label class="form-label">Roll Number</label>
                                        <input type="text" name="roll_number" class="form-control" value="<?php echo htmlspecialchars($student_profile['roll_number'] ?? ''); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Registration Number</label>
                                        <input type="text" name="registration_number" class="form-control" value="<?php echo htmlspecialchars($student_profile['registration_number'] ?? ''); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Batch</label>
                                        <input type="text" name="batch" class="form-control" placeholder="e.g. 2023-2027" value="<?php echo htmlspecialchars($student_profile['batch'] ?? ''); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Admission Year</label>
                                        <input type="number" name="admission_year" class="form-control" min="2000" max="2100" value="<?php echo htmlspecialchars((string) ($student_profile['admission_year'] ?? '')); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Gender</label>
                                        <select name="gender" class="form-select">
                                            <option value="">-- Prefer not to say --</option>
                                            <?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other'] as $val => $label): ?>
                                                <option value="<?php echo $val; ?>" <?php echo ($student_profile['gender'] ?? '') === $val ? 'selected' : ''; ?>><?php echo $label; ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Phone</label>
                                        <input type="text" name="phone" class="form-control" value="<?php echo htmlspecialchars($student_profile['phone'] ?? ''); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Guardian Name</label>
                                        <input type="text" name="guardian_name" class="form-control" value="<?php echo htmlspecialchars($student_profile['guardian_name'] ?? ''); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Guardian Phone</label>
                                        <input type="text" name="guardian_phone" class="form-control" value="<?php echo htmlspecialchars($student_profile['guardian_phone'] ?? ''); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Blood Group</label>
                                        <select name="blood_group" class="form-select">
                                            <option value="">-- Not set --</option>
                                            <?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $bg): ?>
                                                <option value="<?php echo $bg; ?>" <?php echo ($student_profile['blood_group'] ?? '') === $bg ? 'selected' : ''; ?>><?php echo $bg; ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Emergency Contact Name</label>
                                        <input type="text" name="emergency_contact_name" class="form-control" value="<?php echo htmlspecialchars($student_profile['emergency_contact_name'] ?? ''); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Emergency Contact Phone</label>
                                        <input type="text" name="emergency_contact_phone" class="form-control" value="<?php echo htmlspecialchars($student_profile['emergency_contact_phone'] ?? ''); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Status</label>
                                        <input type="text" class="form-control" value="<?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $student_profile['current_status'] ?? 'active'))); ?>" disabled>
                                        <div class="form-text">Set by the school administration.</div>
                                    </div>
                                </div>
                            <?php elseif ($has_tier7_fields && $user['role'] === 'teacher'): ?>
                                <hr>
                                <h5 class="mb-3">Teacher Details</h5>
                                <div class="row g-3 mb-3">
                                    <div class="col-md-6">
                                        <label class="form-label">Employee ID</label>
                                        <input type="text" class="form-control" value="<?php echo htmlspecialchars($teacher_profile['employee_id'] ?? 'Not set'); ?>" disabled>
                                        <div class="form-text">Set by the school administration.</div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Department</label>
                                        <select name="department_id" class="form-select">
                                            <option value="">-- None --</option>
                                            <?php foreach ($departments_list as $d): ?>
                                                <option value="<?php echo (int) $d['id']; ?>" <?php echo (int) ($teacher_profile['department_id'] ?? 0) === (int) $d['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($d['name']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Designation</label>
                                        <input type="text" name="designation" class="form-control" placeholder="e.g. Assistant Professor" value="<?php echo htmlspecialchars($teacher_profile['designation'] ?? ''); ?>">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Phone</label>
                                        <input type="text" name="phone" class="form-control" value="<?php echo htmlspecialchars($teacher_profile['phone'] ?? ''); ?>">
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label">Office Hours</label>
                                        <input type="text" name="office_hours" class="form-control" placeholder="e.g. Mon/Wed 2-4pm" value="<?php echo htmlspecialchars($teacher_profile['office_hours'] ?? ''); ?>">
                                    </div>
                                </div>
                            <?php endif; ?>

                            <button type="submit" class="btn btn-primary btn-custom w-100"><i class="bi bi-save"></i> Save Changes</button>
                        </form>
                        <a href="<?php echo SITE_URL; ?>/change_password.php" class="btn btn-outline-secondary btn-custom w-100 mt-2"><i class="bi bi-key"></i> Change Password</a>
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
