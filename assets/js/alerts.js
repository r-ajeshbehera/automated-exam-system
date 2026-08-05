/**
 * Standardizes every flash/status message across the app (the
 * `id="alertMessage"` success/error/warning `<div class="alert ...">`
 * blocks that ~20 different pages render after a form submit or redirect)
 * into one consistent floating "toast" popup instead of each page having
 * its own copy-pasted, slightly different inline dismiss script (some
 * pages used no auto-dismiss at all, some 2s, some 2.5s, none had a close
 * button).
 *
 * Behavior, the same everywhere this script is loaded:
 *  - Moved into a fixed container, top-center of the viewport, so it
 *    always appears in the same place regardless of where in the page's
 *    markup the alert div originally sat.
 *  - Slides/fades in on appearance.
 *  - Gets an "x" close button for an immediate manual dismiss.
 *  - Auto-hides after a duration based on how urgent the message is:
 *    success/info messages are read-and-done, so they clear in 4s;
 *    warning/danger messages get 6s since there's more to read and it
 *    matters more that the person actually sees it.
 *  - The countdown pauses while the mouse is over the toast (so it can't
 *    vanish while you're still reading it), and resumes on mouseleave.
 *  - Multiple alerts on one page (rare, but a couple of pages can render
 *    both a success and an error at once) stack vertically instead of
 *    overlapping.
 */
(function () {
    'use strict';

    var DURATIONS = {
        'alert-danger': 6000,
        'alert-warning': 5500,
        'alert-success': 4000,
        'alert-info': 4000
    };

    function durationFor(el) {
        for (var cls in DURATIONS) {
            if (el.classList.contains(cls)) return DURATIONS[cls];
        }
        return 4500; // fallback for an alert with no recognized type class
    }

    function getContainer() {
        var container = document.getElementById('aesToastContainer');
        if (!container) {
            container = document.createElement('div');
            container.id = 'aesToastContainer';
            container.className = 'aes-toast-container';
            document.body.appendChild(container);
        }
        return container;
    }

    function dismiss(el) {
        if (!el || el.dataset.aesDismissing) return;
        el.dataset.aesDismissing = '1';
        el.style.opacity = '0';
        el.style.transform = 'translateY(-16px)';
        setTimeout(function () { el.remove(); }, 350);
    }

    function upgrade(el) {
        if (el.dataset.aesToast) return; // already upgraded
        el.dataset.aesToast = '1';
        el.classList.add('aes-toast');

        // Close button.
        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'aes-toast-close';
        closeBtn.setAttribute('aria-label', 'Close');
        closeBtn.innerHTML = '&times;';
        closeBtn.addEventListener('click', function () { dismiss(el); });
        el.appendChild(closeBtn);

        getContainer().appendChild(el);

        // Force a reflow so the slide-in transition actually plays instead
        // of the element just appearing already in its final state.
        void el.offsetWidth;
        el.classList.add('aes-toast-visible');

        var duration = durationFor(el);
        var timer = null;
        var startedAt = null;
        var remaining = duration;

        function start() {
            startedAt = Date.now();
            timer = setTimeout(function () { dismiss(el); }, remaining);
        }
        function pause() {
            if (!timer) return;
            clearTimeout(timer);
            timer = null;
            remaining -= (Date.now() - startedAt);
            if (remaining < 500) remaining = 500;
        }

        el.addEventListener('mouseenter', pause);
        el.addEventListener('mouseleave', start);
        start();
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[id="alertMessage"]').forEach(upgrade);
    });
})();
