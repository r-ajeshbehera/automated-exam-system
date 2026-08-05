<?php
/**
 * Admin: notice board (Tier 2). Post school-wide (no class selected) or
 * per-class announcements; shown on student/teacher/parent dashboards via
 * includes/announcements_widget.php.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_admin();

$conn = db_connect();
$admin_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
$stmt->bind_param('i', $admin_id);
$stmt->execute();
$_SESSION['admin_name'] = $stmt->get_result()->fetch_assoc()['username'] ?? 'Administrator';
$stmt->close();
$admin_name = $_SESSION['admin_name'];

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $title = trim($_POST['title'] ?? '');
        $message = trim($_POST['message'] ?? '');
        $class_id = filter_var($_POST['class_id'] ?? '', FILTER_VALIDATE_INT) ?: null;

        if ($title === '' || $message === '') {
            $error = 'Please provide both a title and a message.';
        } else {
            $stmt = $conn->prepare("INSERT INTO announcements (title, message, class_id, created_by) VALUES (?, ?, ?, ?)");
            $stmt->bind_param('ssii', $title, $message, $class_id, $admin_id);
            if ($stmt->execute()) {
                log_audit_action($conn, $admin_id, $admin_name, 'post_announcement', "Posted \"{$title}\"" . ($class_id ? " (class id {$class_id})" : ' (school-wide)'));
                $success = 'Announcement posted.';
            } else {
                $error = 'Failed to post announcement: ' . $stmt->error;
            }
            $stmt->close();
        }
    } elseif ($action === 'delete') {
        $id = filter_var($_POST['id'] ?? '', FILTER_VALIDATE_INT);
        if ($id) {
            $stmt = $conn->prepare("DELETE FROM announcements WHERE id = ?");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            log_audit_action($conn, $admin_id, $admin_name, 'delete_announcement', "Deleted announcement id {$id}");
            $success = 'Announcement deleted.';
        }
    }
}

$classes = $conn->query("SELECT id, name FROM classes ORDER BY name")->fetch_all(MYSQLI_ASSOC);
$announcements = $conn->query("
    SELECT a.id, a.title, a.message, a.created_at, c.name AS class_name
    FROM announcements a
    LEFT JOIN classes c ON a.class_id = c.id
    ORDER BY a.created_at DESC
    LIMIT 100
")->fetch_all(MYSQLI_ASSOC);

$conn->close();

require_once __DIR__ . '/partials.php';
admin_layout_top('Announcements', 'announcements');
?>

<?php if ($success): ?>
    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-megaphone"></i> Post an Announcement</div>
    <div class="card-body">
        <form method="POST">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="create">
            <div class="mb-3">
                <label class="form-label">Title</label>
                <input type="text" name="title" class="form-control" required>
            </div>
            <div class="mb-3">
                <label class="form-label">Message</label>
                <textarea name="message" class="form-control" rows="3" required></textarea>
            </div>
            <div class="mb-3">
                <label class="form-label">Audience</label>
                <select name="class_id" class="form-select">
                    <option value="">Everyone (school-wide)</option>
                    <?php foreach ($classes as $c): ?>
                        <option value="<?php echo (int) $c['id']; ?>"><?php echo htmlspecialchars($c['name']); ?> only</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary"><i class="bi bi-send"></i> Post</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><i class="bi bi-list-ul"></i> Recent Announcements</div>
    <div class="card-body">
        <?php if (empty($announcements)): ?>
            <div class="text-center text-muted py-4">No announcements posted yet.</div>
        <?php else: ?>
            <?php foreach ($announcements as $a): ?>
                <div class="border rounded p-3 mb-2 d-flex justify-content-between align-items-start gap-2">
                    <div>
                        <strong><?php echo htmlspecialchars($a['title']); ?></strong>
                        <span class="badge bg-light text-dark border ms-1"><?php echo $a['class_name'] ? htmlspecialchars($a['class_name']) : 'School-wide'; ?></span>
                        <div class="text-muted small"><?php echo date('M j, Y g:i A', strtotime($a['created_at'])); ?></div>
                        <div class="mt-1"><?php echo nl2br(htmlspecialchars($a['message'])); ?></div>
                    </div>
                    <form method="POST" onsubmit="return confirm('Delete this announcement?');">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?php echo (int) $a['id']; ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php
admin_layout_bottom();
