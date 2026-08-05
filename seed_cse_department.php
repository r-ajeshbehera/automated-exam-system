<?php
/**
 * Focused demo-data seeder for a single department: 1 Super Admin, 1
 * Admin, 1 HOD, 3 Teachers, one "Computer Science" department, all 6 of
 * its first six semesters, and 5 subjects under each semester (30
 * subjects total).
 *
 * This is a smaller, single-department companion to seed_dummy_data.php
 * (which seeds 5 departments/100 students/etc.) -- run this one instead
 * if you just want a realistic academic hierarchy for one department
 * without the rest of the multi-department dataset. Safe to run either
 * one, or both (both are idempotent and only touch rows they own; if
 * you've already run seed_dummy_data.php, this script will just point
 * the existing "Computer Science" department at the HOD created here and
 * add 30 subjects alongside whatever that script already created).
 *
 * Run once after `setup.sql`/migrations are all applied:
 *   docker compose exec app php seed_cse_department.php
 *   -- or, outside Docker --
 *   php seed_cse_department.php
 *
 * Accounts created (super admin/admin reuse the same singleton usernames
 * seed_dummy_data.php uses, since a site only needs one of each):
 *   superadmin1   / SuperAdmin@123
 *   admin1        / Admin@123
 *   cse_hod1      / Hod@123
 *   cse_teacher1..cse_teacher3 / Teacher@123
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';

$conn = db_connect();

function upsert_user(mysqli $conn, string $username, string $password, string $role, string $email): int {
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare(
        "INSERT INTO users (username, password, role, email) VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE password = VALUES(password), role = VALUES(role), email = VALUES(email)"
    );
    $stmt->bind_param('ssss', $username, $hash, $role, $email);
    $stmt->execute();
    $stmt->close();

    $id_stmt = $conn->prepare("SELECT id FROM users WHERE username = ?");
    $id_stmt->bind_param('s', $username);
    $id_stmt->execute();
    $id = (int) $id_stmt->get_result()->fetch_assoc()['id'];
    $id_stmt->close();
    return $id;
}

function find_or_create_semester(mysqli $conn, string $name, int $sortOrder): int {
    $find = $conn->prepare("SELECT id FROM semesters WHERE name = ? LIMIT 1");
    $find->bind_param('s', $name);
    $find->execute();
    $existing = $find->get_result()->fetch_assoc();
    $find->close();
    if ($existing) {
        return (int) $existing['id'];
    }

    $insert = $conn->prepare("INSERT INTO semesters (name, sort_order) VALUES (?, ?)");
    $insert->bind_param('si', $name, $sortOrder);
    $insert->execute();
    $insert->close();
    return (int) $conn->insert_id;
}

function find_or_create_subject(mysqli $conn, string $name, ?string $code, int $departmentId, int $semesterId): int {
    $find = $conn->prepare("SELECT id FROM subjects WHERE name = ? AND department_id = ? AND semester_id = ? LIMIT 1");
    $find->bind_param('sii', $name, $departmentId, $semesterId);
    $find->execute();
    $existing = $find->get_result()->fetch_assoc();
    $find->close();
    if ($existing) {
        return (int) $existing['id'];
    }

    $insert = $conn->prepare("INSERT INTO subjects (name, code, department_id, semester_id) VALUES (?, ?, ?, ?)");
    $insert->bind_param('ssii', $name, $code, $departmentId, $semesterId);
    $insert->execute();
    $insert->close();
    return (int) $conn->insert_id;
}

echo "== 1. Super Admin + Admin ==\n";
upsert_user($conn, 'superadmin1', 'SuperAdmin@123', 'super_admin', 'superadmin1@example.com');
upsert_user($conn, 'admin1', 'Admin@123', 'admin', 'admin1@example.com');
echo "  superadmin1 / SuperAdmin@123\n  admin1 / Admin@123\n";

echo "== 2. 1 HOD ==\n";
$hod_id = upsert_user($conn, 'cse_hod1', 'Hod@123', 'hod', 'cse_hod1@example.com');
echo "  cse_hod1 / Hod@123\n";

echo "== 3. Computer Science department ==\n";
$dept_name = 'Computer Science';
$dept_stmt = $conn->prepare(
    "INSERT INTO departments (name, hod_id) VALUES (?, ?)
     ON DUPLICATE KEY UPDATE hod_id = VALUES(hod_id)"
);
$dept_stmt->bind_param('si', $dept_name, $hod_id);
$dept_stmt->execute();
$dept_stmt->close();

$find_dept = $conn->prepare("SELECT id FROM departments WHERE name = ?");
$find_dept->bind_param('s', $dept_name);
$find_dept->execute();
$department_id = (int) $find_dept->get_result()->fetch_assoc()['id'];
$find_dept->close();
echo "  Computer Science -> cse_hod1 assigned\n";

echo "== 4. 3 Teachers ==\n";
$designations = ['Assistant Professor', 'Associate Professor', 'Professor'];
$teacher_ids = [];
for ($i = 1; $i <= 3; $i++) {
    $username = "cse_teacher{$i}";
    $teacherId = upsert_user($conn, $username, 'Teacher@123', 'teacher', "{$username}@example.com");
    $teacher_ids[] = $teacherId;

    $employeeId = 'CSE-EMP-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
    $designation = $designations[$i - 1];
    $officeHours = 'Mon-Fri 2:00 PM - 4:00 PM';
    $phone = '9' . str_pad((string) (900000000 + $i), 9, '0', STR_PAD_LEFT);

    $tp_stmt = $conn->prepare(
        "INSERT INTO teacher_profiles (user_id, employee_id, designation, department_id, office_hours, phone)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE employee_id = VALUES(employee_id), designation = VALUES(designation),
             department_id = VALUES(department_id), office_hours = VALUES(office_hours), phone = VALUES(phone)"
    );
    $tp_stmt->bind_param('ississ', $teacherId, $employeeId, $designation, $department_id, $officeHours, $phone);
    $tp_stmt->execute();
    $tp_stmt->close();
}
echo "  cse_teacher1..cse_teacher3 / Teacher@123\n";

echo "== 5. 6 Semesters, 5 subjects each (30 subjects) ==\n";
$semester_names = ['1st Semester', '2nd Semester', '3rd Semester', '4th Semester', '5th Semester', '6th Semester'];

$subjects_by_semester = [
    // Semester 1
    ['Mathematics I', 'Physics for Computer Engineering', 'Programming Fundamentals (C)', 'Digital Logic Design', 'Communication Skills'],
    // Semester 2
    ['Mathematics II', 'Data Structures', 'Object-Oriented Programming (Java)', 'Computer Organization', 'Environmental Science'],
    // Semester 3
    ['Discrete Mathematics', 'Database Management Systems', 'Operating Systems', 'Design and Analysis of Algorithms', 'Web Technologies'],
    // Semester 4
    ['Computer Networks', 'Software Engineering', 'Theory of Computation', 'Microprocessors', 'Probability and Statistics'],
    // Semester 5
    ['Compiler Design', 'Artificial Intelligence', 'Machine Learning', 'Cloud Computing', 'Cyber Security'],
    // Semester 6
    ['Distributed Systems', 'Big Data Analytics', 'Mobile Application Development', 'Internet of Things', 'Project Management'],
];

$subject_counter = 1;
foreach ($semester_names as $semIdx => $semesterName) {
    $semesterId = find_or_create_semester($conn, $semesterName, $semIdx + 1);

    foreach ($subjects_by_semester[$semIdx] as $subjectName) {
        $code = 'CS' . str_pad((string) (100 + $subject_counter), 3, '0', STR_PAD_LEFT);
        find_or_create_subject($conn, $subjectName, $code, $department_id, $semesterId);
        $subject_counter++;
    }
    echo "  {$semesterName}: 5 subjects ready\n";
}

$conn->close();

echo "\nDone. 1 super admin, 1 admin, 1 HOD, 3 teachers, 1 department (Computer Science),\n";
echo "6 semesters, 30 subjects (5 per semester) seeded.\n";
