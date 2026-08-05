<?php
/**
 * Shared report-card rendering, used by student/report_card.php,
 * teacher/report_card.php and parent/report_card.php.
 *
 * No PDF library is used -- "Save as PDF" is just the browser's own print
 * dialog against the @media print rules in assets/css/style.css (see that
 * file for why: a real PDF library can't be installed/exercised in this
 * environment, and browser print-to-PDF needs no server dependency at
 * all, which is arguably more portable for a school with modest hosting).
 *
 * $meta: ['student_name'=>, 'class_name'=>?, 'scope_label'=>string, 'generated_for'=>string]
 * $rows: list of ['title'=>, 'teacher_name'=>, 'submitted_at'=>, 'score'=>compute_exam_score() array, 'grade'=>, 'pass'=>exam_pass_status() array]
 */
function render_report_card_html(array $meta, array $rows): void {
    $graded_rows = array_filter($rows, function ($r) { return $r['score']['fully_graded']; });
    $overall_percent = null;
    $overall_grade = null;
    if (!empty($graded_rows)) {
        $total_earned = array_sum(array_map(function ($r) { return $r['score']['earned']; }, $graded_rows));
        $total_possible = array_sum(array_map(function ($r) { return $r['score']['total']; }, $graded_rows));
        $overall_percent = $total_possible > 0 ? round(($total_earned / $total_possible) * 100, 2) : 0.0;
        $overall_grade = exam_grade_letter($overall_percent);
    }
    $pass_count = count(array_filter($graded_rows, function ($r) { return $r['pass']['status'] === 'pass'; }));
    ?>
    <div class="report-card">
        <div class="report-card-header">
            <div>
                <h2><?php echo htmlspecialchars($meta['student_name']); ?></h2>
                <div class="report-card-meta">
                    <?php if (!empty($meta['class_name'])): ?><?php echo htmlspecialchars($meta['class_name']); ?> &middot; <?php endif; ?>
                    <?php echo htmlspecialchars($meta['scope_label']); ?>
                </div>
            </div>
            <div class="report-card-meta text-end">
                <div>Automated Exam System</div>
                <div>Generated <?php echo date('F j, Y'); ?></div>
            </div>
        </div>

        <div class="report-card-summary">
            <div class="stat">
                <h6>Exams Completed</h6>
                <p><?php echo count($rows); ?></p>
            </div>
            <div class="stat">
                <h6>Overall Percentage</h6>
                <p><?php echo $overall_percent !== null ? number_format($overall_percent, 2) . '%' : 'Pending'; ?></p>
            </div>
            <div class="stat">
                <h6>Overall Grade</h6>
                <p><?php echo $overall_grade ?? '—'; ?></p>
            </div>
            <div class="stat">
                <h6>Passed</h6>
                <p><?php echo $pass_count; ?> / <?php echo count($graded_rows); ?></p>
            </div>
        </div>

        <?php if (empty($rows)): ?>
            <p class="text-muted text-center py-4">No completed exams to report yet.</p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>Exam</th>
                        <th>Teacher</th>
                        <th>Submitted</th>
                        <th>Marks</th>
                        <th>Percentage</th>
                        <th>Grade</th>
                        <th>Result</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($r['title']); ?></td>
                            <td><?php echo htmlspecialchars($r['teacher_name']); ?></td>
                            <td><?php echo date('M j, Y', strtotime($r['submitted_at'])); ?></td>
                            <td><?php echo number_format($r['score']['earned'], 2) . ' / ' . number_format($r['score']['total'], 2); ?></td>
                            <?php if ($r['score']['fully_graded']): ?>
                                <td><?php echo number_format($r['score']['percent'], 2); ?>%</td>
                                <td><?php echo htmlspecialchars($r['grade']); ?></td>
                                <td><?php echo htmlspecialchars($r['pass']['label']); ?></td>
                            <?php else: ?>
                                <td colspan="3">Pending grading</td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <div class="report-card-footer">
            This report card was generated automatically by the Automated Exam System and reflects results recorded in the system as of the generation date above.
        </div>
    </div>
    <?php
}
