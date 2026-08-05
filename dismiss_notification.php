<?php
/**
 * Dismiss (permanently delete) a single in-app notification, for any
 * logged-in role. Companion to mark_notifications_read.php /
 * clear_notifications.php -- this is the per-item "x" button in the
 * notification dropdown rather than a bulk action.
 *
 * Called via fetch() from assets/js/notifications.js with `ajax=1`, which
 * gets a plain "OK"/"ERR" text response so the JS can remove just that one
 * item from the dropdown without a full page reload. Without `ajax=1` (e.g.
 * JS disabled and the browser followed the link directly) it redirects back
 * to wherever the user came from, same as mark_notifications_read.php.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

require_login();
csrf_verify($_GET['csrf_token'] ?? '');

$is_ajax = ($_GET['ajax'] ?? '') === '1';
$user_id = (int) $_SESSION['user_id'];
$notification_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

$conn = db_connect();
$ok = false;
if ($notification_id) {
    try {
        $stmt = $conn->prepare("DELETE FROM notifications WHERE id = ? AND user_id = ?");
        $stmt->bind_param('ii', $notification_id, $user_id);
        $stmt->execute();
        $ok = true;
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        error_log('dismiss_notification.php: notifications table unavailable (has migration_tier1.sql been run?): ' . $e->getMessage());
    }
}
$conn->close();

if ($is_ajax) {
    header('Content-Type: text/plain');
    echo $ok ? 'OK' : 'ERR';
    exit;
}

$back = $_SERVER['HTTP_REFERER'] ?? dashboard_url_for_role($_SESSION['role']);
header('Location: ' . $back);
exit;
