<?php
/**
 * Admin: a single class's student roster, including bulk CSV import.
 *
 * CSV format: a header row followed by one student per row, with columns
 * `email` (required) and optionally `username` (auto-derived from the
 * email's local part, de-duplicated with a numeric suffix, if omitted).
 * Each imported student gets a random generated password and
 * must_change_password = 1, so they're forced to set their own password
 * the first time they log in -- nobody wants to hand-create 40 accounts
 * one at a time, but nobody should be handed a permanent admin-chosen
 * password either. Credentials are shown once on this page immediately
 * after import (never persisted in plaintext) and, best-effort, emailed to
 * the student if their row had a usable address.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/xlsx_reader.php';

require_admin();

$conn = db_connect();
$admin_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
$stmt->bind_param('i', $admin_id);
$stmt->execute();
$_SESSION['admin_name'] = $stmt->get_result()->fetch_assoc()['username'] ?? 'Administrator';
$stmt->close();

$class_id = filter_input(INPUT_GET, 'class_id', FILTER_VALIDATE_INT);
if (!$class_id) {
    header('Location: manage_classes.php?error=' . urlencode('Invalid class.'));
    exit;
}

$class_stmt = $conn->prepare("SELECT id, name, academic_year FROM classes WHERE id = ?");
$class_stmt->bind_param('i', $class_id);
$class_stmt->execute();
$class = $class_stmt->get_result()->fetch_assoc();
$class_stmt->close();

if (!$class) {
    header('Location: manage_classes.php?error=' . urlencode('Class not found.'));
    exit;
}

$error = '';
$success = '';
$import_results = [];

/** Turn "jane.doe@example.com" into a candidate username, unique against `users`. */
function generate_unique_username(mysqli $conn, string $base): string {
    $base = strtolower(preg_replace('/[^a-z0-9._-]/i', '', $base));
    $base = $base !== '' ? $base : 'student';
    $candidate = $base;
    $suffix = 1;
    while (true) {
        $stmt = $conn->prepare("SELECT id FROM users WHERE username = ?");
        $stmt->bind_param('s', $candidate);
        $stmt->execute();
        $exists = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$exists) {
            return $candidate;
        }
        $suffix++;
        $candidate = $base . $suffix;
    }
}

function generate_temp_password(): string {
    // Avoid visually ambiguous characters (0/O, 1/l/I) since this is
    // handed to a student to type in by hand.
    $chars = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $password = '';
    for ($i = 0; $i < 10; $i++) {
        $password .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $password;
}

/**
 * Shared row-processing loop for both CSV and .xlsx bulk import -- same
 * account-creation logic either way, the only difference is how the rows
 * got turned into plain string arrays before reaching here.
 *
 * $header: lowercased, trimmed column names from the first row.
 * $dataRows: every subsequent row, as arrays of cell strings.
 */
function import_roster_rows(mysqli $conn, int $classId, array $header, array $dataRows): array {
    $import_results = [];
    $email_idx = array_search('email', $header, true);
    $username_idx = array_search('username', $header, true);

    if ($email_idx === false) {
        return ['error' => 'The file must have an "email" column.'];
    }

    $row_num = 1;
    foreach ($dataRows as $row) {
        $row_num++;
        if (empty($row) || !array_filter($row, function ($c) { return trim((string) $c) !== ''; })) {
            continue; // skip genuinely blank rows
        }
        $email = trim((string) ($row[$email_idx] ?? ''));
        if ($email === '') {
            continue;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $import_results[] = ['row' => $row_num, 'ok' => false, 'message' => "Invalid email: {$email}"];
            continue;
        }

        $dup_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $dup_stmt->bind_param('s', $email);
        $dup_stmt->execute();
        if ($dup_stmt->get_result()->fetch_assoc()) {
            $dup_stmt->close();
            $import_results[] = ['row' => $row_num, 'ok' => false, 'message' => "Email already registered: {$email}"];
            continue;
        }
        $dup_stmt->close();

        $username_hint = ($username_idx !== false && !empty($row[$username_idx]))
            ? trim((string) $row[$username_idx])
            : explode('@', $email)[0];
        $username = generate_unique_username($conn, $username_hint);
        $temp_password = generate_temp_password();
        $hash = password_hash($temp_password, PASSWORD_DEFAULT);

        $insert_stmt = $conn->prepare("
            INSERT INTO users (username, password, role, email, class_id, must_change_password)
            VALUES (?, ?, 'student', ?, ?, 1)
        ");
        $insert_stmt->bind_param('sssi', $username, $hash, $email, $classId);

        if ($insert_stmt->execute()) {
            send_app_email(
                $email,
                'Your AES student account',
                "An account has been created for you on the Automated Exam System.\n\nUsername: {$username}\nTemporary password: {$temp_password}\n\nYou'll be asked to set your own password the first time you log in."
            );
            $import_results[] = [
                'row' => $row_num, 'ok' => true,
                'username' => $username, 'email' => $email, 'password' => $temp_password,
            ];
        } else {
            $import_results[] = ['row' => $row_num, 'ok' => false, 'message' => 'Database error: ' . $insert_stmt->error];
        }
        $insert_stmt->close();
    }

    return $import_results;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';

    if ($action === 'import_csv') {
        if (empty($_FILES['csv_file']['tmp_name']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            $error = 'Please choose a CSV or .xlsx file to upload.';
        } else {
            $tmp_path = $_FILES['csv_file']['tmp_name'];
            $original_name = $_FILES['csv_file']['name'] ?? '';
            $ext = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

            $header = null;
            $data_rows = [];

            if ($ext === 'xlsx') {
                try {
                    $all_rows = read_xlsx_rows($tmp_path);
                } catch (RuntimeException $e) {
                    $all_rows = null;
                    $error = "Could not read that .xlsx file: " . $e->getMessage();
                }
                if ($all_rows !== null) {
                    if (empty($all_rows)) {
                        $error = 'The .xlsx file appears to be empty.';
                    } else {
                        $header = array_map(function ($h) { return strtolower(trim((string) $h)); }, array_shift($all_rows));
                        $data_rows = $all_rows;
                    }
                }
            } else {
                // Default to CSV for .csv or anything else -- fgetcsv on a
                // non-CSV file just yields no useful header/rows, caught by
                // the "must have an email column" / "appears empty" checks
                // below, same as an actually-empty CSV would be.
                $handle = fopen($tmp_path, 'r');
                if (!$handle) {
                    $error = 'Could not read the uploaded file.';
                } else {
                    $csv_header = fgetcsv($handle);
                    if (!$csv_header) {
                        $error = 'The CSV file appears to be empty.';
                    } else {
                        $header = array_map(function ($h) { return strtolower(trim($h)); }, $csv_header);
                        while (($row = fgetcsv($handle)) !== false) {
                            $data_rows[] = $row;
                        }
                    }
                    fclose($handle);
                }
            }

            if ($header !== null) {
                $result = import_roster_rows($conn, $class_id, $header, $data_rows);
                if (isset($result['error'])) {
                    $error = $result['error'];
                } else {
                    $import_results = $result;
                    $ok_count = count(array_filter($import_results, function ($r) { return $r['ok']; }));
                    $success = "Imported {$ok_count} student(s).";
                }
            }
        }
    } elseif ($action === 'add_single') {
        $email = trim($_POST['email'] ?? '');
        $username_hint = trim($_POST['username'] ?? '') ?: explode('@', $email)[0] ?? '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please provide a valid email address.';
        } else {
            $dup_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
            $dup_stmt->bind_param('s', $email);
            $dup_stmt->execute();
            if ($dup_stmt->get_result()->fetch_assoc()) {
                $error = 'That email is already registered.';
            }
            $dup_stmt->close();

            if (!$error) {
                $username = generate_unique_username($conn, $username_hint);
                $temp_password = generate_temp_password();
                $hash = password_hash($temp_password, PASSWORD_DEFAULT);
                $insert_stmt = $conn->prepare("
                    INSERT INTO users (username, password, role, email, class_id, must_change_password)
                    VALUES (?, ?, 'student', ?, ?, 1)
                ");
                $insert_stmt->bind_param('sssi', $username, $hash, $email, $class_id);
                if ($insert_stmt->execute()) {
                    send_app_email(
                        $email,
                        'Your AES student account',
                        "An account has been created for you on the Automated Exam System.\n\nUsername: {$username}\nTemporary password: {$temp_password}\n\nYou'll be asked to set your own password the first time you log in."
                    );
                    $import_results[] = ['row' => 0, 'ok' => true, 'username' => $username, 'email' => $email, 'password' => $temp_password];
                    $success = "Student added.";
                } else {
                    $error = 'Failed to add student: ' . $insert_stmt->error;
                }
                $insert_stmt->close();
            }
        }
    } elseif ($action === 'remove_student') {
        $student_id = filter_var($_POST['student_id'] ?? '', FILTER_VALIDATE_INT);
        if ($student_id) {
            $stmt = $conn->prepare("UPDATE users SET class_id = NULL WHERE id = ? AND class_id = ? AND role = 'student'");
            $stmt->bind_param('ii', $student_id, $class_id);
            $stmt->execute();
            $stmt->close();
            $success = 'Student removed from class (account not deleted).';
        }
    }
}

$roster_stmt = $conn->prepare("SELECT id, username, email FROM users WHERE class_id = ? AND role = 'student' ORDER BY username");
$roster_stmt->bind_param('i', $class_id);
$roster_stmt->execute();
$roster = $roster_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$roster_stmt->close();

require_once __DIR__ . '/partials.php';
admin_layout_top('Class Roster', 'classes');
?>

<a href="manage_classes.php" class="btn btn-outline-secondary btn-sm mb-3"><i class="bi bi-arrow-left"></i> Back to Classes</a>

<?php if ($success): ?>
    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<?php if (!empty($import_results)): ?>
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-clipboard-check"></i> Import Results (shown once -- copy these down now)</div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead><tr><th>Row</th><th>Username</th><th>Email</th><th>Temp Password</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php foreach ($import_results as $r): ?>
                            <tr class="<?php echo $r['ok'] ? '' : 'table-danger'; ?>">
                                <td><?php echo (int) $r['row']; ?></td>
                                <td><?php echo htmlspecialchars($r['username'] ?? '—'); ?></td>
                                <td><?php echo htmlspecialchars($r['email'] ?? '—'); ?></td>
                                <td><code><?php echo htmlspecialchars($r['password'] ?? '—'); ?></code></td>
                                <td><?php echo $r['ok'] ? '<span class="text-success">Created</span>' : htmlspecialchars($r['message']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-upload"></i> Bulk Import (<?php echo htmlspecialchars($class['name']); ?>)</div>
    <div class="card-body">
        <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end mb-4">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="import_csv">
            <div class="col-md-8">
                <label class="form-label">CSV or Excel (.xlsx) file</label>
                <input type="file" name="csv_file" class="form-control" accept=".csv,.xlsx" required>
                <small class="form-text text-muted">Header row with an "email" column (an optional "username" column overrides the auto-generated one). One student per row. Both .csv and .xlsx are accepted.</small>
            </div>
            <div class="col-md-4 d-grid">
                <button type="submit" class="btn btn-primary"><i class="bi bi-upload"></i> Import</button>
            </div>
        </form>

        <hr>

        <form method="POST" class="row g-2 align-items-end">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="add_single">
            <div class="col-md-5">
                <label class="form-label">Add one student -- Email</label>
                <input type="email" name="email" class="form-control" required>
            </div>
            <div class="col-md-4">
                <label class="form-label">Username (optional)</label>
                <input type="text" name="username" class="form-control" placeholder="auto-generated if blank">
            </div>
            <div class="col-md-3 d-grid">
                <button type="submit" class="btn btn-outline-primary"><i class="bi bi-person-plus"></i> Add</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><i class="bi bi-people"></i> Roster (<?php echo count($roster); ?>)</div>
    <div class="card-body">
        <?php if (empty($roster)): ?>
            <div class="text-center text-muted py-4">
                <i class="bi bi-inbox" style="font-size: 2rem;"></i>
                <p class="mb-0 mt-2">No students enrolled in this class yet.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead><tr><th>Username</th><th>Email</th><th class="text-end">Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($roster as $s): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($s['username']); ?></td>
                                <td><?php echo htmlspecialchars($s['email'] ?: '—'); ?></td>
                                <td class="text-end">
                                    <form method="POST" onsubmit="return confirm('Remove this student from the class? Their account will not be deleted.');">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="action" value="remove_student">
                                        <input type="hidden" name="student_id" value="<?php echo (int) $s['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-person-dash"></i> Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php
admin_layout_bottom();
$conn->close();
