<?php
/**
 * Admin dashboard: system-wide overview.
 *
 * Read-only summary of the whole platform -- user counts by role, exam and
 * submission totals, and the most recent sign-ups. All figures come from
 * simple aggregate queries so this stays cheap even as data grows.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';

require_admin();

$conn = db_connect();
$admin_id = (int) $_SESSION['user_id'];

// Cache the admin's own name for the sidebar.
$stmt = $conn->prepare("SELECT username FROM users WHERE id = ?");
$stmt->bind_param('i', $admin_id);
$stmt->execute();
$_SESSION['admin_name'] = $stmt->get_result()->fetch_assoc()['username'] ?? 'Administrator';
$stmt->close();

/** Single scalar helper for the count cards. */
function scalar(mysqli $conn, string $sql): int
{
    $res = $conn->query($sql);
    $row = $res ? $res->fetch_row() : [0];
    return (int) ($row[0] ?? 0);
}

$total_users    = scalar($conn, "SELECT COUNT(*) FROM users");
$total_students = scalar($conn, "SELECT COUNT(*) FROM users WHERE role = 'student'");
$total_teachers = scalar($conn, "SELECT COUNT(*) FROM users WHERE role = 'teacher'");
$total_admins   = scalar($conn, "SELECT COUNT(*) FROM users WHERE role = 'admin'");
$total_parents  = scalar($conn, "SELECT COUNT(*) FROM users WHERE role = 'parent'");
$total_exams    = scalar($conn, "SELECT COUNT(*) FROM exams");
$published_exams = scalar($conn, "SELECT COUNT(*) FROM exams WHERE status IN ('published','republished')");
$total_questions = scalar($conn, "SELECT COUNT(*) FROM questions");
$total_submissions = scalar($conn, "SELECT COUNT(*) FROM exam_submissions");

// Recent sign-ups.
$recent = $conn->query("SELECT id, username, email, role, created_at FROM users ORDER BY created_at DESC, id DESC LIMIT 8");

// --------------------------------------------------------------------
// Analytics: pass-rate trend over time + weakest topics, system-wide.
//
// Pass rate is computed the same way every other results page does --
// compute_exam_score() per submission -- rather than a pure-SQL
// approximation, so it stays consistent with what a teacher/student
// actually sees (negative marking, partial credit, etc. all included).
// Looping per submission is fine at this app's demo/small-school scale
// (same tradeoff already made in teacher/view_results.php); capped to the
// most recent 500 graded submissions so a much larger dataset doesn't slow
// this dashboard down. See ROADMAP.md's "Index/perf review" item.
// --------------------------------------------------------------------
require_once __DIR__ . '/../includes/functions.php';

$trend_weeks = []; // 'YYYY-Www' => ['pass' => n, 'total' => n, 'percent_sum' => f]
try {
    $trend_stmt = $conn->prepare("
        SELECT es.id, es.exam_id, es.submitted_at, e.pass_percentage
        FROM exam_submissions es
        JOIN exams e ON es.exam_id = e.id
        WHERE es.status = 'graded' AND es.submitted_at IS NOT NULL
        ORDER BY es.submitted_at DESC
        LIMIT 500
    ");
    $trend_stmt->execute();
    $trend_rows = $trend_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $trend_stmt->close();

    foreach ($trend_rows as $row) {
        $score = compute_exam_score($conn, (int) $row['exam_id'], (int) $row['id']);
        if (!$score['fully_graded']) {
            continue;
        }
        $week_key = date('o-\WW', strtotime($row['submitted_at']));
        if (!isset($trend_weeks[$week_key])) {
            $trend_weeks[$week_key] = ['pass' => 0, 'total' => 0, 'percent_sum' => 0.0];
        }
        $trend_weeks[$week_key]['total']++;
        $trend_weeks[$week_key]['percent_sum'] += $score['percent'];
        if (exam_pass_status($score['percent'], (float) $row['pass_percentage'])['status'] === 'pass') {
            $trend_weeks[$week_key]['pass']++;
        }
    }
    ksort($trend_weeks);
    $trend_weeks = array_slice($trend_weeks, -12, null, true); // last 12 weeks with data
} catch (mysqli_sql_exception $e) {
    error_log('admin/dashboard.php: pass-rate trend query failed: ' . $e->getMessage());
}

$trend_labels = array_keys($trend_weeks);
$trend_pass_rates = array_map(function ($w) {
    return $w['total'] > 0 ? round(($w['pass'] / $w['total']) * 100, 1) : 0;
}, $trend_weeks);
$trend_avg_percent = array_map(function ($w) {
    return $w['total'] > 0 ? round($w['percent_sum'] / $w['total'], 1) : 0;
}, $trend_weeks);

// Weakest topics, system-wide: correctness % on option-based (mcq/
// true_false) answers only -- text/essay answers aren't binary-correct so
// they're excluded from this metric on purpose. Topics with fewer than 3
// attempts are excluded to avoid one lucky/unlucky guess skewing the list.
$weak_topics = [];
try {
    $weak_stmt = $conn->query("
        SELECT q.topic,
               COUNT(*) AS attempts,
               SUM(CASE WHEN qo.is_correct = 1 THEN 1 ELSE 0 END) AS correct
        FROM student_answers sa
        JOIN questions q ON sa.question_id = q.id
        JOIN question_options qo ON sa.selected_option_id = qo.id
        WHERE q.topic IS NOT NULL AND q.topic != ''
        GROUP BY q.topic
        HAVING COUNT(*) >= 3
        ORDER BY (SUM(CASE WHEN qo.is_correct = 1 THEN 1 ELSE 0 END) / COUNT(*)) ASC
        LIMIT 8
    ");
    $weak_topics = $weak_stmt ? $weak_stmt->fetch_all(MYSQLI_ASSOC) : [];
} catch (mysqli_sql_exception $e) {
    error_log('admin/dashboard.php: weak-topics query failed: ' . $e->getMessage());
}

require_once __DIR__ . '/partials.php';
admin_layout_top('Admin Dashboard', 'dashboard');
?>

<?php if (isset($_GET['success'])): ?>
    <div class="alert alert-success" id="alertMessage"><?php echo htmlspecialchars($_GET['success']); ?></div>
<?php endif; ?>
<?php if (isset($_GET['error'])): ?>
    <div class="alert alert-danger" id="alertMessage"><?php echo htmlspecialchars($_GET['error']); ?></div>
<?php endif; ?>

<div class="dashboard-header text-start">
    <h2 class="welcome-text mb-1"><i class="bi bi-shield-lock"></i> Welcome, <?php echo htmlspecialchars($_SESSION['admin_name']); ?></h2>
    <p class="text-muted mb-0">Platform overview and management</p>
</div>

<div class="exam-stats">
    <a href="<?php echo SITE_URL; ?>/admin/manage_users.php" class="stats-box">
        <h5><i class="bi bi-people"></i> Total Users</h5>
        <p class="total-exams"><?php echo $total_users; ?></p>
    </a>
    <a href="<?php echo SITE_URL; ?>/admin/manage_users.php?role=student" class="stats-box">
        <h5><i class="bi bi-mortarboard"></i> Students</h5>
        <p class="taken-exams"><?php echo $total_students; ?></p>
    </a>
    <a href="<?php echo SITE_URL; ?>/admin/manage_users.php?role=teacher" class="stats-box">
        <h5><i class="bi bi-person-video3"></i> Teachers</h5>
        <p class="published-exams"><?php echo $total_teachers; ?></p>
    </a>
    <a href="<?php echo SITE_URL; ?>/admin/manage_users.php?role=admin" class="stats-box">
        <h5><i class="bi bi-shield-check"></i> Admins</h5>
        <p class="assigned-questions"><?php echo $total_admins; ?></p>
    </a>
    <a href="<?php echo SITE_URL; ?>/admin/manage_users.php?role=parent" class="stats-box">
        <h5><i class="bi bi-person-hearts"></i> Parents</h5>
        <p class="missed-exams"><?php echo $total_parents; ?></p>
    </a>
</div>

<div class="exam-stats">
    <div class="stats-box" style="cursor: default;">
        <h5><i class="bi bi-journal-text"></i> Total Exams</h5>
        <p class="total-exams"><?php echo $total_exams; ?></p>
    </div>
    <div class="stats-box" style="cursor: default;">
        <h5><i class="bi bi-check-circle"></i> Published Exams</h5>
        <p class="published-exams"><?php echo $published_exams; ?></p>
    </div>
    <div class="stats-box" style="cursor: default;">
        <h5><i class="bi bi-question-circle"></i> Total Questions</h5>
        <p class="total-questions"><?php echo $total_questions; ?></p>
    </div>
    <div class="stats-box" style="cursor: default;">
        <h5><i class="bi bi-pencil-square"></i> Submissions</h5>
        <p class="near-deadline-exams"><?php echo $total_submissions; ?></p>
    </div>
</div>


<div class="row">
    <div class="col-md-6">
        <div class="chart-card">
            <h5><i class="bi bi-pie-chart"></i> Users by Role</h5>
            <div class="chart-card-canvas-wrap"><canvas id="usersByRoleChart"></canvas></div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="chart-card">
            <h5><i class="bi bi-bar-chart"></i> Exams by Status</h5>
            <div class="chart-card-canvas-wrap"><canvas id="examsByStatusChart"></canvas></div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-6">
        <div class="chart-card">
            <h5><i class="bi bi-graph-up"></i> Pass Rate Trend (last <?php echo count($trend_labels); ?> weeks with data)</h5>
            <?php if (empty($trend_labels)): ?>
                <p class="text-muted text-center mb-0 py-4">Not enough graded, submitted exams yet to chart a trend.</p>
            <?php else: ?>
                <div class="chart-card-canvas-wrap"><canvas id="passRateTrendChart"></canvas></div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-md-6">
        <div class="chart-card">
            <h5><i class="bi bi-exclamation-triangle"></i> Weakest Topics (system-wide)</h5>
            <?php if (empty($weak_topics)): ?>
                <p class="text-muted text-center mb-0 py-4">Not enough MCQ/True-False attempts yet per topic (need 3+) to surface weak spots.</p>
            <?php else: ?>
                <div class="chart-card-canvas-wrap"><canvas id="weakTopicsChart"></canvas></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card mt-2">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-clock-history"></i> Recent Sign-ups</span>
        <a href="<?php echo SITE_URL; ?>/admin/manage_users.php" class="btn btn-sm btn-outline-primary">View all users</a>
    </div>
    <div class="card-body">
        <?php if (!$recent || $recent->num_rows === 0): ?>
            <p class="text-muted text-center mb-0">No users yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr><th>#</th><th>Username</th><th>Email</th><th>Role</th><th>Joined</th></tr>
                    </thead>
                    <tbody>
                        <?php $i = 1; while ($u = $recent->fetch_assoc()): ?>
                            <tr>
                                <td><?php echo $i++; ?></td>
                                <td><?php echo htmlspecialchars($u['username']); ?></td>
                                <td><?php echo htmlspecialchars($u['email'] ?: '—'); ?></td>
                                <td><span class="role-pill role-<?php echo htmlspecialchars($u['role']); ?>"><?php echo htmlspecialchars(ucfirst($u['role'])); ?></span></td>
                                <td><?php echo $u['created_at'] ? date('M j, Y', strtotime($u['created_at'])) : '—'; ?></td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.4/chart.umd.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const brand = '#4f46e5', secondary = '#6366f1', success = '#16a34a', warning = '#d97706', info = '#0891b2', purple = '#7c3aed';

    new Chart(document.getElementById('usersByRoleChart'), {
        type: 'doughnut',
        data: {
            labels: ['Students', 'Teachers', 'Admins', 'Parents'],
            datasets: [{
                data: [<?php echo (int) $total_students; ?>, <?php echo (int) $total_teachers; ?>, <?php echo (int) $total_admins; ?>, <?php echo (int) $total_parents; ?>],
                backgroundColor: [success, brand, purple, warning],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 12 } } } }
        }
    });

    new Chart(document.getElementById('examsByStatusChart'), {
        type: 'bar',
        data: {
            labels: ['Draft', 'Published'],
            datasets: [{
                label: 'Exams',
                data: [<?php echo (int) ($total_exams - $published_exams); ?>, <?php echo (int) $published_exams; ?>],
                backgroundColor: [warning, success],
                borderRadius: 6,
                maxBarThickness: 60
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
        }
    });

    <?php if (!empty($trend_labels)): ?>
    new Chart(document.getElementById('passRateTrendChart'), {
        type: 'line',
        data: {
            labels: <?php echo json_encode(array_values($trend_labels)); ?>,
            datasets: [
                {
                    label: 'Pass rate %',
                    data: <?php echo json_encode(array_values($trend_pass_rates)); ?>,
                    borderColor: success,
                    backgroundColor: success,
                    tension: 0.3
                },
                {
                    label: 'Avg score %',
                    data: <?php echo json_encode(array_values($trend_avg_percent)); ?>,
                    borderColor: brand,
                    backgroundColor: brand,
                    tension: 0.3
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 12 } } } },
            scales: { y: { beginAtZero: true, max: 100, ticks: { precision: 0 } } }
        }
    });
    <?php endif; ?>

    <?php if (!empty($weak_topics)): ?>
    new Chart(document.getElementById('weakTopicsChart'), {
        type: 'bar',
        data: {
            labels: <?php echo json_encode(array_map(function ($t) { return $t['topic']; }, $weak_topics)); ?>,
            datasets: [{
                label: 'Correctness %',
                data: <?php echo json_encode(array_map(function ($t) { return round(($t['correct'] / max(1, $t['attempts'])) * 100, 1); }, $weak_topics)); ?>,
                backgroundColor: warning,
                borderRadius: 6
            }]
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { x: { beginAtZero: true, max: 100, ticks: { precision: 0 } } }
        }
    });
    <?php endif; ?>
});
</script>

<?php
admin_layout_bottom();
$conn->close();
