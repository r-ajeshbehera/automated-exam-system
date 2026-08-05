/**
 * Shared dashboard sidebar toggle (student, teacher and admin dashboards).
 *
 * Previously each of the three dashboard shells hand-rolled its own copy of
 * this exact logic, and on desktop the sidebar was additionally forced
 * permanently open with the hamburger button hidden via CSS -- so the
 * button existed in the markup but did nothing above 992px wide.
 *
 * Behavior: the sidebar always starts hidden when a dashboard page loads
 * (right after login, or on any reload) -- clicking the hamburger button
 * opens it, and either the sidebar's own close button or clicking the
 * hamburger again closes it. This is intentionally the same at every
 * screen size, and intentionally not remembered between page loads.
 *
 * Expects the standard dashboard shell IDs: #sidebar, #menuToggle,
 * #sidebarClose, and #header/#mainContainer/#footer as the elements whose
 * width/margin should respond (content-shift vs content-full). Pages that
 * don't have all of these are handled gracefully -- missing elements are
 * just skipped.
 */
(function () {
    function initSidebar() {
        var sidebar = document.getElementById('sidebar');
        if (!sidebar) {
            return;
        }

        var menuToggle = document.getElementById('menuToggle');
        var sidebarClose = document.getElementById('sidebarClose');
        var shells = ['header', 'mainContainer', 'footer']
            .map(function (id) { return document.getElementById(id); })
            .filter(Boolean);

        function setOpen(open) {
            sidebar.classList.toggle('open', open);
            shells.forEach(function (el) {
                el.classList.toggle('content-shift', open);
                el.classList.toggle('content-full', !open);
            });
        }

        // Always start closed -- a fresh dashboard load (e.g. right after
        // login) shows the hamburger, not an already-open sidebar.
        setOpen(false);

        if (menuToggle) {
            menuToggle.addEventListener('click', function () {
                setOpen(!sidebar.classList.contains('open'));
            });
        }
        if (sidebarClose) {
            sidebarClose.addEventListener('click', function () {
                setOpen(false);
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSidebar);
    } else {
        initSidebar();
    }
})();
