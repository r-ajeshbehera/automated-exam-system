<?php
/**
 * Core app configuration.
 *
 * Enhancements vs. the original:
 * - display_errors is now driven by APP_ENV (default: production/off) instead
 *   of being hardcoded to 1 in every single entry file. Leaking stack traces
 *   and file paths to visitors is a real info-disclosure risk in prod.
 * - SITE_URL no longer has a trailing slash, so every "SITE_URL . '/path'"
 *   concatenation in the codebase resolves cleanly instead of sometimes
 *   producing "//path".
 * - The OpenAI API key constant that used to live here (duplicated again in
 *   config/database.php) has been removed: nothing in the app calls OpenAI,
 *   question generation runs entirely off local JSON templates.
 */

define('APP_ENV', getenv('APP_ENV') ?: 'production');

error_reporting(E_ALL);
// display_errors is always off now, even in development: the global error
// handler below (includes/error_handler.php) is what decides whether to
// show error detail in development mode, via its own friendly page. Leaving
// display_errors on here as well would print PHP's own raw error text
// *in addition to* that page for the same fatal error.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../logs/php_errors.log');

// Global safety net: log + show a friendly page for anything uncaught,
// instead of every entry point independently crashing with a raw PHP
// stack trace. See includes/error_handler.php for the full rationale.
require_once __DIR__ . '/../includes/error_handler.php';

// SITE_URL: no trailing slash. Override via env var for Docker/production.
$site_url = getenv('SITE_URL') ?: 'http://localhost:8090';
define('SITE_URL', rtrim($site_url, '/'));

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}

// Idle session timeout: a logged-in session with no activity for this long
// is force-logged-out on the next request, rather than staying valid
// forever until the browser is closed. 2 hours (not the more typical
// 15-30 minutes) deliberately, since a student mid-exam autosaving every
// few seconds still counts as activity, but a long essay/text question
// with no autosave-triggering change for a while shouldn't get the
// student logged out of their own in-progress exam. Override via
// SESSION_IDLE_TIMEOUT_SECONDS in .env if a school wants it stricter.
$session_idle_timeout = (int) (getenv('SESSION_IDLE_TIMEOUT_SECONDS') ?: 7200);
if (!empty($_SESSION['user_id'])) {
    if (!empty($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $session_idle_timeout) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        session_start();
        header('Location: ' . SITE_URL . '/auth/login.php?error=' . urlencode('Your session expired due to inactivity. Please log in again.'));
        exit;
    }
    $_SESSION['last_activity'] = time();
}

require_once __DIR__ . '/../includes/csrf.php';

// Baseline security headers on every response. Deliberately not adding a
// Content-Security-Policy here: the app relies on inline <script> blocks
// and onclick="" attributes throughout, so a real CSP would need a nonce
// pass across every page to avoid breaking them -- out of scope for this
// change, noted so it isn't mistaken for an oversight.
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}
