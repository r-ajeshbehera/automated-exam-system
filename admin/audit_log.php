<?php
/**
 * Admin: audit log viewer (Tier 2 -- "who changed what, when").
 *
 * Read-only. Entries are written via log_audit_action() in
 * includes/functions.php from the handful of admin/teacher actions worth
 * tracking for accountability (user deletion, class/parent management,
 * roster import, exam publish). This is intentionally not exhaustive --
 * it's the actions most likely to need explaining after the fact, not
 * every click in the app.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

require_admin();

$conn = db_connect();
$admin_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
$stmt->bind_param('i', $admin_id);
$stmt->execute();
$_SESSION['admin_name'] = $stmt->get_result()->fetch_assoc()['username'] ?? 'Administrator';
$stmt->close();

$page = max(1, (int) ($_GET['page'] ?? 1));
$per_page = 50;
$offset = ($page - 1) * $per_page;

$entries = [];
$total = 0;
try {
    $total = (int) ($conn->query("SELECT COUNT(*) AS c FROM audit_log")->fetch_assoc()['c'] ?? 0);
    $log_stmt = $conn->prepare("SELECT actor_name, action, details, created_at FROM audit_log ORDER BY id DESC LIMIT ? OFFSET ?");
    $log_stmt->bind_param('ii', $per_page, $offset);
    $log_stmt->execute();
    $entries = $log_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $log_stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('admin/audit_log.php: audit_log table unavailable (has migration_tier2.sql been run?): ' . $e->getMessage());
}

$total_pages = max(1, (int) ceil($total / $per_page));
$conn->close();

require_once __DIR__ . '/partials.php';
admin_layout_top('Audit Log', 'audit_log');
?>

<div class="card">
    <div class="card-header"><i class="bi bi-journal-text"></i> Audit Log</div>
    <div class="card-body">
        <?php if (empty($entries)): ?>
            <div class="text-center text-muted py-4">
                <i class="bi bi-inbox" style="font-size: 2rem;"></i>
                <p class="mb-0 mt-2">
                    No audit entries yet. If you expect some, confirm
                    <code>migration_tier2.sql</code> has been run against this database.
                </p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr><th>When</th><th>Who</th><th>Action</th><th>Details</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($entries as $e): ?>
                            <tr>
                                <td><?php echo date('M j, Y g:i A', strtotime($e['created_at'])); ?></td>
                                <td><?php echo htmlspecialchars($e['actor_name'] ?? 'Unknown'); ?></td>
                                <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($e['action']); ?></span></td>
                                <td><?php echo htmlspecialchars($e['details'] ?? ''); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($total_pages > 1): ?>
                <nav class="mt-3">
                    <ul class="pagination pagination-sm justify-content-center mb-0">
                        <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                            <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
                                <a class="page-link" href="?page=<?php echo $p; ?>"><?php echo $p; ?></a>
                            </li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php
admin_layout_bottom();
