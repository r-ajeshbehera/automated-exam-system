<?php
/**
 * Global error/exception safety net.
 *
 * Before this, any uncaught exception (a bad query, a dropped DB
 * connection, a bug) or fatal error surfaced as PHP's raw "Fatal error:
 * Uncaught ... Stack trace: ..." dump printed straight to the browser --
 * every entry-point script crashing this way independently, with no
 * common handling. That's both a broken-looking experience for real users
 * and an information-disclosure risk (internal file paths, table/column
 * names, and query fragments end up in a plain page anyone can see).
 *
 * This makes every page in the app fail the same, safer way instead:
 *   1. The real error is always logged to logs/php_errors.log (already
 *      configured in config.php) so it's still fully debuggable.
 *   2. The visitor sees a short, generic "something went wrong" page
 *      (or a minimal plain-text response for the app's small number of
 *      AJAX/beacon endpoints) instead of a stack trace.
 *   3. In APP_ENV=development only, the real error is also shown on the
 *      page, to keep local debugging convenient -- production visitors
 *      never see it either way.
 *
 * This does NOT replace explicit try/catch where a page has something
 * more useful to do with a specific failure (e.g. db_connect() itself
 * still shows "service unavailable" instead of exposing connection
 * details, and a few pages catch mysqli_sql_exception to fall back
 * gracefully -- see notify_user() in functions.php). This is the backstop
 * for everything that isn't explicitly handled.
 */

// A handful of endpoints are called via fetch()/sendBeacon from JS rather
// than loaded as a full page; those should fail with a short plain-text
// response, not an HTML error page nobody will see rendered.
const AES_AJAX_ENDPOINTS = [
    'autosave_answer.php',
    'log_integrity_event.php',
    'mark_notifications_read.php',
];

function aes_is_ajax_request(): bool {
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    return in_array($script, AES_AJAX_ENDPOINTS, true);
}

function aes_render_error_page(string $detail): void {
    if (!headers_sent()) {
        http_response_code(500);
    }

    if (aes_is_ajax_request()) {
        header('Content-Type: text/plain');
        echo 'Server error.' . (defined('APP_ENV') && APP_ENV === 'development' ? ' ' . $detail : '');
        return;
    }

    $show_detail = defined('APP_ENV') && APP_ENV === 'development';
    $home = defined('SITE_URL') ? SITE_URL . '/index.php' : '/';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Something went wrong - AES</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
</head>
<body style="background:#f4f5f9;">
    <div class="container py-5 text-center">
        <i class="bi bi-exclamation-triangle-fill text-warning" style="font-size:3rem;"></i>
        <h2 class="mt-3">Something went wrong</h2>
        <p class="text-muted">The error has been logged. Please try again in a moment, or head back to your dashboard.</p>
        <?php if ($show_detail): ?>
            <pre class="text-start bg-white p-3 rounded small text-danger mx-auto" style="max-width:800px; overflow:auto;"><?php echo htmlspecialchars($detail); ?></pre>
        <?php endif; ?>
        <div class="mt-3">
            <a href="javascript:history.back()" class="btn btn-outline-secondary">Go Back</a>
            <a href="<?php echo htmlspecialchars($home); ?>" class="btn btn-primary">Home</a>
        </div>
    </div>
</body>
</html>
    <?php
}

set_exception_handler(function (Throwable $e): void {
    error_log('Uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    aes_render_error_page($e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
});

set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
    // Respect error_reporting()/@-suppression for everything.
    if (!(error_reporting() & $errno)) {
        return false;
    }
    // Only intercept the classic fatal-style levels here; warnings and
    // notices should just log and let execution continue normally (PHP's
    // own logging, already enabled via ini_set('log_errors', '1') in
    // config.php, handles those).
    $fatal_levels = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
    if (in_array($errno, $fatal_levels, true)) {
        error_log("PHP fatal-level error [{$errno}]: {$errstr} in {$errfile}:{$errline}");
        aes_render_error_page("{$errstr} in {$errfile}:{$errline}");
        exit(1);
    }
    return false;
});

register_shutdown_function(function (): void {
    $error = error_get_last();
    // E_ERROR/E_PARSE/E_CORE_ERROR/E_COMPILE_ERROR can't be caught by
    // set_error_handler() at all -- this is the only way to catch a true
    // fatal (e.g. a syntax error in a conditionally-included file, or
    // exhausting memory) instead of PHP printing its own raw error output.
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log("Fatal shutdown error: {$error['message']} in {$error['file']}:{$error['line']}");
        if (!headers_sent()) {
            aes_render_error_page("{$error['message']} in {$error['file']}:{$error['line']}");
        }
    }
});
