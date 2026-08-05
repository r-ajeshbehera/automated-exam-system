<?php
/**
 * "Clear all" -- permanently delete every notification for the current
 * user (read or unread), as opposed to mark_notifications_read.php which
 * only flips is_read and keeps the rows around. Same CSRF-protected
 * GET-link pattern as mark_notifications_read.php / dismiss_notification.php.
 *
 * Called via fetch() from assets/js/notifications.js with `ajax=1` for an
 * in-place dropdown update; falls back to a redirect-back for non-JS
 * requests.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

require_login();
csrf_verify($_GET['csrf_token'] ?? '');

$is_ajax = ($_GET['ajax'] ?? '') === '1';
$user_id = (int) $_SESSION['user_id'];

$conn = db_connect();
try {
    $stmt = $conn->prepare("DELETE FROM notifications WHERE user_id = ?");
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('clear_notifications.php: notifications table unavailable (has migration_tier1.sql been run?): ' . $e->getMessage());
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
