<?php
/**
 * Shared "utility page" header bar -- logo + page title on the left, a
 * "Back to Dashboard" button on the right.
 *
 * Used by the teacher/student pages that sit one level below the main
 * dashboard (create/manage exam, generate/edit questions, results) so they
 * share the dashboard's visual language (same .custom-header bar) instead
 * of each page inventing its own plain Bootstrap navbar. Replaces several
 * copy-pasted `<nav class="navbar">...</nav>` blocks that had drifted out
 * of sync with each other, and fixes a real bug along the way:
 * teacher/create_exam.php's old "Back to Dashboard" link used the
 * `.back-btn` class -- meant only for the floating circular corner button
 * on the centered login/register cards -- which put it at a fixed
 * position on top of this navbar instead of inline, visibly overlapping
 * the title text.
 *
 * Usage: set $page_header_title (and optionally $page_header_back, which
 * defaults to this teacher/student section's dashboard.php) before
 * including this file.
 */
$page_header_title = $page_header_title ?? 'AES';
$page_header_back = $page_header_back ?? 'dashboard.php';
?>
<header class="custom-header content-full">
    <div class="header-left">
        <img src="<?php echo SITE_URL; ?>/assets/img/logo.jpg" alt="AES Logo" class="header-logo">
        <h1 class="header-title"><?php echo htmlspecialchars($page_header_title); ?></h1>
    </div>
    <a href="<?php echo htmlspecialchars($page_header_back); ?>" class="btn btn-outline-secondary btn-custom">
        <i class="bi bi-arrow-left"></i> Back to Dashboard
    </a>
</header>
