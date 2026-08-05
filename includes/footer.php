<?php
// includes/footer.php
//
// Renders its own <footer> element -- callers must NOT wrap this include in
// their own <footer class="footer">...</footer> tag (a real bug found and
// fixed sitewide: ~15 pages used to do that, producing an invalid nested
// <footer><footer>...</footer></footer> and, since both the outer wrapper
// and this file's own tag match the same `.footer, footer` CSS rule, a
// visibly doubled border/padding on every affected page).
//
// A page that needs an extra class on the footer (e.g. "no-print" on
// report cards/certificates/ID cards, so it's hidden when printing) sets
// $footer_extra_class = 'no-print' before requiring this file, instead of
// adding its own wrapping tag (see student/report_card.php for a real
// example of the calling side).
//
// NOTE: never put a literal PHP closing tag inside a // comment in this
// file. PHP ends parsing at the closing-tag sequence even inside a
// single-line comment, which is exactly the bug that used to live here:
// an example snippet in this docblock closed PHP mode early and made the
// real code below print as literal text on every page that includes this
// file.
$footer_classes = trim('footer ' . ($footer_extra_class ?? ''));
?>

<footer class="<?php echo htmlspecialchars($footer_classes); ?>">
    <div class="container text-center">
        <p class="footer-text mb-0">© <?php echo date('Y'); ?> AES | All Rights Reserved | Designed by <a href="https://github.com/r-ajeshbehera" target="_blank"><u>Rajesh Behera.</u></a></p>
    </div>
</footer>
<?php // Styling for .footer/.footer-text lives in assets/css/style.css now -- every page that includes this file already links that stylesheet. ?>
