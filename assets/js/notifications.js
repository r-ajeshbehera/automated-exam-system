/**
 * Notification dropdown behavior, shared by every dashboard that has a
 * notif-bell (teacher, student, admin -- see #notifMenu in
 * teacher/dashboard.php, student/dashboard.php, admin/partials.php).
 *
 * Handles, all against the #notifMenu present on the current page:
 *  - The small "x" in the dropdown header, to close the popup without
 *    hunting for empty space to click.
 *  - Per-item dismiss ("x" on a single notification) -- deletes just that
 *    one notification and removes it from the list in place.
 *  - "Mark all as read" / "Clear all" in the footer -- both act on every
 *    persisted (database-backed) notification at once. Only present when
 *    there's at least one persisted notification to act on (admin's
 *    dropdown, which is 100% derived/no persisted rows, never renders
 *    these two buttons at all -- see admin/partials.php).
 *
 * Every action degrades gracefully: these are plain <a href> / <button>
 * elements, so if the fetch() call fails for any reason the mark-all/
 * clear-all links still work as an ordinary full-page navigation (their
 * href already points at the real endpoint). Per-item dismiss has no
 * href fallback since it's a <button>, but the dropdown itself only opens
 * via Bootstrap's JS in the first place, so requiring JS here isn't a new
 * restriction.
 */
(function () {
    'use strict';

    function withAjaxParam(url) {
        return url + (url.indexOf('?') === -1 ? '?' : '&') + 'ajax=1';
    }

    function updateBadge(bellButton, delta) {
        if (!bellButton) return;
        var badge = bellButton.querySelector('.notif-badge');
        if (!badge) return;
        var current = badge.textContent === '9+' ? 10 : parseInt(badge.textContent, 10) || 0;
        var next = Math.max(0, current + delta);
        if (next <= 0) {
            badge.remove();
        } else {
            badge.textContent = next > 9 ? '9+' : String(next);
        }
    }

    function maybeShowEmptyState(menu) {
        var list = menu.querySelector('.notif-list');
        if (!list) return;
        var remaining = list.querySelectorAll('.notif-item').length;
        if (remaining === 0 && !list.querySelector('.notif-empty')) {
            var empty = document.createElement('div');
            empty.className = 'notif-empty';
            empty.innerHTML = '<i class="bi bi-check2-circle"></i> You\'re all caught up.';
            list.appendChild(empty);
        }
    }

    function maybeHideFooter(menu) {
        var footer = menu.querySelector('.notif-footer');
        if (!footer) return;
        var stillHasPersisted = menu.querySelectorAll('.notif-item[data-notif-id]').length > 0;
        if (!stillHasPersisted) {
            footer.remove();
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        var menu = document.getElementById('notifMenu');
        if (!menu) return;

        var bellButton = document.getElementById('notifBell');
        var closeBtn = document.getElementById('notifCloseBtn');

        if (closeBtn && bellButton && window.bootstrap && window.bootstrap.Dropdown) {
            closeBtn.addEventListener('click', function () {
                var instance = window.bootstrap.Dropdown.getOrCreateInstance(bellButton);
                instance.hide();
            });
        }

        // Per-item dismiss ("x" on one notification).
        menu.addEventListener('click', function (e) {
            var btn = e.target.closest('.notif-dismiss-btn');
            if (!btn) return;
            e.preventDefault();
            e.stopPropagation();

            var id = btn.getAttribute('data-id');
            var dismissUrl = menu.getAttribute('data-dismiss-url');
            if (!id || !dismissUrl) return;

            var item = btn.closest('.notif-item');
            btn.disabled = true;

            fetch(dismissUrl + '&id=' + encodeURIComponent(id) + '&ajax=1', { credentials: 'same-origin' })
                .then(function (res) { return res.text(); })
                .then(function (text) {
                    if (text.trim() === 'OK' && item) {
                        item.remove();
                        updateBadge(bellButton, -1);
                        maybeShowEmptyState(menu);
                        maybeHideFooter(menu);
                    } else {
                        btn.disabled = false;
                    }
                })
                .catch(function () { btn.disabled = false; });
        });

        // "Mark all as read" / "Clear all" -- both remove every
        // persisted notification from the dropdown in place.
        ['notifMarkAllBtn', 'notifClearAllBtn'].forEach(function (id) {
            var link = document.getElementById(id);
            if (!link) return;
            link.addEventListener('click', function (e) {
                e.preventDefault();
                var url = withAjaxParam(link.getAttribute('href'));
                fetch(url, { credentials: 'same-origin' })
                    .then(function (res) { return res.text(); })
                    .then(function (text) {
                        if (text.trim() !== 'OK') {
                            window.location.href = link.getAttribute('href');
                            return;
                        }
                        var persisted = menu.querySelectorAll('.notif-item[data-notif-id]');
                        updateBadge(bellButton, -persisted.length);
                        persisted.forEach(function (el) { el.remove(); });
                        maybeShowEmptyState(menu);
                        maybeHideFooter(menu);
                    })
                    .catch(function () { window.location.href = link.getAttribute('href'); });
            });
        });
    });
})();
