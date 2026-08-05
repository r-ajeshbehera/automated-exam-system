<?php
/**
 * Admin: CSV export of the user list, respecting whatever role/search
 * filter is active on manage_users.php (same query, just streamed as a
 * CSV download instead of an HTML table). ROADMAP.md Tier 1 "Exports"
 * asks for this alongside the teacher-side results export.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

require_admin();

$conn = db_connect();

$role_filter = $_GET['role'] ?? '';
$search = trim($_GET['q'] ?? '');
$allowed_roles = ['admin', 'teacher', 'student', 'parent'];
if (!in_array($role_filter, $allowed_roles, true)) {
    $role_filter = '';
}

$sql = "SELECT username, email, role, created_at FROM users WHERE 1=1";
$types = '';
$params = [];
if ($role_filter !== '') {
    $sql .= " AND role = ?";
    $types .= 's';
    $params[] = $role_filter;
}
if ($search !== '') {
    $sql .= " AND (username LIKE ? OR email LIKE ?)";
    $types .= 'ss';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
}
$sql .= " ORDER BY FIELD(role,'admin','teacher','student','parent'), username ASC";

$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$conn->close();

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="users' . ($role_filter ? "_{$role_filter}" : '') . '.csv"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens this correctly.
fputcsv($out, ['Username', 'Email', 'Role', 'Joined']);
foreach ($users as $u) {
    fputcsv($out, [
        $u['username'],
        $u['email'] ?? '',
        ucfirst($u['role']),
        $u['created_at'] ? date('Y-m-d H:i', strtotime($u['created_at'])) : '',
    ]);
}
fclose($out);
exit;
