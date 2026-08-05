<?php
/**
 * Minimal CSRF protection.
 *
 * The app previously had none: every state-changing POST form, and even
 * plain <a href> links that delete or publish an exam, would execute for
 * any authenticated user regardless of which site the request came from.
 * That's a textbook cross-site request forgery hole -- a malicious page
 * could silently submit "delete this exam" or "change this password" on
 * a logged-in teacher's behalf just by getting them to load an <img> or
 * auto-submitting <form> pointed at this app.
 *
 * Usage:
 *   - Forms: put <?php csrf_field(); ?> inside every <form method="POST">,
 *     then call csrf_verify($_POST['csrf_token'] ?? '') as the first line
 *     of handling that POST.
 *   - Plain links that perform an action (delete/publish), rather than
 *     just navigating: append "&csrf_token=" . csrf_token() to the href,
 *     then call csrf_verify($_GET['csrf_token'] ?? '') at the top of the
 *     target script, before it does anything.
 *
 * The token is a single per-session random value (not single-use/rotated
 * per form) -- that's enough to stop cross-site forgery, which is the
 * actual threat here, without the added complexity of one-time tokens
 * that would break the browser back button on this app's forms.
 */

function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field() {
    echo '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

function csrf_verify($submitted_token) {
    $valid = !empty($_SESSION['csrf_token'])
        && is_string($submitted_token)
        && $submitted_token !== ''
        && hash_equals($_SESSION['csrf_token'], $submitted_token);

    if (!$valid) {
        http_response_code(403);
        die('Security check failed: this form/link has expired or came from an unexpected source. Please go back, refresh the page, and try again.');
    }
}
