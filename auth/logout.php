<?php
require_once __DIR__ . '/../config/config.php';

session_regenerate_id(true);

$_SESSION = array();

if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

session_destroy();

header('Location: ' . SITE_URL . '/auth/login.php?success=' . urlencode('Logged out successfully'));
exit();
