<?php
/**
 * Admin: on-demand logical database backup, streamed as a downloadable
 * .sql file of plain INSERT statements.
 *
 * Deliberately data-only, not schema-and-data: this dumps every table's
 * current rows, not CREATE TABLE statements, because the schema is already
 * fully managed by setup.sql/migration_tier*.sql in this project -- a
 * schema dump generated ad hoc here could drift from those files and
 * become a second, conflicting source of truth. To restore: get a fresh
 * database on the target server via setup.sql (or setup.sql + all
 * migration_tier*.sql), then load this file the same way as a migration:
 *
 *   Get-Content backup_2026-07-23.sql | docker compose exec -T db mysql -u root -p"..." automated_exam_portal
 *
 * No mysqldump binary dependency -- this runs entirely in PHP against the
 * same mysqli connection every other page uses, so it works in any
 * environment this app already runs in (Docker or otherwise), consistent
 * with this app's existing "no external tool dependency where avoidable"
 * approach (see includes/report_card_render.php's print-CSS-instead-of-a-
 * PDF-library rationale for the same reasoning applied elsewhere).
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_admin();

$conn = db_connect();
$admin_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
$stmt->bind_param('i', $admin_id);
$stmt->execute();
$admin_name = $stmt->get_result()->fetch_assoc()['username'] ?? 'Administrator';
$stmt->close();

$db_name_result = $conn->query("SELECT DATABASE() AS db");
$db_name = $db_name_result->fetch_assoc()['db'] ?? '';

$tables_result = $conn->query("
    SELECT TABLE_NAME FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
    ORDER BY TABLE_NAME
");
$tables = array_map(function ($row) { return $row['TABLE_NAME']; }, $tables_result->fetch_all(MYSQLI_ASSOC));

log_audit_action($conn, $admin_id, $admin_name, 'download_backup', "Tables: " . count($tables));

$filename = 'aes_backup_' . date('Y-m-d_His') . '.sql';
header('Content-Type: application/sql; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

echo "-- Automated Exam System -- logical (data-only) backup\n";
echo "-- Database: {$db_name}\n";
echo "-- Generated: " . date('Y-m-d H:i:s T') . " by {$admin_name}\n";
echo "-- Data-only: run setup.sql (or setup.sql + migration_tier*.sql) on the\n";
echo "-- target database FIRST to (re)create the schema, then load this file.\n\n";
echo "SET NAMES utf8mb4;\n";
echo "SET FOREIGN_KEY_CHECKS=0;\n\n";

$rows_per_batch = 500;

foreach ($tables as $table) {
    // Never dump the settings table's own maintenance_mode value in a way
    // that could accidentally be replayed with stale data on top of a
    // freshly seeded target -- actually simplest and safest is to just
    // dump every table uniformly, including settings; the target already
    // has correct defaults from setup.sql, which this will legitimately
    // overwrite with the source's real configured values, same as every
    // other table.
    $escaped_table = '`' . str_replace('`', '``', $table) . '`';

    $col_result = $conn->query("SHOW COLUMNS FROM {$escaped_table}");
    $columns = array_map(function ($row) { return $row['Field']; }, $col_result->fetch_all(MYSQLI_ASSOC));
    if (empty($columns)) {
        continue;
    }
    $column_list = implode(', ', array_map(function ($c) { return '`' . str_replace('`', '``', $c) . '`'; }, $columns));

    $count_row = $conn->query("SELECT COUNT(*) AS c FROM {$escaped_table}")->fetch_assoc();
    $row_count = (int) ($count_row['c'] ?? 0);

    echo "-- ----------------------------\n-- Table: {$table} ({$row_count} row(s))\n-- ----------------------------\n";

    if ($row_count === 0) {
        echo "\n";
        continue;
    }

    $offset = 0;
    while ($offset < $row_count) {
        $result = $conn->query("SELECT * FROM {$escaped_table} LIMIT {$rows_per_batch} OFFSET {$offset}");
        $value_rows = [];
        while ($row = $result->fetch_assoc()) {
            $values = array_map(function ($v) use ($conn) {
                if ($v === null) {
                    return 'NULL';
                }
                return "'" . $conn->real_escape_string((string) $v) . "'";
            }, $row);
            $value_rows[] = '(' . implode(', ', $values) . ')';
        }
        if ($value_rows) {
            echo "INSERT INTO {$escaped_table} ({$column_list}) VALUES\n" . implode(",\n", $value_rows) . ";\n";
        }
        $offset += $rows_per_batch;
    }
    echo "\n";
}

echo "SET FOREIGN_KEY_CHECKS=1;\n";

$conn->close();
