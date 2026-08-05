<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

function is_logged_in() {
    return isset($_SESSION['user_id']);
}

function is_teacher() {
    return is_logged_in() && $_SESSION['role'] === 'teacher';
}

function is_student() {
    return is_logged_in() && $_SESSION['role'] === 'student';
}

/**
 * Deliberately true for both 'admin' and 'super_admin': super_admin is a
 * superset role (see migration_tier4.sql / setup.sql's roles table --
 * super_admin holds every permission admin does, plus create_admins and
 * configure_security), so anything gated to "an admin can do this" should
 * also be reachable by a super_admin. Use is_super_admin() directly for
 * the handful of super-admin-only actions (creating other admin accounts,
 * security configuration).
 */
function is_admin() {
    return is_logged_in() && in_array($_SESSION['role'], ['admin', 'super_admin'], true);
}

function is_super_admin() {
    return is_logged_in() && $_SESSION['role'] === 'super_admin';
}

function is_hod() {
    return is_logged_in() && $_SESSION['role'] === 'hod';
}

function is_examiner() {
    return is_logged_in() && $_SESSION['role'] === 'examiner';
}

function is_parent() {
    return is_logged_in() && $_SESSION['role'] === 'parent';
}

/**
 * Where a given role's home dashboard lives. Centralized so login,
 * access-denied redirects, and the "already logged in" guard all agree
 * on one mapping instead of each hardcoding teacher-vs-student.
 */
function dashboard_url_for_role($role) {
    switch ($role) {
        case 'admin':
        case 'super_admin': return SITE_URL . '/admin/dashboard.php';
        case 'hod':         return SITE_URL . '/hod/dashboard.php';
        case 'examiner':    return SITE_URL . '/examiner/dashboard.php';
        case 'teacher':     return SITE_URL . '/teacher/dashboard.php';
        case 'parent':      return SITE_URL . '/parent/dashboard.php';
        default:            return SITE_URL . '/student/dashboard.php';
    }
}

function require_login() {
    if (!is_logged_in()) {
        header('Location: ' . SITE_URL . '/auth/login.php?error=Please+login+first');
        exit;
    }

    // Bulk-imported roster accounts (see admin/manage_class_roster.php /
    // manage_parents.php) are created with a random temp password and
    // must_change_password = 1. Gate every page except the change-password
    // flow and logout until that's cleared, rather than trusting the
    // student/parent to click through to it voluntarily.
    if (!empty($_SESSION['must_change_password'])) {
        $current_script = basename($_SERVER['SCRIPT_NAME'] ?? '');
        if (!in_array($current_script, ['change_password.php', 'logout.php'], true)) {
            header('Location: ' . SITE_URL . '/change_password.php?forced=1');
            exit;
        }
    }
}

function require_teacher() {
    require_login();
    if (!is_teacher()) {
        header('Location: ' . dashboard_url_for_role($_SESSION['role']) . '?error=Access+denied');
        exit;
    }
}

function require_student() {
    require_login();
    if (!is_student()) {
        header('Location: ' . dashboard_url_for_role($_SESSION['role']) . '?error=Access+denied');
        exit;
    }
}

function require_admin() {
    require_login();
    if (!is_admin()) {
        header('Location: ' . dashboard_url_for_role($_SESSION['role']) . '?error=Access+denied');
        exit;
    }
}

function require_parent() {
    require_login();
    if (!is_parent()) {
        header('Location: ' . dashboard_url_for_role($_SESSION['role']) . '?error=Access+denied');
        exit;
    }
}

function require_super_admin() {
    require_login();
    if (!is_super_admin()) {
        header('Location: ' . dashboard_url_for_role($_SESSION['role']) . '?error=Access+denied');
        exit;
    }
}

function require_hod() {
    require_login();
    if (!is_hod()) {
        header('Location: ' . dashboard_url_for_role($_SESSION['role']) . '?error=Access+denied');
        exit;
    }
}

function require_examiner() {
    require_login();
    if (!is_examiner()) {
        header('Location: ' . dashboard_url_for_role($_SESSION['role']) . '?error=Access+denied');
        exit;
    }
}

/**
 * Fine-grained permission check against the roles/permissions/
 * role_permissions tables (migration_tier4.sql / setup.sql). Complements,
 * rather than replaces, the require_*() route guards above -- use this
 * for "is this admin specifically allowed to configure security settings"
 * style checks, not for "can this request reach /admin/* at all" (that's
 * still require_admin()).
 *
 * Wrapped in try/catch so a database that hasn't had migration_tier4.sql
 * run yet (no `roles`/`permissions` tables) doesn't fatally crash whatever
 * page calls this -- it fails closed (returns false) instead, same
 * defensive pattern used for notifications/announcements/audit_log.
 */
function user_can(mysqli $conn, string $role, string $permission): bool {
    try {
        $stmt = $conn->prepare("
            SELECT 1
            FROM role_permissions rp
            JOIN roles r ON r.id = rp.role_id
            JOIN permissions p ON p.id = rp.permission_id
            WHERE r.name = ? AND p.name = ?
            LIMIT 1
        ");
        $stmt->bind_param('ss', $role, $permission);
        $stmt->execute();
        $has = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $has;
    } catch (mysqli_sql_exception $e) {
        error_log('user_can: roles/permissions tables unavailable (has migration_tier4.sql been run?): ' . $e->getMessage());
        return false;
    }
}
