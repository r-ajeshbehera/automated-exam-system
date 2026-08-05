<?php
/**
 * Shared certificate-of-achievement rendering for one passed, fully graded
 * (and, if the exam requires it, examiner-approved) exam result. Same
 * print-CSS-only approach as includes/report_card_render.php -- no PDF
 * library, "Save as PDF" is the browser's own print dialog.
 *
 * $meta: ['student_name'=>, 'exam_title'=>, 'teacher_name'=>,
 *         'submitted_at'=>string (DB datetime), 'percent'=>string,
 *         'grade'=>string, 'certificate_id'=>string]
 */
function render_certificate_html(array $meta): void {
    ?>
    <div class="certificate">
        <div class="certificate-border">
            <div class="certificate-header">
                <div class="certificate-org">Automated Exam System</div>
                <div class="certificate-title">Certificate of Achievement</div>
            </div>
            <div class="certificate-body">
                <p class="certificate-line">This certifies that</p>
                <p class="certificate-name"><?php echo htmlspecialchars($meta['student_name']); ?></p>
                <p class="certificate-line">has successfully passed</p>
                <p class="certificate-exam"><?php echo htmlspecialchars($meta['exam_title']); ?></p>
                <p class="certificate-line">with a score of <strong><?php echo htmlspecialchars($meta['percent']); ?>%</strong> (Grade <strong><?php echo htmlspecialchars($meta['grade']); ?></strong>)</p>
            </div>
            <div class="certificate-footer">
                <div class="certificate-sign-block">
                    <div class="certificate-sign-line">&nbsp;</div>
                    <div class="certificate-sign-label"><?php echo htmlspecialchars($meta['teacher_name']); ?><br>Instructor</div>
                </div>
                <div class="certificate-seal"><i class="bi bi-patch-check-fill"></i></div>
                <div class="certificate-sign-block">
                    <div class="certificate-sign-line"><?php echo date('F j, Y', strtotime($meta['submitted_at'])); ?></div>
                    <div class="certificate-sign-label">Date Issued</div>
                </div>
            </div>
            <div class="certificate-id">Certificate ID: <?php echo htmlspecialchars($meta['certificate_id']); ?></div>
        </div>
    </div>
    <?php
}
