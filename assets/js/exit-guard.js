/*
 * «Θέλετε να βγείτε;» when the browser's Back would take someone out of the app:
 * on the first page of a visit, and always in the Action Room.
 *
 * A page cannot cancel Back, only be one history entry ahead of it: we add a
 * guard entry, and landing back on the entry under it is the Back press. Chrome
 * skips entries added without a tap, so the guard waits for the first one.
 * The Android app is left alone - MainActivity handles its Back button.
 */
function createExitGuard({history, isRoot, isActionRoom, isNativeApp, ask, dismiss, onStuck}) {
    const mark = () => history.state && history.state.vopsExit;
    let armed = mark() === 'guard';   // a reload keeps the entry we already added
    let asking = false;
    let off = false;

    function arm() {
        history.replaceState({vopsExit: 'base'}, '');
        history.pushState({vopsExit: 'guard'}, '');
        armed = true;
    }

    return {
        gesture() {
            const native = typeof isNativeApp === 'function' ? isNativeApp() : isNativeApp;
            if (armed || asking || off || native || !(isRoot || isActionRoom)) return;
            arm();
        },
        // Only the entry we marked counts: an in-page #anchor fires popstate too.
        popped(state) {
            if (state && state.vopsExit === 'base') {
                armed = false;
                asking = true;
                ask();
            } else if (state && state.vopsExit === 'guard') {
                armed = true;
                asking = false;
                dismiss();
            }
        },
        stay() {
            asking = false;
            dismiss();
            history.pushState({vopsExit: 'guard'}, '');
            armed = true;
        },
        leave() {
            asking = false;
            off = true;
            dismiss();
            history.back();
            onStuck();
        },
        enable() {
            off = false;
        },
    };
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {createExitGuard};
} else if (window.VOPS_EXIT_TEXT) {
    (function () {
        const text = window.VOPS_EXIT_TEXT;
        let box = null;
        let guard = null;

        function button(label, cls, onClick) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn ' + cls;
            b.textContent = label;
            b.addEventListener('click', onClick);
            return b;
        }

        // A native <dialog> sits above everything, fullscreen map included.
        function ask() {
            box = document.createElement('dialog');
            box.style.cssText = 'border:0;border-radius:14px;padding:20px;max-width:340px;width:calc(100% - 32px);box-shadow:0 12px 40px rgba(0,0,0,.35);';
            const title = document.createElement('h5');
            title.textContent = text.title;
            const body = document.createElement('p');
            body.textContent = text.text;
            const row = document.createElement('div');
            row.style.cssText = 'display:flex;gap:8px;justify-content:flex-end;';
            row.append(
                button(text.leave, 'btn-outline-secondary', () => guard.leave()),
                button(text.stay, 'btn-primary', () => guard.stay())
            );
            box.append(title, body, row);
            box.addEventListener('cancel', (e) => { e.preventDefault(); guard.stay(); });
            (document.fullscreenElement || document.body).appendChild(box);
            box.showModal();
        }

        function dismiss() {
            if (box) { box.remove(); box = null; }
        }

        // Still here after history.back(): there was nothing further back (an
        // installed app on its first page), so the next Back press closes it.
        function onStuck() {
            setTimeout(() => {
                const note = document.createElement('div');
                note.textContent = text.again;
                note.style.cssText = 'position:fixed;left:50%;bottom:32px;transform:translateX(-50%);z-index:100000;background:#222;color:#fff;padding:10px 18px;border-radius:20px;font-size:14px;';
                document.body.appendChild(note);
                setTimeout(() => { note.remove(); guard.enable(); }, 3000);
            }, 500);
        }

        guard = createExitGuard({
            history: window.history,
            isRoot: window.navigation ? !window.navigation.canGoBack : window.history.length <= 1,
            isActionRoom: /\/war-room\.php$/.test(window.location.pathname),
            isNativeApp: () => !!(window.VopsNative || (window.Capacitor && window.Capacitor.isNativePlatform && window.Capacitor.isNativePlatform())),
            ask, dismiss, onStuck,
        });

        window.addEventListener('popstate', (e) => guard.popped(e.state));
        ['pointerup', 'click', 'keydown'].forEach((type) => document.addEventListener(type, () => guard.gesture(), true));
    })();
}
