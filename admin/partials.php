<?php
/**
 * Shared admin layout.
 *
 * The student/teacher dashboards each inline their own header + sidebar
 * markup. The admin section is new, so rather than copy-paste that shell
 * into every admin page, both admin pages call admin_layout_top() /
 * admin_layout_bottom() here. One place to change the admin chrome.
 *
 * Requires config.php + auth.php to already be included (for SITE_URL and
 * the session), and require_admin() to have run.
 */

function admin_layout_top(string $page_title, string $active = ''): void
{
    $admin_name = htmlspecialchars($_SESSION['admin_name'] ?? 'Administrator');
    $nav = [
        'dashboard'    => ['dashboard.php',        'bi-speedometer2', 'Dashboard'],
        'users'        => ['manage_users.php',     'bi-people',       'Manage Users'],
        'departments'  => ['manage_departments.php', 'bi-building-gear', 'Departments'],
        'classes'      => ['manage_classes.php',   'bi-building',     'Manage Classes'],
        'parents'      => ['manage_parents.php',   'bi-person-hearts','Parent Accounts'],
        'announcements'=> ['manage_announcements.php', 'bi-megaphone', 'Announcements'],
        'audit_log'    => ['audit_log.php',        'bi-journal-text', 'Audit Log'],
        'settings'     => ['system_settings.php',  'bi-gear',         'System Settings'],
    ];

    // Header photo + a tiny "new signups today" notification, looked up
    // here (rather than requiring every admin page to fetch and pass it in)
    // so the header user-menu/bell work the same on every admin page. A
    // short-lived connection is fine for this -- it's one indexed lookup
    // plus one count query, not on a hot path.
    $menu_user_name = $_SESSION['admin_name'] ?? 'Administrator';
    $menu_user_photo = null;
    $admin_notifications = [];
    if (!empty($_SESSION['user_id'])) {
        $head_conn = db_connect();
        $head_stmt = $head_conn->prepare("SELECT profile_photo FROM users WHERE id = ?");
        $head_stmt->bind_param('i', $_SESSION['user_id']);
        $head_stmt->execute();
        $menu_user_photo = $head_stmt->get_result()->fetch_assoc()['profile_photo'] ?? null;
        $head_stmt->close();

        $signup_row = $head_conn->query("SELECT COUNT(*) AS c FROM users WHERE DATE(created_at) = CURDATE()")->fetch_assoc();
        $signups_today = (int) ($signup_row['c'] ?? 0);
        if ($signups_today > 0) {
            $admin_notifications[] = ['type' => 'success', 'icon' => 'bi-person-plus', 'text' => "{$signups_today} new sign-up" . ($signups_today === 1 ? '' : 's') . " today."];
        }
        $head_conn->close();
    }
    $admin_notification_count = count($admin_notifications);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AES Admin &mdash; <?php echo htmlspecialchars($page_title); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo SITE_URL; ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
    <header class="custom-header content-full" id="header">
        <div class="header-left">
            <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Logo" class="header-logo">
            <button class="menu-button" id="menuToggle"><i class="bi bi-list"></i></button>
            <h1 class="header-title"><?php echo htmlspecialchars($page_title); ?></h1>
        </div>
        <div class="d-flex align-items-center gap-2">
            <div class="dropdown">
                <button class="notif-bell" type="button" id="notifBell" data-bs-toggle="dropdown" data-bs-auto-close="true" aria-expanded="false" title="Notifications">
                    <i class="bi bi-bell"></i>
                    <?php if ($admin_notification_count > 0): ?>
                        <span class="notif-badge"><?php echo $admin_notification_count > 9 ? '9+' : $admin_notification_count; ?></span>
                    <?php endif; ?>
                </button>
                <div class="dropdown-menu dropdown-menu-end notif-menu" aria-labelledby="notifBell" id="notifMenu">
                    <div class="notif-header">
                        <span>Notifications</span>
                        <button type="button" class="notif-close-btn" id="notifCloseBtn" aria-label="Close notifications"><i class="bi bi-x-lg"></i></button>
                    </div>
                    <div class="notif-list">
                    <?php if ($admin_notification_count === 0): ?>
                        <div class="notif-empty"><i class="bi bi-check2-circle"></i> Nothing new.</div>
                    <?php else: ?>
                        <?php foreach ($admin_notifications as $n): ?>
                            <div class="notif-item notif-<?php echo $n['type']; ?>">
                                <i class="bi <?php echo $n['icon']; ?>"></i>
                                <div class="notif-text"><?php echo htmlspecialchars($n['text']); ?></div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php include __DIR__ . '/../includes/user_menu.php'; ?>
        </div>
    </header>

    <div class="sidebar" id="sidebar">
        <button class="sidebar-close" id="sidebarClose"><i class="bi bi-x"></i></button>
        <div class="sidebar-profile">
            <div class="admin-avatar"><i class="bi bi-shield-lock"></i></div>
            <h4><?php echo $admin_name; ?></h4>
            <span class="admin-role-badge">Administrator</span>
        </div>
        <ul class="sidebar-menu">
            <?php foreach ($nav as $key => [$href, $icon, $label]): ?>
                <li>
                    <a href="<?php echo SITE_URL . '/admin/' . $href; ?>"<?php echo $active === $key ? ' class="active"' : ''; ?>>
                        <i class="bi <?php echo $icon; ?>"></i> <?php echo $label; ?>
                    </a>
                </li>
            <?php endforeach; ?>
            <li><a href="<?php echo SITE_URL; ?>/auth/logout.php" onclick="return confirm('Are you sure you want to logout?');"><i class="bi bi-box-arrow-right"></i> Logout</a></li>
        </ul>
    </div>

    <div class="container-fluid content-full px-4" id="mainContainer" style="padding-top: 28px; padding-bottom: 40px;">
<?php
}

function admin_layout_bottom(): void
{
    ?>
    </div>

    <footer class="footer content-full" id="footer">
        <div class="container text-center">
            <p class="footer-text mb-0">&copy; <?php echo date('Y'); ?> AES Admin | All Rights Reserved | Designed by <a href="https://github.com/r-ajeshbehera" target="_blank"><u>Rajesh Behera.</u></a></p>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/sidebar.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/notifications.js"></script>
    <script src="<?php echo SITE_URL; ?>/assets/js/alerts.js"></script>
</body>
</html>
<?php
}
