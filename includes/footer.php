<?php
if (!defined('VOLUNTEEROPS')) die('Direct access not permitted');

// ── Achievement badge popup ─────────────────────────────────────────────────
$_pendingBadges = [];
if (isLoggedIn() && getSetting('achievements_enabled', '1') === '1') {
    try {
        $_pendingBadges = dbFetchAll(
            "SELECT a.* FROM user_achievements ua
             JOIN achievements a ON ua.achievement_id = a.id
             WHERE ua.user_id = ? AND ua.notified = 0
             ORDER BY ua.earned_at ASC",
            [getCurrentUserId()]
        );
        if (!empty($_pendingBadges)) {
            dbExecute(
                "UPDATE user_achievements SET notified = 1 WHERE user_id = ? AND notified = 0",
                [getCurrentUserId()]
            );
        }
    } catch (Exception $e) {
        $_pendingBadges = [];
    }
}
?>
        </div><!-- /.content-wrapper -->
        
        <!-- Footer -->
        <footer class="mt-auto py-3 bg-light border-top">
            <div class="container-fluid">
                <div class="row align-items-center">
                    <div class="col-md-6 text-center text-md-start">
                        <span class="text-muted fs-6">
                            &copy; <?= date('Y') ?> VolunteerOps. <?= h(t('gui.rights_reserved')) ?>
                        </span>
                    </div>
                    <div class="col-md-6 text-center text-md-end">
                        <span class="fw-semibold fs-6">
                            Made with <span class="text-danger">&hearts;</span> by <span class="text-primary">Theodore Sfakianakis</span>
                            &nbsp;&bull;&nbsp; Powered by <a href="https://activeweb.gr" target="_blank" rel="noopener" class="text-decoration-none">ActiveWeb</a>
                        </span>
                    </div>
                </div>
            </div>
        </footer>
    </div><!-- /.main-content -->
    
    <!-- jQuery (required for Summernote) -->
    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js" integrity="sha384-1H217gwSVyLSIfaLxHbE7dRb3v4mYCKbpQvzx0cegeju1MVsGrX5xXxAvs/HgeFs" crossorigin="anonymous"></script>
    <!-- Bootstrap 5 JS (served locally so modals/dropdowns also work when the CDN is unavailable) -->
    <script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/bootstrap.bundle.min.js?v=5.3.2"></script>

    <!-- Global Summernote + Bootstrap 5 compatibility fix -->
    <script>
    (function() {
        // Fix: BS5 auto-initializes dropdowns on [data-bs-toggle="dropdown"] which conflicts
        // with Summernote's own dropdown handling, causing menus to flash open/close.
        // Solution: MutationObserver removes data-bs-toggle from Summernote buttons.
        function fixSummernoteEditor(editorEl) {
            editorEl.querySelectorAll('.note-btn[data-bs-toggle="dropdown"]').forEach(function(btn) {
                btn.removeAttribute('data-bs-toggle');
                // Also dispose any BS5 Dropdown instance that was auto-created
                var dd = bootstrap.Dropdown.getInstance(btn);
                if (dd) dd.dispose();
            });
            editorEl.querySelectorAll('.note-btn').forEach(function(btn) {
                var t = bootstrap.Tooltip.getInstance(btn);
                if (t) t.dispose();
            });
        }
        // Watch for .note-editor elements being added to the DOM
        var observer = new MutationObserver(function(mutations) {
            mutations.forEach(function(m) {
                m.addedNodes.forEach(function(node) {
                    if (node.nodeType !== 1) return;
                    if (node.classList && node.classList.contains('note-editor')) {
                        fixSummernoteEditor(node);
                    }
                    // Also check children (e.g. dialogsInBody appends into body)
                    if (node.querySelectorAll) {
                        node.querySelectorAll('.note-editor').forEach(fixSummernoteEditor);
                    }
                });
            });
        });
        observer.observe(document.body, { childList: true, subtree: true });
        // Expose for manual calls
        window.fixSummernoteBS5 = fixSummernoteEditor;
    })();
    </script>

    <!-- Flatpickr (version pinned to match the CSS <link> in header.php and to keep
         the SRI hashes below valid — previously unversioned, silently floating to
         whatever jsdelivr resolved "latest" to on each request) -->
    <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js" integrity="sha384-5JqMv4L/Xa0hfvtF06qboNdhvuYXUku9ZrhZh3bSk8VXF0A/RuSLHpLsSV9Zqhl6" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/l10n/gr.js" integrity="sha384-7STUK95jMuLzt8TQwLkG9iO+1guhYjTNS5z4xnFzHc+P3tsRBeD6E5JdfdPEkdM9" crossorigin="anonymous"></script>

    <?php require __DIR__ . '/inactivity-timeout.php'; ?>
    
    <script>
        // Sidebar scroll position persistence
        (function() {
            var sidebar = document.getElementById('sidebar');
            if (sidebar) {
                // Restore scroll position
                var saved = sessionStorage.getItem('sidebarScroll');
                if (saved !== null) {
                    sidebar.scrollTop = parseInt(saved, 10);
                }
                // Save scroll position before navigating away
                sidebar.querySelectorAll('a').forEach(function(link) {
                    link.addEventListener('click', function() {
                        sessionStorage.setItem('sidebarScroll', sidebar.scrollTop);
                    });
                });
                // Also save on beforeunload for form submits etc
                window.addEventListener('beforeunload', function() {
                    sessionStorage.setItem('sidebarScroll', sidebar.scrollTop);
                });
            }
        })();

        // Sidebar toggle for mobile
        function toggleSidebar() {
            document.getElementById('sidebar').classList.toggle('show');
            document.getElementById('sidebarOverlay').classList.toggle('show');
        }
        
        document.getElementById('sidebarOverlay').addEventListener('click', function() {
            toggleSidebar();
        });
        
        // Initialize flatpickr with Greek locale
        flatpickr.localize(flatpickr.l10ns.gr);
        
        document.querySelectorAll('.datepicker').forEach(function(el) {
            flatpickr(el, {
                dateFormat: 'd/m/Y',
                allowInput: true
            });
        });
        
        document.querySelectorAll('.datetimepicker').forEach(function(el) {
            flatpickr(el, {
                enableTime: true,
                dateFormat: 'd/m/Y H:i',
                time_24hr: true,
                allowInput: true
            });
        });
        
        // Initialize Bootstrap tooltips
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
        tooltipTriggerList.map(function (el) {
            return new bootstrap.Tooltip(el);
        });

        // Progressive mobile cards for regular data tables. Pages with a bespoke
        // mobile view can opt out with .table-mobile-opt-out.
        (function enhanceMobileDataTables() {
            document.querySelectorAll('.main-content table.table').forEach(function(table) {
                if (table.classList.contains('table-mobile-opt-out') ||
                    table.closest('.mobile-cards-container, .note-editor, .fc, .table-mobile-opt-out') ||
                    table.querySelector('tbody [data-label], tbody [data-vo-label]') ||
                    !table.tHead || !table.tBodies.length) {
                    return;
                }

                var headerRow = Array.from(table.tHead.rows).reverse().find(function(row) {
                    return row.cells.length > 0;
                });
                if (!headerRow) return;

                var labels = Array.from(headerRow.cells).map(function(cell) {
                    return (cell.innerText || cell.textContent || '').replace(/\s+/g, ' ').trim();
                });
                if (labels.length < 2) return;

                table.classList.add('vo-mobile-card-table');
                Array.from(table.tBodies).forEach(function(tbody) {
                    Array.from(tbody.rows).forEach(function(row) {
                        Array.from(row.cells).forEach(function(cell, index) {
                            var span = parseInt(cell.getAttribute('colspan') || '1', 10);
                            cell.setAttribute('data-vo-label', span > 1 ? '' : (labels[index] || ''));
                            if (span > 1) cell.setAttribute('data-vo-span', 'true');
                        });
                    });
                });
            });
        })();
    </script>
    
    <?php if (isset($pageScripts)): ?>
    <?= $pageScripts ?>
    <?php endif; ?>

<?php if (isLoggedIn()): ?>
<!-- ══════════════════════════════════════════════════════════════════════════
     SERVICE WORKER REGISTRATION + PWA INSTALL PROMPT
     ══════════════════════════════════════════════════════════════════════════ -->
<!-- Back that would leave the app asks first (assets/js/exit-guard.js) -->
<script>window.VOPS_EXIT_TEXT = <?= json_encode([
    'title' => t('gui.exit_title'), 'text' => t('gui.exit_text'), 'stay' => t('gui.exit_stay'),
    'leave' => t('gui.exit_leave'), 'again' => t('gui.exit_again'),
], JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/exit-guard.js?v=<?= APP_VERSION ?>"></script>
<?php if (!empty($festiveTheme)): ?>
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/festive.js?v=<?= APP_VERSION ?>"></script>
<?php endif; ?>
<script>
(function() {
    // ── Service Worker Registration ──
    // ?v=APP_VERSION is a defensive cache-buster against any HTTP-level cache
    // sitting in front of this static file (a corporate/carrier proxy, etc.)
    // — NOT what makes the browser detect a changed sw.js; that already
    // happens on its own. Confirmed directly: the browser's own update
    // algorithm re-fetches sw.js and does a byte comparison against the
    // installed worker on every registration call and on reg.update() (the
    // hourly timer below already does this), regardless of query string —
    // bumping only CACHE_VERSION, with no URL change at all, was independently
    // verified to fire `updatefound` correctly.
    // The real bug this release fixed was elsewhere: sw.js's own internal
    // CACHE_VERSION had silently drifted from the app (stuck at v3.71.3 while
    // the app shipped v3.124) simply because nobody had touched this file in
    // ~50 releases, and separately, precaching used a plain cache.add() that
    // could itself be served from the HTTP cache — fixed via {cache:'reload'}
    // in the install handler above. Bumping APP_VERSION alone does not
    // require touching sw.js; CACHE_VERSION must still be bumped by hand
    // whenever sw.js's own cached content changes.
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('<?= rtrim(BASE_URL, '/') ?>/sw.js?v=<?= APP_VERSION ?>')
            .then(function(reg) {
                // Check for updates periodically
                setInterval(function() { reg.update(); }, 60 * 60 * 1000); // hourly
                // New SW available — show update toast
                reg.addEventListener('updatefound', function() {
                    var newWorker = reg.installing;
                    newWorker.addEventListener('statechange', function() {
                        if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                            showUpdateToast();
                        }
                    });
                });
            })
            .catch(function(err) {
                console.log('SW registration failed:', err);
            });
    }

    // ── Update Available Toast ──
    function showUpdateToast() {
        if (document.getElementById('vo-update-toast')) return;
        var toast = document.createElement('div');
        toast.id = 'vo-update-toast';
        toast.style.cssText = 'position:fixed;bottom:20px;left:50%;transform:translateX(-50%);z-index:99998;background:#1e3c72;color:#fff;padding:12px 20px;border-radius:12px;box-shadow:0 8px 25px rgba(0,0,0,.3);display:flex;align-items:center;gap:12px;font-size:14px;font-weight:500;animation:voSlideUp .4s ease;max-width:90vw;';
        toast.innerHTML = '<i class="bi bi-arrow-repeat" style="font-size:18px;"></i>' +
            '<span><?= h(t('gui.new_version')) ?></span>' +
            '<button onclick="location.reload()" style="background:#667eea;color:#fff;border:none;padding:6px 14px;border-radius:8px;font-weight:600;cursor:pointer;font-size:13px;"><?= h(t('gui.refresh')) ?></button>' +
            '<button onclick="this.parentElement.remove()" style="background:none;border:none;color:rgba(255,255,255,.6);cursor:pointer;font-size:18px;padding:0 4px;">✕</button>';
        document.body.appendChild(toast);
    }

    // ── PWA Install Prompt ──
    // Walk-up mission guests are one-off Action Room visitors, not app users —
    // never offer them the install banner/tip (see isMissionVisitor() in auth.php).
    var voHideInstallPrompt = <?= isMissionVisitor() ? 'true' : 'false' ?>;
    var deferredPrompt = null;
    window.addEventListener('beforeinstallprompt', function(e) {
        e.preventDefault();
        deferredPrompt = e;
        if (voHideInstallPrompt) return;
        // Don't show if user already dismissed
        if (localStorage.getItem('vo-pwa-dismissed')) return;
        showInstallBanner();
    });

    function showInstallBanner() {
        if (document.getElementById('vo-install-banner')) return;
        var banner = document.createElement('div');
        banner.id = 'vo-install-banner';
        banner.style.cssText = 'position:fixed;bottom:20px;right:20px;z-index:99997;background:linear-gradient(135deg,#1e3c72,#2a5298);color:#fff;padding:16px 20px;border-radius:16px;box-shadow:0 12px 35px rgba(0,0,0,.3);max-width:340px;animation:voSlideUp .5s ease;';
        banner.innerHTML = '<div style="display:flex;align-items:center;gap:12px;margin-bottom:10px;">' +
            '<img src="<?= rtrim(BASE_URL, '/') ?>/assets/icons/icon-72.png" style="width:40px;height:40px;border-radius:8px;" alt="">' +
            '<div><strong style="font-size:14px;"><?= h(t('gui.install_app')) ?></strong><br><span style="font-size:12px;color:rgba(255,255,255,.7);"><?= h(t('gui.add_to_home')) ?></span></div>' +
            '</div>' +
            '<div style="display:flex;gap:8px;">' +
            '<button id="vo-install-btn" style="flex:1;background:#667eea;color:#fff;border:none;padding:8px;border-radius:10px;font-weight:600;cursor:pointer;font-size:13px;"><?= h(t('gui.install')) ?></button>' +
            '<button id="vo-install-dismiss" style="background:rgba(255,255,255,.1);color:rgba(255,255,255,.7);border:1px solid rgba(255,255,255,.2);padding:8px 14px;border-radius:10px;cursor:pointer;font-size:13px;"><?= h(t('gui.not_now')) ?></button>' +
            '</div>';
        document.body.appendChild(banner);

        document.getElementById('vo-install-btn').addEventListener('click', function() {
            if (deferredPrompt) {
                deferredPrompt.prompt();
                deferredPrompt.userChoice.then(function() { deferredPrompt = null; });
            }
            banner.remove();
        });
        document.getElementById('vo-install-dismiss').addEventListener('click', function() {
            localStorage.setItem('vo-pwa-dismissed', '1');
            banner.remove();
        });
    }

    // ── iOS Install Tip ──
    // iOS doesn't support beforeinstallprompt — show manual instructions instead
    var isIos = /iphone|ipad|ipod/i.test(navigator.userAgent);
    var isStandalone = window.navigator.standalone === true;
    if (!voHideInstallPrompt && isIos && !isStandalone && !localStorage.getItem('vo-ios-tip-dismissed')) {
        setTimeout(showIosTip, 2000); // slight delay so page loads first
    }

    function showIosTip() {
        if (document.getElementById('vo-ios-tip')) return;
        var tip = document.createElement('div');
        tip.id = 'vo-ios-tip';
        tip.style.cssText = 'position:fixed;bottom:0;left:0;right:0;z-index:99997;background:linear-gradient(135deg,#1e3c72,#2a5298);color:#fff;padding:18px 20px 28px;border-radius:20px 20px 0 0;box-shadow:0 -8px 30px rgba(0,0,0,.35);animation:voSlideUp .4s ease;';
        tip.innerHTML =
            '<button onclick="localStorage.setItem(\'vo-ios-tip-dismissed\',\'1\');this.parentElement.remove();" ' +
            'style="position:absolute;top:12px;right:14px;background:none;border:none;color:rgba(255,255,255,.6);font-size:22px;cursor:pointer;line-height:1;">✕</button>' +
            '<div style="display:flex;align-items:center;gap:12px;margin-bottom:12px;">' +
            '<img src="<?= rtrim(BASE_URL, '/') ?>/assets/icons/icon-72.png" style="width:44px;height:44px;border-radius:10px;" alt="">' +
            '<div><strong style="font-size:15px;"><?= h(t('gui.install_app')) ?></strong><br><span style="font-size:12px;color:rgba(255,255,255,.75);"><?= h(t('gui.add_to_home')) ?></span></div>' +
            '</div>' +
            '<div style="font-size:13px;line-height:1.7;color:rgba(255,255,255,.9);">' +
            '<div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">' +
            '<span style="background:rgba(255,255,255,.15);border-radius:8px;padding:2px 8px;font-weight:700;">1</span>' +
            '<?= h(t('gui.ios_press')) ?> <strong><?= h(t('gui.ios_share')) ?></strong> ' +
            '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" style="vertical-align:middle;"><path d="M11 2.5a2.5 2.5 0 1 1 .603 1.628l-6.718 3.12a2.499 2.499 0 0 1 0 1.504l6.718 3.12a2.5 2.5 0 1 1-.488.876l-6.718-3.12a2.5 2.5 0 1 1 0-3.256l6.718-3.12A2.5 2.5 0 0 1 11 2.5z"/></svg>' +
            ' <?= h(t('gui.ios_bottom')) ?></div>' +
            '<div style="display:flex;align-items:center;gap:8px;">' +
            '<span style="background:rgba(255,255,255,.15);border-radius:8px;padding:2px 8px;font-weight:700;">2</span>' +
            '<?= h(t('gui.ios_choose')) ?> <strong><?= h(t('gui.ios_add_home')) ?></strong> <span style="font-size:16px;">＋</span></div>' +
            '</div>';
        document.body.appendChild(tip);
    }
})();
</script>
<!-- Push Notification Manager -->
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/push.js?v=<?= APP_VERSION ?>"></script>
<?php
    $__vapidKey = getSetting('vapid_public_key', '');
    if ($__vapidKey):
?>
<script>VoPush.init('<?= h($__vapidKey) ?>', '<?= rtrim(BASE_URL, '/') ?>');</script>
<?php endif; ?>
<!-- Online/Offline Indicator -->
<div id="vo-offline-bar" style="display:none;position:fixed;top:var(--app-clock-h, 0px);left:0;right:0;z-index:99999;background:#dc3545;color:#fff;text-align:center;padding:8px 36px 8px 12px;font-size:13px;font-weight:600;box-shadow:0 2px 8px rgba(0,0,0,.2);transition:transform .3s ease;">
    <i class="bi bi-wifi-off"></i> <span id="vo-offline-bar-text"><?= h(t('gui.offline_bar')) ?></span>
    <button type="button" id="vo-offline-bar-toggle" aria-label="<?= h(t('gui.offline_bar_toggle')) ?>"
        style="position:absolute;top:4px;right:4px;background:none;border:0;color:#fff;padding:4px 8px;line-height:1;">
        <i class="bi bi-chevron-up" id="vo-offline-bar-toggle-icon"></i>
    </button>
</div>
<script>
(function() {
    var bar = document.getElementById('vo-offline-bar');
    var barText = document.getElementById('vo-offline-bar-text');
    // War Room's field reports — Route Order actions (depart/arrive/complete)
    // AND field status incl. the SOS button — queue locally and sync
    // automatically once back online (see war-room.php's flushQueue()).
    // Photos and videos are queued too since v3.423.0 (IndexedDB, see
    // assets/js/media-queue.js). Everything else on this bar's generic message
    // still applies there too (dispatch/chat are NOT queued), so the text is amended,
    // not replaced, and only on that page — every other page's warning stays
    // exactly as before.
    var isWarRoom = /\/war-room\.php/.test(window.location.pathname);
    if (isWarRoom && barText) {
        barText.textContent = <?= json_encode(t('gui.offline_bar_warroom'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    }
    // GPS positions are kept through an outage in two different ways, and the
    // sentence says which one applies. The Android app's background service
    // (war-room.php's refreshNativeTrackingLive(): running and not paused by
    // command) records even with the screen off. A browser tab or an iPhone
    // keeps them in the page's own queue (since v3.425.0), but only while the
    // page stays open - a phone suspends the page's GPS when the screen locks -
    // and only a person this page tracks (webPositionsKept()) has any to keep.
    // Anyone else, an admin with no position of their own, gets no sentence.
    var baseBarText = barText ? barText.textContent : '';
    var nativeKeeps = <?= json_encode(t('myping.native_keeps'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    // v3.425.0: outside the app the page itself keeps the last half hour of
    // positions (war-room.php's enqueuePing), for as long as it stays open.
    var webKeeps = <?= json_encode(t('myping.web_keeps'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    // M5 (2026-11-30): the same sentence war-room.php's own banner already
    // shows, read through a global accessor (window.wrMeshFallbackActive) since
    // meshFallback itself is a const private to that page's own big script.
    var meshActiveText = <?= json_encode(t('poll.offline_mesh_active'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    function update() {
        var offline = !navigator.onLine;
        bar.style.display = offline ? 'block' : 'none';
        document.body.style.paddingTop = offline ? (bar.offsetHeight + 'px') : '';
        if (offline && isWarRoom && barText && typeof refreshNativeTrackingLive === 'function') {
            refreshNativeTrackingLive().then(function (live) {
                if (navigator.onLine) return;
                var webKept = typeof webPositionsKept === 'function' && webPositionsKept();
                var meshActive = typeof wrMeshFallbackActive === 'function' && wrMeshFallbackActive();
                barText.textContent = baseBarText
                    + (live ? ' ' + nativeKeeps : (webKept ? ' ' + webKeeps : ''))
                    + (meshActive ? ' ' + meshActiveText : '');
                document.body.style.paddingTop = bar.offsetHeight + 'px';
            }).catch(function () {});
        }
    }
    window.addEventListener('online', update);
    window.addEventListener('offline', update);
    window.addEventListener('resize', function() { if (!navigator.onLine) update(); });
    update();

    // Collapsible (2026-11-30): a phone in the field has little screen, and
    // this bar sits fixed above everything else on every page for as long as
    // the connection is down - a tap shrinks it to just the icon and chevron.
    // Not remembered across reloads: the point is to get it out of the way
    // for now, not to silence a real outage permanently.
    var toggleBtn = document.getElementById('vo-offline-bar-toggle');
    var toggleIcon = document.getElementById('vo-offline-bar-toggle-icon');
    var collapsed = false;
    if (toggleBtn && barText && toggleIcon) {
        toggleBtn.onclick = function () {
            collapsed = !collapsed;
            barText.style.display = collapsed ? 'none' : '';
            toggleIcon.className = 'bi ' + (collapsed ? 'bi-chevron-down' : 'bi-chevron-up');
            document.body.style.paddingTop = (!navigator.onLine ? bar.offsetHeight : 0) + 'px';
        };
    }
})();
</script>
<style>
@keyframes voSlideUp {
    from { transform: translateY(30px); opacity: 0; }
    to { transform: translateY(0); opacity: 1; }
}
#vo-update-toast {
    animation: voSlideUp .4s ease;
}
</style>
<?php endif; ?>

<?php if (!empty($_pendingBadges)): ?>
<!-- ══════════════════════════════════════════════════════════════════════════
     ACHIEVEMENT BADGE POPUP — fires once per session when new badges earned
     ══════════════════════════════════════════════════════════════════════════ -->
<script src="https://cdn.jsdelivr.net/npm/canvas-confetti@1.9.2/dist/confetti.browser.min.js" integrity="sha384-0esPaJH+F9evp2lsJYN36SW7XkRbaYviuyF+PpnbjDXBC9i1CWGiJyGrXCyiyGqZ" crossorigin="anonymous"></script>

<style>
#vo-badge-overlay {
    position: fixed; inset: 0; top: var(--app-clock-h, 0px); z-index: 99999;
    display: flex; align-items: center; justify-content: center;
    background: rgba(10, 10, 30, 0.82);
    backdrop-filter: blur(6px);
    animation: voBgIn .35s ease;
}
@keyframes voBgIn { from { opacity: 0; } to { opacity: 1; } }

#vo-badge-modal {
    position: relative;
    background: linear-gradient(145deg, #1a1a3e 0%, #2d1b69 50%, #1a2744 100%);
    border: 2px solid rgba(255, 215, 0, 0.6);
    border-radius: 20px;
    width: min(92vw, 560px);
    max-height: 88vh;
    overflow-y: auto;
    box-shadow: 0 0 60px rgba(255, 215, 0, 0.25), 0 25px 60px rgba(0,0,0,0.7);
    animation: voModalIn .5s cubic-bezier(.34,1.56,.64,1) both;
}
@keyframes voModalIn {
    from { transform: scale(.5) translateY(80px); opacity:0; }
    to   { transform: scale(1) translateY(0);     opacity:1; }
}

/* Corner ribbons */
#vo-badge-modal::before, #vo-badge-modal::after {
    content: '🎉';
    position: absolute;
    font-size: 28px;
    animation: voSpin 3s linear infinite;
}
#vo-badge-modal::before { top: -14px; left: -14px; }
#vo-badge-modal::after  { bottom: -14px; right: -14px; animation-direction: reverse; }
@keyframes voSpin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }

.vo-badge-header {
    background: linear-gradient(135deg, #f59e0b 0%, #d97706 50%, #b45309 100%);
    border-radius: 18px 18px 0 0;
    padding: 1.5rem 2rem 1.2rem;
    text-align: center;
    position: relative;
    overflow: hidden;
}
.vo-badge-header::before {
    content: '';
    position: absolute; inset: 0;
    background: repeating-linear-gradient(-45deg,
        transparent, transparent 8px,
        rgba(255,255,255,.07) 8px, rgba(255,255,255,.07) 16px);
}
.vo-trophy-emoji {
    font-size: 56px;
    display: block;
    animation: voTrophy .6s ease .3s both;
    filter: drop-shadow(0 4px 12px rgba(0,0,0,.5));
    position: relative;
}
@keyframes voTrophy {
    from { transform: scale(0) rotate(-20deg); opacity:0; }
    50%  { transform: scale(1.2) rotate(5deg); }
    to   { transform: scale(1) rotate(0); opacity:1; }
}
.vo-badge-header h2 {
    color: #fff;
    font-size: 1.5rem;
    font-weight: 700;
    margin: .4rem 0 .1rem;
    text-shadow: 0 2px 6px rgba(0,0,0,.4);
    position: relative;
}
.vo-badge-header p {
    color: rgba(255,255,255,.9);
    font-size: .9rem;
    margin: 0;
    position: relative;
}

.vo-badges-grid {
    padding: 1.5rem;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 1rem;
}

.vo-badge-card {
    background: rgba(255,255,255,.07);
    border: 1px solid rgba(255,215,0,.3);
    border-radius: 14px;
    padding: 1.2rem .8rem;
    text-align: center;
    animation: voBadgeIn .5s ease both;
    transition: transform .2s, border-color .2s;
    cursor: default;
}
.vo-badge-card:hover {
    transform: translateY(-4px);
    border-color: rgba(255,215,0,.7);
}
@keyframes voBadgeIn {
    from { transform: translateY(30px); opacity: 0; }
    to   { transform: translateY(0);    opacity: 1; }
}
.vo-badge-icon {
    font-size: 40px;
    line-height: 1;
    display: block;
    margin-bottom: .5rem;
    filter: drop-shadow(0 2px 8px rgba(255,215,0,.5));
    animation: voPulse 2s ease-in-out infinite;
}
@keyframes voPulse {
    0%, 100% { transform: scale(1);    filter: drop-shadow(0 2px 8px rgba(255,215,0,.5)); }
    50%       { transform: scale(1.1); filter: drop-shadow(0 4px 16px rgba(255,215,0,.9)); }
}
.vo-badge-name {
    color: #fde68a;
    font-weight: 700;
    font-size: .9rem;
    line-height: 1.2;
    margin-bottom: .3rem;
}
.vo-badge-desc {
    color: rgba(255,255,255,.65);
    font-size: .75rem;
    line-height: 1.3;
}

.vo-close-btn {
    display: block;
    margin: 0 1.5rem 1.5rem;
    padding: .75rem;
    background: linear-gradient(135deg, #f59e0b, #d97706);
    color: #fff;
    font-weight: 700;
    font-size: 1rem;
    border: none;
    border-radius: 12px;
    cursor: pointer;
    width: calc(100% - 3rem);
    transition: transform .15s, box-shadow .15s;
    text-shadow: 0 1px 3px rgba(0,0,0,.3);
    box-shadow: 0 4px 15px rgba(245,158,11,.4);
}
.vo-close-btn:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 25px rgba(245,158,11,.6);
}

/* Scrollbar style */
#vo-badge-modal::-webkit-scrollbar { width: 6px; }
#vo-badge-modal::-webkit-scrollbar-track { background: rgba(255,255,255,.05); }
#vo-badge-modal::-webkit-scrollbar-thumb { background: rgba(255,215,0,.4); border-radius: 3px; }
</style>

<div id="vo-badge-overlay">
    <div id="vo-badge-modal">
        <div class="vo-badge-header">
            <span class="vo-trophy-emoji">🏆</span>
            <h2>Συγχαρητήρια!</h2>
            <p>
                <?php if (count($_pendingBadges) === 1): ?>
                    Κέρδισες ένα νέο badge!
                <?php else: ?>
                    Κέρδισες <?= count($_pendingBadges) ?> νέα badges!
                <?php endif; ?>
            </p>
        </div>

        <div class="vo-badges-grid">
            <?php foreach ($_pendingBadges as $i => $_badge): ?>
            <div class="vo-badge-card" style="animation-delay: <?= $i * 0.12 ?>s">
                <span class="vo-badge-icon"><?= $_badge['icon'] ?: '🏆' ?></span>
                <div class="vo-badge-name"><?= h($_badge['name']) ?></div>
                <div class="vo-badge-desc"><?= h($_badge['description'] ?: '') ?></div>
            </div>
            <?php endforeach; ?>
        </div>

        <button class="vo-close-btn" onclick="voClosePopup()">
            🎉 Υπέροχα! Δες όλα τα Επιτεύγματα →
        </button>
    </div>
</div>

<script>
(function() {
    var colors = ['#FFD700','#FF6B6B','#4ECDC4','#45B7D1','#96CEB4','#FFEAA7','#DDA0DD','#98FB98'];

    function fire(opts) {
        confetti(Object.assign({
            particleCount: 80,
            spread: 70,
            startVelocity: 45,
            gravity: 0.9,
            colors: colors
        }, opts));
    }

    function launchFireworks() {
        // Initial burst from center
        fire({ origin: { x: 0.5, y: 0.6 }, particleCount: 120, spread: 90 });
        setTimeout(function() {
            // Side cannons
            fire({ origin: { x: 0.1, y: 0.5 }, angle: 60,  spread: 55 });
            fire({ origin: { x: 0.9, y: 0.5 }, angle: 120, spread: 55 });
        }, 300);
        setTimeout(function() {
            fire({ origin: { x: 0.3, y: 0.7 }, particleCount: 60, spread: 60 });
            fire({ origin: { x: 0.7, y: 0.7 }, particleCount: 60, spread: 60 });
        }, 700);
        // Final shower
        setTimeout(function() {
            fire({ origin: { x: 0.5, y: 0.3 }, particleCount: 150, spread: 120, startVelocity: 55 });
        }, 1400);
        // Ribbon-style streamers
        setTimeout(function() {
            confetti({
                particleCount: 200,
                angle: 90,
                spread: 180,
                origin: { x: 0.5, y: 0 },
                colors: colors,
                gravity: 0.6,
                scalar: 1.2,
                drift: 0.5
            });
        }, 2200);
    }

    // Slight delay so modal animates in first
    setTimeout(launchFireworks, 400);

    window.voClosePopup = function() {
        document.getElementById('vo-badge-overlay').style.animation = 'voBgIn .3s ease reverse forwards';
        setTimeout(function() {
            var el = document.getElementById('vo-badge-overlay');
            if (el) el.remove();
            window.location.href = 'achievements.php';
        }, 320);
    };

    // Also close on backdrop click
    document.getElementById('vo-badge-overlay').addEventListener('click', function(e) {
        if (e.target === this) voClosePopup();
    });
})();
</script>
<?php endif; ?>

<?php if (!empty($pendingAnnouncements)): ?>
<?php
// Written out here means dealt with: the popup is shown once, whether or not
// «Κατάλαβα» is pressed or its request ever arrives (a poor signal, a refresh
// with the popup still open, the Action Room reloading under it). See
// markAnnouncementsDismissed().
markAnnouncementsDismissed((int) getCurrentUserId(), array_column($pendingAnnouncements, 'id'));
?>
<!-- ══════════════════════════════════════════════════════════════════════════
     "WHAT'S NEW" ANNOUNCEMENT POPUP — see announcements.php + header.php's
     capped-digest query. data-bs-backdrop="static" + no close [x]: the only
     way out is the button, so a dismiss is always a deliberate click.
     ══════════════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="vo-announcement-modal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary bg-opacity-10">
                <h5 class="modal-title">
                    <i class="bi bi-megaphone-fill text-primary me-2"></i>
                    <?= count($pendingAnnouncements) === 1 ? 'Νέα ανακοίνωση' : 'Νέες ανακοινώσεις' ?>
                </h5>
            </div>
            <div class="modal-body">
                <?php foreach ($pendingAnnouncements as $i => $ann): ?>
                <div class="<?= $i > 0 ? 'mt-4 pt-4 border-top' : '' ?>">
                    <h6 class="fw-bold mb-2">
                        <?= h($ann['title']) ?>
                        <?php if ($ann['version']): ?><span class="badge bg-secondary ms-1">v<?= h($ann['version']) ?></span><?php endif; ?>
                    </h6>
                    <div style="white-space: pre-wrap;"><?= h($ann['body']) ?></div>
                </div>
                <?php endforeach; ?>

                <?php if ($earlierAnnouncementCount > 0): ?>
                <div class="text-muted small mt-4 pt-3 border-top">
                    <i class="bi bi-clock-history me-1"></i>
                    +<?= $earlierAnnouncementCount ?> παλαιότερ<?= $earlierAnnouncementCount === 1 ? 'η ενημέρωση' : 'ες ενημερώσεις' ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" id="vo-announcement-dismiss-btn">
                    <i class="bi bi-check-lg me-1"></i>Κατάλαβα
                </button>
            </div>
        </div>
    </div>
</div>
<script>
(function() {
    var ids = <?= json_encode(array_map('intval', array_column($pendingAnnouncements, 'id'))) ?>;
    var modalEl = document.getElementById('vo-announcement-modal');
    var modal = new bootstrap.Modal(modalEl);

    // The server has already recorded these as shown (footer.php), so a new page
    // load anywhere never brings them back. What is left is the page that was
    // loaded BEFORE somebody closed the popup: a second tab opened at the same
    // time (a browser restoring its tabs), or one that was already open. Closing
    // it in one tab closes it in the others of this browser, and a tab that
    // finds it already closed does not show it at all.
    var STORE_KEY = 'vo-announcements-dismissed';
    function readDismissed() {
        try {
            var stored = JSON.parse(localStorage.getItem(STORE_KEY) || '[]');
            return Array.isArray(stored) ? stored : [];
        } catch (e) { return []; }
    }
    function closedAlready() {
        var done = readDismissed();
        return ids.every(function(id) { return done.indexOf(id) !== -1; });
    }
    function rememberClosed() {
        try {
            var merged = readDismissed().concat(ids).filter(function(id, i, all) { return all.indexOf(id) === i; });
            localStorage.setItem(STORE_KEY, JSON.stringify(merged.slice(-100)));
        } catch (e) {}
    }

    if (!closedAlready()) modal.show();
    window.addEventListener('storage', function(e) {
        if (e.key === STORE_KEY && closedAlready()) modal.hide();
    });

    document.getElementById('vo-announcement-dismiss-btn').addEventListener('click', function(e) {
        e.currentTarget.disabled = true;
        // Closing never waits for the network: the popup is already recorded
        // server-side, and this request only repeats it.
        rememberClosed();
        modal.hide();
        var meta = document.querySelector('meta[name="csrf-token"]');
        var csrfToken = meta ? meta.getAttribute('content') : '';
        fetch('<?= rtrim(BASE_URL, '/') ?>/announcement-dismiss.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify({ ids: ids, csrf_token: csrfToken }),
            credentials: 'same-origin',
            keepalive: true
        }).catch(function() {});
    });
})();
</script>
<?php endif; ?>

</body>
</html>
