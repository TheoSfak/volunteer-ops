/*
 * Holiday decorations (see includes/festive.php): the per-device off switch in
 * the user menu, and Santa's short visit on the dashboard.
 */
(function () {
    var KEY = 'vopsFestiveOff';
    var root = document.documentElement;

    function isOff() { return root.classList.contains('fx-off'); }

    var toggle = document.getElementById('fxToggle');
    function paintToggle() {
        if (!toggle) return;
        var icon = toggle.querySelector('i');
        if (icon) icon.className = 'bi me-2 ' + (isOff() ? 'bi-toggle-off' : 'bi-toggle-on');
        toggle.setAttribute('aria-pressed', isOff() ? 'false' : 'true');
    }
    if (toggle) {
        toggle.addEventListener('click', function () {
            root.classList.toggle('fx-off');
            try {
                if (isOff()) localStorage.setItem(KEY, '1');
                else localStorage.removeItem(KEY);
            } catch (e) { /* private mode: the choice lasts for this page */ }
            paintToggle();
        });
        paintToggle();
    }

    var santa = document.getElementById('fxSanta');
    if (!santa || isOff()) return;

    // He waits for the page to be seen and for any popup (the announcements at
    // login, for one) to be closed, so his few seconds are not spent behind it.
    var waited = 0;
    function visit() {
        if (document.hidden || document.querySelector('.modal.show')) {
            if (++waited < 120) setTimeout(visit, 1000);
            return;
        }
        santa.hidden = false;
        // Two frames, so the browser has drawn him off screen before he slides.
        requestAnimationFrame(function () {
            requestAnimationFrame(function () { santa.classList.add('fx-in'); });
        });
        setTimeout(function () {
            santa.classList.remove('fx-in');
            setTimeout(function () { santa.remove(); }, 900);
        }, 7000);
    }
    setTimeout(visit, 1500);
})();
