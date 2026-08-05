<?php
/**
 * Database connection.
 *
 * Enhancements vs. the original:
 * - Credentials come from environment variables (Docker-friendly) with local
 *   defaults as a fallback, instead of hardcoded 'your_username' placeholders.
 * - mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT) is set
 *   explicitly so mysqli throws mysqli_sql_exception consistently (several
 *   files, e.g. auth/register.php, catch that exception type -- previously
 *   this relied on PHP 8.1's implicit default rather than being guaranteed).
 * - Connection failures no longer leak connection details via die().
 * - Duplicate OPENAI_API_KEY constant removed (see config/config.php).
 */

define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_NAME', getenv('DB_NAME') ?: 'automated_exam_portal');
define('DB_PORT', getenv('DB_PORT') ?: 3306);

function db_connect() {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int) DB_PORT);
        $conn->set_charset('utf8mb4');
        return $conn;
    } catch (mysqli_sql_exception $e) {
        error_log('AES database connection failed: ' . $e->getMessage());
        http_response_code(500);
        die('Service temporarily unavailable. Please try again shortly.');
    }
}
