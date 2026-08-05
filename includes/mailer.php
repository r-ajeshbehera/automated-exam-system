<?php
/**
 * Minimal outbound email abstraction.
 *
 * Uses PHP's built-in mail() rather than pulling in an SMTP library
 * (PHPMailer/Symfony Mailer etc.), because this environment has no way to
 * install/test a real mail transport -- adding a dependency that can't be
 * exercised here would be worse than a small, honest wrapper around a
 * built-in function. mail() works out of the box on most real Linux
 * hosting/shared-hosting setups (it shells out to sendmail); in Docker it
 * needs an MTA container or an SMTP relay configured via php.ini's
 * sendmail_path -- see docker/README notes.
 *
 * If mail() isn't usable (nothing configured, or it returns false), the
 * failure is logged rather than thrown: a school admin resetting a
 * password shouldn't see a fatal error just because outbound mail isn't
 * wired up yet, and the in-app notification (see notify_user() in
 * functions.php) still gets recorded either way.
 */

require_once __DIR__ . '/../config/config.php';

if (!defined('MAIL_FROM_ADDRESS')) {
    define('MAIL_FROM_ADDRESS', getenv('MAIL_FROM_ADDRESS') ?: 'no-reply@example.com');
}
if (!defined('MAIL_FROM_NAME')) {
    define('MAIL_FROM_NAME', getenv('MAIL_FROM_NAME') ?: 'AES - Automated Exam System');
}

/**
 * Best-effort send. Returns true if mail() accepted the message for
 * delivery (not a guarantee of actual delivery -- mail() never is).
 */
function send_app_email(string $toEmail, string $subject, string $body): bool {
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        error_log("send_app_email: invalid recipient address '{$toEmail}', skipped");
        return false;
    }

    $headers = [
        'From: ' . MAIL_FROM_NAME . ' <' . MAIL_FROM_ADDRESS . '>',
        'Reply-To: ' . MAIL_FROM_ADDRESS,
        'Content-Type: text/plain; charset=UTF-8',
        'X-Mailer: PHP/' . phpversion(),
    ];

    $sent = @mail($toEmail, $subject, $body, implode("\r\n", $headers));

    if (!$sent) {
        error_log("send_app_email: mail() failed or is not configured (to={$toEmail}, subject=\"{$subject}\")");
    }

    return $sent;
}
