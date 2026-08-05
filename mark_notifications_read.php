<?php
/**
 * Shared "mark all notifications read" action, for any logged-in role.
 * Plain CSRF-protected link (see the notification dropdowns on each
 * dashboard), not a full page -- just updates and bounces back.
 *
 * Supports `ajax=1` (see assets/js/notifications.js) for an in-place
 * dropdown update instead of a full page reload; falls back to a
 * redirect-back for non-JS requests, same as clear_notifications.php /
 * dismiss_notification.php.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

require_login();

csrf_verify($_GET['csrf_token'] ?? '');
$is_ajax = ($_GET['ajax'] ?? '') === '1';

$conn = db_connect();
$user_id = (int) $_SESSION['user_id'];
try {
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('mark_notifications_read.php: notifications table unavailable (has migration_tier1.sql been run?): ' . $e->getMessage());
}
$conn->close();

if ($is_ajax) {
    header('Content-Type: text/plain');
    echo 'OK';
    exit;
}

$back = $_SERVER['HTTP_REFERER'] ?? dashboard_url_for_role($_SESSION['role']);
header('Location: ' . $back);
exit;
