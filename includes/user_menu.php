<?php
/**
 * Shared header user-menu partial: avatar + dropdown linking to the new
 * profile.php / change_password.php pages, plus Logout.
 *
 * Used by student/dashboard.php, teacher/dashboard.php and
 * admin/partials.php so all three dashboard headers get the same
 * account-menu affordance instead of a bare "Logout" link/button (student's
 * previously had a plain Logout button, teacher/admin had a plain Logout
 * link). Doesn't touch the existing inline profile/password forms already
 * on the teacher/student dashboards -- this is an additional entry point,
 * not a replacement.
 *
 * Expects two variables to already be set by the including page:
 *   $menu_user_name  (string) display name
 *   $menu_user_photo (string|null) DB value, e.g. "assets/uploads/profiles/x.jpg"
 */
$menu_user_name = $menu_user_name ?? 'Account';
$menu_photo_url = !empty($menu_user_photo)
    ? SITE_URL . '/' . $menu_user_photo
    : 'https://ui-avatars.com/api/?name=' . urlencode($menu_user_name) . '&background=4f46e5&color=fff';
?>
<div class="dropdown">
    <button class="user-menu-toggle" type="button" id="userMenuToggle" data-bs-toggle="dropdown" aria-expanded="false" title="Account">
        <img src="<?php echo htmlspecialchars($menu_photo_url); ?>" alt="" class="user-menu-avatar">
        <span class="user-menu-name d-none d-md-inline"><?php echo htmlspecialchars($menu_user_name); ?></span>
        <i class="bi bi-chevron-down" style="font-size:0.7rem;"></i>
    </button>
    <ul class="dropdown-menu dropdown-menu-end user-menu-dropdown" aria-labelledby="userMenuToggle">
        <li><a class="dropdown-item" href="<?php echo SITE_URL; ?>/profile.php"><i class="bi bi-person me-2"></i>My Profile</a></li>
        <li><a class="dropdown-item" href="<?php echo SITE_URL; ?>/change_password.php"><i class="bi bi-key me-2"></i>Change Password</a></li>
        <?php if (in_array($_SESSION['role'] ?? '', ['super_admin', 'admin', 'hod', 'teacher', 'examiner'], true)): ?>
        <li><a class="dropdown-item" href="<?php echo SITE_URL; ?>/2fa_setup.php"><i class="bi bi-shield-lock me-2"></i>Two-Factor Authentication</a></li>
        <?php endif; ?>
        <li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item text-danger" href="<?php echo SITE_URL; ?>/auth/logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
    </ul>
</div>
