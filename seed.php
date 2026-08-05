<?php
/**
 * One-time demo data seeder.
 *
 * setup.sql intentionally does NOT hardcode bcrypt password hashes for the
 * demo accounts (a hand-typed hash can't be verified without running PHP,
 * and a wrong hash silently breaks the demo logins). Run this script once
 * after importing setup.sql to create working demo accounts:
 *
 *   docker compose exec app php seed.php
 *   -- or, outside Docker --
 *   php seed.php
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';

$conn = db_connect();

$demo_users = [
    ['username' => 'admin1', 'password' => 'Admin@123', 'role' => 'admin', 'email' => 'admin1@example.com'],
    ['username' => 'teacher1', 'password' => 'Teacher@123', 'role' => 'teacher', 'email' => 'teacher1@example.com'],
    ['username' => 'student1', 'password' => 'Student@123', 'role' => 'student', 'email' => 'student1@example.com'],
];

$stmt = $conn->prepare(
    "INSERT INTO users (username, password, role, email) VALUES (?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE password = VALUES(password), role = VALUES(role), email = VALUES(email)"
);

foreach ($demo_users as $u) {
    $hash = password_hash($u['password'], PASSWORD_DEFAULT);
    $stmt->bind_param('ssss', $u['username'], $hash, $u['role'], $u['email']);
    $stmt->execute();
    echo "Seeded {$u['username']} / {$u['password']} ({$u['role']})\n";
}
$stmt->close();
$conn->close();

echo "Done. Demo logins:\n  admin1   / Admin@123\n  teacher1 / Teacher@123\n  student1 / Student@123\n";
