<?php
/**
 * Bulk demo-data seeder: 1 Super Admin, 1 Admin, 5 HODs, 3 Examiners,
 * 10 Teachers, 100 Students -- plus the minimum supporting academic
 * structure (departments, subjects, classes) needed for those accounts'
 * dashboards to show real data instead of empty states.
 *
 * Safe to re-run: every insert is either ON DUPLICATE KEY UPDATE (users,
 * departments, teacher_profiles, student_profiles -- all have a real
 * unique key) or existence-checked first (subjects, classes -- neither
 * has a unique key on name in the schema, so a blind re-run would
 * duplicate them otherwise).
 *
 * Run once after `setup.sql`/migrations are all applied:
 *   docker compose exec app php seed_dummy_data.php
 *   -- or, outside Docker --
 *   php seed_dummy_data.php
 *
 * Every account's password follows one predictable pattern so they're
 * easy to hand out for a demo/test pass:
 *   superadmin1        / SuperAdmin@123
 *   admin1              / Admin@123
 *   hod1 .. hod5        / Hod@123
 *   examiner1 .. examiner3 / Examiner@123
 *   teacher1 .. teacher10   / Teacher@123
 *   student1 .. student100  / Student@123
 * (teacher1/student1/admin1 are the same demo rows setup.sql already
 * creates -- this script just fills in a real password hash and links
 * them into the class/department structure below, it doesn't duplicate
 * them.)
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

function find_or_create_subject(mysqli $conn, string $name, ?string $code, int $departmentId, int $semesterId): int {
    $find = $conn->prepare("SELECT id FROM subjects WHERE name = ? AND department_id = ? LIMIT 1");
    $find->bind_param('si', $name, $departmentId);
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

function find_or_create_class(mysqli $conn, string $name, string $academicYear, int $departmentId, int $semesterId, int $createdBy): int {
    $find = $conn->prepare("SELECT id FROM classes WHERE name = ? LIMIT 1");
    $find->bind_param('s', $name);
    $find->execute();
    $existing = $find->get_result()->fetch_assoc();
    $find->close();
    if ($existing) {
        return (int) $existing['id'];
    }

    $insert = $conn->prepare("INSERT INTO classes (name, academic_year, department_id, semester_id, created_by) VALUES (?, ?, ?, ?, ?)");
    $insert->bind_param('ssiii', $name, $academicYear, $departmentId, $semesterId, $createdBy);
    $insert->execute();
    $insert->close();
    return (int) $conn->insert_id;
}

echo "== 1. Super Admin + Admin ==\n";
$super_admin_id = upsert_user($conn, 'superadmin1', 'SuperAdmin@123', 'super_admin', 'superadmin1@example.com');
$admin_id = upsert_user($conn, 'admin1', 'Admin@123', 'admin', 'admin1@example.com');
echo "  superadmin1 / SuperAdmin@123\n  admin1 / Admin@123\n";

echo "== 2. 5 HODs ==\n";
$hod_ids = [];
for ($i = 1; $i <= 5; $i++) {
    $hod_ids[] = upsert_user($conn, "hod{$i}", 'Hod@123', 'hod', "hod{$i}@example.com");
}
echo "  hod1..hod5 / Hod@123\n";

echo "== 3. 3 Examiners ==\n";
for ($i = 1; $i <= 3; $i++) {
    upsert_user($conn, "examiner{$i}", 'Examiner@123', 'examiner', "examiner{$i}@example.com");
}
echo "  examiner1..examiner3 / Examiner@123\n";

echo "== 4. 5 Departments (one per HOD) ==\n";
$department_defs = [
    ['name' => 'Computer Science', 'short' => 'CSE'],
    ['name' => 'Electronics & Communication', 'short' => 'ECE'],
    ['name' => 'Mechanical Engineering', 'short' => 'MECH'],
    ['name' => 'Civil Engineering', 'short' => 'CIVIL'],
    ['name' => 'Business Administration', 'short' => 'BBA'],
];
$department_ids = [];
foreach ($department_defs as $idx => $dept) {
    $hodId = $hod_ids[$idx];
    $stmt = $conn->prepare(
        "INSERT INTO departments (name, hod_id) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE hod_id = VALUES(hod_id)"
    );
    $stmt->bind_param('si', $dept['name'], $hodId);
    $stmt->execute();
    $stmt->close();

    $find = $conn->prepare("SELECT id FROM departments WHERE name = ?");
    $find->bind_param('s', $dept['name']);
    $find->execute();
    $department_ids[] = (int) $find->get_result()->fetch_assoc()['id'];
    $find->close();
    echo "  {$dept['name']} -> hod{$idx}[+1] assigned\n";
}

echo "== 5. 10 Subjects (2 per department) ==\n";
$subject_names_by_dept = [
    ['Data Structures', 'Database Management Systems'],
    ['Digital Electronics', 'Signals & Systems'],
    ['Thermodynamics', 'Machine Design'],
    ['Structural Analysis', 'Surveying'],
    ['Financial Accounting', 'Marketing Management'],
];
$subject_ids_by_dept = [];
foreach ($department_defs as $idx => $dept) {
    $deptId = $department_ids[$idx];
    $subject_ids_by_dept[$idx] = [];
    foreach ($subject_names_by_dept[$idx] as $sIdx => $subjectName) {
        $code = $dept['short'] . '10' . ($sIdx + 1);
        $semesterId = ($idx % 8) + 1;
        $subject_ids_by_dept[$idx][] = find_or_create_subject($conn, $subjectName, $code, $deptId, $semesterId);
    }
}
echo "  10 subjects ready\n";

echo "== 6. 10 Teachers (2 per department) ==\n";
$teacher_ids_by_dept = [];
$teacher_counter = 1;
$designations = ['Assistant Professor', 'Associate Professor'];
foreach ($department_defs as $idx => $dept) {
    $teacher_ids_by_dept[$idx] = [];
    for ($t = 0; $t < 2; $t++) {
        $username = "teacher{$teacher_counter}";
        $teacherId = upsert_user($conn, $username, 'Teacher@123', 'teacher', "{$username}@example.com");
        $teacher_ids_by_dept[$idx][] = $teacherId;

        $employeeId = 'EMP' . str_pad((string) (1000 + $teacher_counter), 4, '0', STR_PAD_LEFT);
        $designation = $designations[$t];
        $officeHours = 'Mon-Fri 2:00 PM - 4:00 PM';
        $phone = '9' . str_pad((string) (100000000 + $teacher_counter), 9, '0', STR_PAD_LEFT);
        $deptId = $department_ids[$idx];

        $tp_stmt = $conn->prepare(
            "INSERT INTO teacher_profiles (user_id, employee_id, designation, department_id, office_hours, phone)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE employee_id = VALUES(employee_id), designation = VALUES(designation),
                 department_id = VALUES(department_id), office_hours = VALUES(office_hours), phone = VALUES(phone)"
        );
        $tp_stmt->bind_param('ississ', $teacherId, $employeeId, $designation, $deptId, $officeHours, $phone);
        $tp_stmt->execute();
        $tp_stmt->close();

        $teacher_counter++;
    }
}
echo "  teacher1..teacher10 / Teacher@123\n";

echo "== 7. 10 Classes (2 sections per department) ==\n";
$class_ids_by_dept = [];
foreach ($department_defs as $idx => $dept) {
    $deptId = $department_ids[$idx];
    $semesterId = ($idx % 8) + 1;
    $class_ids_by_dept[$idx] = [];
    foreach (['A', 'B'] as $section) {
        $className = "{$dept['short']}-{$section}";
        $classId = find_or_create_class($conn, $className, '2026-2027', $deptId, $semesterId, $admin_id);
        $class_ids_by_dept[$idx][] = $classId;

        // Assign both of this department's teachers to every section --
        // small demo dataset, doesn't need one-teacher-per-subject fidelity.
        foreach ($teacher_ids_by_dept[$idx] as $teacherId) {
            $ct_stmt = $conn->prepare("INSERT IGNORE INTO class_teachers (class_id, teacher_id) VALUES (?, ?)");
            $ct_stmt->bind_param('ii', $classId, $teacherId);
            $ct_stmt->execute();
            $ct_stmt->close();
        }
    }
}
echo "  10 classes ready, teachers assigned\n";

echo "== 8. 100 Students (10 per class) ==\n";
// This schema has no "full name" column anywhere (users/student_profiles
// only store `username`) -- the surname pool below exists purely to make
// guardian_name look like a real person instead of "Guardian of student42".
$last_names = [
    'Sharma', 'Verma', 'Gupta', 'Singh', 'Kumar', 'Patel', 'Reddy', 'Nair', 'Iyer', 'Rao',
    'Mehta', 'Joshi', 'Behera', 'Das', 'Mishra', 'Pandey', 'Yadav', 'Chauhan', 'Bhatt', 'Malhotra',
];

$student_counter = 1;
foreach ($department_defs as $idx => $dept) {
    foreach ($class_ids_by_dept[$idx] as $sectionIdx => $classId) {
        $section = $sectionIdx === 0 ? 'A' : 'B';
        for ($rollInSection = 1; $rollInSection <= 10; $rollInSection++) {
            $username = "student{$student_counter}";
            $studentId = upsert_user($conn, $username, 'Student@123', 'student', "{$username}@example.com");

            // Link into the class, and force teacher1/student1's original
            // setup.sql row into this same structure instead of floating
            // unassigned.
            $set_class_stmt = $conn->prepare("UPDATE users SET class_id = ? WHERE id = ?");
            $set_class_stmt->bind_param('ii', $classId, $studentId);
            $set_class_stmt->execute();
            $set_class_stmt->close();

            $lastName = $last_names[($student_counter * 3) % count($last_names)];
            $rollNumber = "{$dept['short']}-{$section}-" . str_pad((string) $rollInSection, 2, '0', STR_PAD_LEFT);
            $registrationNumber = '2026' . str_pad((string) $student_counter, 4, '0', STR_PAD_LEFT);
            $batch = '2026-2030';
            $admissionYear = 2026;
            $gender = ($student_counter % 2 === 0) ? 'female' : 'male';
            $phone = '8' . str_pad((string) (200000000 + $student_counter), 9, '0', STR_PAD_LEFT);
            // Display name isn't a `users`/`student_profiles` column in this
            // schema (username is the only identifier) -- $lastName above
            // only drives this guardian_name field, assuming a same-surname
            // parent, which is the one place a generated name is actually used.
            $guardianName = (($student_counter % 2 === 0) ? 'Mr. ' : 'Mrs. ') . $lastName;
            $guardianPhone = '7' . str_pad((string) (300000000 + $student_counter), 9, '0', STR_PAD_LEFT);

            $sp_stmt = $conn->prepare(
                "INSERT INTO student_profiles
                    (user_id, roll_number, registration_number, batch, admission_year, gender, phone, guardian_name, guardian_phone)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE roll_number = VALUES(roll_number), registration_number = VALUES(registration_number),
                     batch = VALUES(batch), admission_year = VALUES(admission_year), gender = VALUES(gender),
                     phone = VALUES(phone), guardian_name = VALUES(guardian_name), guardian_phone = VALUES(guardian_phone)"
            );
            $sp_stmt->bind_param('isssissss', $studentId, $rollNumber, $registrationNumber, $batch, $admissionYear, $gender, $phone, $guardianName, $guardianPhone);
            $sp_stmt->execute();
            $sp_stmt->close();

            $student_counter++;
        }
    }
}
echo "  student1..student100 / Student@123\n";

$conn->close();

echo "\nDone. " . ($student_counter - 1) . " students, 10 teachers, 5 HODs, 3 examiners, 1 admin, 1 super admin seeded.\n";
echo "Every dashboard (super admin/admin/HOD/examiner/teacher/student) now has real linked data to show.\n";
