<?php
/**
 * Shared "Announcements" widget for the student/teacher/parent dashboards.
 * Shows school-wide announcements (class_id NULL) plus, if a class id is
 * given, that class's own announcements too -- most recent first.
 *
 * Wrapped in try/catch so a database that hasn't had migration_tier2.sql
 * run yet (no `announcements` table) just shows nothing here instead of
 * crashing the whole dashboard -- same defensive pattern as the
 * notifications queries added for Tier 1.
 */
function render_announcements_widget(mysqli $conn, ?int $classId = null, int $limit = 5): void {
    $announcements = [];
    try {
        if ($classId) {
            $stmt = $conn->prepare("
                SELECT title, message, created_at
                FROM announcements
                WHERE class_id IS NULL OR class_id = ?
                ORDER BY created_at DESC
                LIMIT ?
            ");
            $stmt->bind_param('ii', $classId, $limit);
        } else {
            $stmt = $conn->prepare("
                SELECT title, message, created_at
                FROM announcements
                WHERE class_id IS NULL
                ORDER BY created_at DESC
                LIMIT ?
            ");
            $stmt->bind_param('i', $limit);
        }
        $stmt->execute();
        $announcements = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        error_log('render_announcements_widget: announcements table unavailable (has migration_tier2.sql been run?): ' . $e->getMessage());
        return;
    }

    if (empty($announcements)) {
        return;
    }
    ?>
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-megaphone"></i> Announcements</div>
        <div class="card-body">
            <?php foreach ($announcements as $a): ?>
                <div class="border-bottom pb-2 mb-2">
                    <strong><?php echo htmlspecialchars($a['title']); ?></strong>
                    <span class="text-muted small"> &middot; <?php echo date('M j, Y', strtotime($a['created_at'])); ?></span>
                    <div><?php echo nl2br(htmlspecialchars($a['message'])); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}
