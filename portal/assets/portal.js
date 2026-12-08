/**
 * CBS Timesheet Portal — client runtime
 *
 * Four jobs:
 *   1. Toast notifications (shared API with the marketing site)
 *   2. The install prompt — Chrome's beforeinstallprompt, plus an
 *      explicit iOS path, because Safari never fires that event
 *   3. Online/offline awareness
 *   4. Small form affordances: password reveal, double-submit guard
 */

(function () {
    'use strict';

    const CBS = window.CBS = window.CBS || {};

    /* =================================================================
       TOASTS
       ================================================================= */

    CBS.toast = function (message, opts) {
        opts = opts || {};
        const host = document.getElementById('toast-stack');
        if (!host) { console.info('[CBS]', message); return; }

        const type = opts.type || 'info';
        const life = opts.duration === 0 ? 0 : (opts.duration || 5200);

        const el = document.createElement('div');
        el.className = 'toast' + (type === 'ok' ? ' toast--ok' : type === 'error' ? ' toast--error' : '');
        el.setAttribute('role', type === 'error' ? 'alert' : 'status');

        const icon = { ok: 'ri-checkbox-circle-fill', error: 'ri-error-warning-fill', info: 'ri-information-fill' }[type];
        el.innerHTML =
            '<i class="' + icon + '" aria-hidden="true" style="font-size:1.15rem;"></i>' +
            '<div class="toast__body"></div>' +
            '<button class="toast__close" type="button" aria-label="Dismiss">&times;</button>';

        const body = el.querySelector('.toast__body');
        if (opts.title) {
            const t = document.createElement('strong');
            t.className = 'toast__title';
            t.textContent = opts.title;
            body.appendChild(t);
        }
        // textContent, not innerHTML — flash messages can echo user input
        body.appendChild(document.createTextNode(message));

        let timer = null;
        const dismiss = () => {
            clearTimeout(timer);
            el.classList.add('is-out');
            setTimeout(() => el.remove(), 400);
        };
        el.querySelector('.toast__close').addEventListener('click', dismiss);

        if (life) {
            timer = setTimeout(dismiss, life);
            el.addEventListener('mouseenter', () => clearTimeout(timer));
            el.addEventListener('focusin',    () => clearTimeout(timer));
            el.addEventListener('mouseleave', () => { timer = setTimeout(dismiss, 2200); });
        }

        host.appendChild(el);
        while (host.children.length > 4) host.firstElementChild.remove();
    };

    function drainFlashes() {
        document.querySelectorAll('[data-toast]').forEach((node) => {
            CBS.toast(node.textContent.trim(), {
                type: node.dataset.toast || 'info',
                title: node.dataset.title || ''
            });
            node.remove();
        });
    }

    /* =================================================================
       INSTALL PROMPT

       Chrome/Edge/Android fire beforeinstallprompt when the PWA meets
       the install criteria (HTTPS, manifest, service worker, icons).
       We prevent the default mini-infobar and show our own banner so
       the offer is legible on a phone and can be dismissed properly.

       iOS Safari has no such event: installing is Share -> Add to Home
       Screen, so that platform gets instructions instead of a button.
       ================================================================= */

    const DISMISS_KEY = 'cbs.install.dismissed';
    const DISMISS_DAYS = 30;

    function recentlyDismissed() {
        try {
            const at = Number(localStorage.getItem(DISMISS_KEY) || 0);
            return at && (Date.now() - at) < DISMISS_DAYS * 864e5;
        } catch { return false; }
    }
    function markDismissed() {
        try { localStorage.setItem(DISMISS_KEY, String(Date.now())); } catch { /* private mode */ }
    }

    function isStandalone() {
        return window.matchMedia('(display-mode: standalone)').matches
            || window.navigator.standalone === true;
    }

    function isIOS() {
        return /iphone|ipad|ipod/i.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    }

    function initInstall() {
        const banner = document.getElementById('install-banner');
        if (!banner || isStandalone()) return;

        const btn      = banner.querySelector('[data-install-action]');
        const closeBtn = banner.querySelector('[data-install-dismiss]');
        const text     = banner.querySelector('[data-install-text]');
        let deferred   = null;

        closeBtn?.addEventListener('click', () => {
            banner.classList.remove('is-shown');
            markDismissed();
        });

        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();          // suppress the mini-infobar
            deferred = e;
            if (recentlyDismissed()) return;
            banner.classList.add('is-shown');
        });

        btn?.addEventListener('click', async () => {
            if (!deferred) return;
            banner.classList.remove('is-shown');
            deferred.prompt();
            const { outcome } = await deferred.userChoice;
            deferred = null;
            if (outcome === 'accepted') {
                CBS.toast('Installing CBS Timesheets…', { type: 'ok' });
            } else {
                markDismissed();
            }
        });

        window.addEventListener('appinstalled', () => {
            banner.classList.remove('is-shown');
            markDismissed();
            CBS.toast('Installed. Open it from your home screen.', { type: 'ok', title: 'Ready' });
        });

        // iOS: no event will ever arrive, so offer the manual route.
        if (isIOS() && !recentlyDismissed()) {
            if (text) {
                text.innerHTML = '<b>Install CBS Timesheets</b>' +
                    'Tap Share, then <strong>Add to Home Screen</strong>.';
            }
            if (btn) btn.hidden = true;
            setTimeout(() => banner.classList.add('is-shown'), 2500);
        }
    }

    /* =================================================================
       SERVICE WORKER
       ================================================================= */

    function initServiceWorker() {
        if (!('serviceWorker' in navigator)) return;
        // Registration requires a secure context; localhost counts.
        if (location.protocol !== 'https:' && location.hostname !== 'localhost') return;

        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/portal/sw.js', { scope: '/portal/' })
                .catch(err => console.warn('[CBS] service worker failed:', err));
        });
    }

    /* =================================================================
       CONNECTIVITY
       ================================================================= */

    function initOffline() {
        const bar = document.getElementById('offline-bar');
        if (!bar) return;
        const sync = () => bar.classList.toggle('is-shown', !navigator.onLine);
        window.addEventListener('online', () => {
            sync();
            CBS.toast('Back online.', { type: 'ok', duration: 2600 });
        });
        window.addEventListener('offline', sync);
        sync();
    }

    /* =================================================================
       FORMS
       ================================================================= */

    function initPasswordToggles() {
        document.querySelectorAll('.pw-toggle').forEach((btn) => {
            const input = btn.parentElement.querySelector('input');
            if (!input) return;
            btn.addEventListener('click', () => {
                const show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.innerHTML = '<i class="' + (show ? 'ri-eye-off-line' : 'ri-eye-line') + '"></i>';
                btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                input.focus();
            });
        });
    }

    /**
     * Double-submit guard. On a slow site connection people tap Submit
     * repeatedly; without this that posts the same timesheet twice.
     */
    function initSubmitGuard() {
        document.querySelectorAll('form[data-guard]').forEach((form) => {
            form.addEventListener('submit', () => {
                form.querySelectorAll('button[type=submit], input[type=submit]').forEach((b) => {
                    b.setAttribute('aria-disabled', 'true');
                    if (b.dataset.busy) b.textContent = b.dataset.busy;
                });
                // Re-enable if the page is restored from bfcache
                setTimeout(() => {
                    form.querySelectorAll('[aria-disabled=true]').forEach(b => b.removeAttribute('aria-disabled'));
                }, 12000);
            });
        });
    }

    /** Warn before leaving a half-filled timesheet. */
    function initDirtyGuard() {
        const form = document.querySelector('form[data-dirty-guard]');
        if (!form) return;
        let dirty = false;
        form.addEventListener('input', () => { dirty = true; });
        form.addEventListener('submit', () => { dirty = false; });
        window.addEventListener('beforeunload', (e) => {
            if (!dirty) return;
            e.preventDefault();
            e.returnValue = '';
        });
    }

    /** The top bar gains a hairline and shadow once the page scrolls. */
    function initAppBar() {
        const bar = document.querySelector('.app-bar');
        if (!bar) return;
        const sync = () => bar.classList.toggle('is-scrolled', window.scrollY > 8);
        window.addEventListener('scroll', sync, { passive: true });
        sync();
    }

    /**
     * Live hours on a day form: as the start, end or break changes, the
     * total shows before saving, so a typo (17:00 for 07:00) is caught here.
     */
    function initShiftPreview() {
        document.querySelectorAll('[data-shift]').forEach((form) => {
            const out = form.querySelector('[data-shift-out]');
            const s = form.querySelector('[name=start_time]');
            const e = form.querySelector('[name=end_time]');
            const b = form.querySelector('[name=break_minutes]');
            if (!out || !s || !e) return;
            const calc = () => {
                if (!s.value || !e.value) { out.textContent = '—'; return; }
                const [sh, sm] = s.value.split(':').map(Number);
                const [eh, em] = e.value.split(':').map(Number);
                let mins = (eh * 60 + em) - (sh * 60 + sm);
                if (mins <= 0) mins += 1440;
                mins -= Number(b?.value || 0);
                out.textContent = mins > 0 ? (Math.round(mins / 60 * 100) / 100).toFixed(2) + ' h' : 'check times';
            };
            [s, e, b].forEach(i => i && i.addEventListener('input', calc));
            calc();
        });
    }

    /** "Select all days" style helpers for chip groups. */
    function initConfirm() {
        document.querySelectorAll('[data-confirm]').forEach((el) => {
            el.addEventListener('click', (ev) => {
                if (!window.confirm(el.dataset.confirm)) ev.preventDefault();
            });
        });
    }

    /* =================================================================
       NOTIFICATIONS — bell panel + a light poll for new items
       ================================================================= */
    function initBell() {
        const bell = document.querySelector('[data-bell]');
        if (!bell) return;
        const btn = bell.querySelector('.bell__btn');
        const panel = bell.querySelector('.bell__panel');
        const list = bell.querySelector('[data-bell-list]');
        const badge = bell.querySelector('[data-bell-count]');
        const sub = bell.querySelector('[data-bell-sub]');
        const STORE = 'cbs-seen-notes';

        const open = (yes) => { panel.hidden = !yes; btn.setAttribute('aria-expanded', String(yes)); };
        btn.addEventListener('click', (e) => { e.stopPropagation(); open(panel.hidden); });
        document.addEventListener('click', (e) => { if (!bell.contains(e.target)) open(false); });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !panel.hidden) { open(false); btn.focus(); } });

        const esc = (t) => String(t).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const seen = () => { try { return JSON.parse(localStorage.getItem(STORE) || 'null'); } catch (_) { return null; } };
        const remember = (keys) => { try { localStorage.setItem(STORE, JSON.stringify(keys.slice(-200))); } catch (_) {} };

        function render(data) {
            badge.textContent = data.count;
            badge.hidden = data.count === 0;
            sub.textContent = data.count ? data.count + ' need you' : 'All clear';
            btn.setAttribute('aria-label', 'Notifications' + (data.count ? ', ' + data.count + ' need you' : ''));
            list.innerHTML = data.items.length
                ? data.items.map((i) => '<li><a class="bell__item' + (i.action ? ' is-action' : '') + '" href="' + esc(i.href) + '" data-key="' + esc(i.key) + '">'
                    + '<i class="' + esc(i.icon) + '" aria-hidden="true"></i><span><b>' + esc(i.title) + '</b><small>' + esc(i.meta) + '</small></span></a></li>').join('')
                : '<li class="bell__empty"><i class="ri-check-double-line" aria-hidden="true"></i> Nothing new. You\'re up to date.</li>';
        }

        function announce(items) {
            const before = seen();
            const keys = items.map((i) => i.key);
            if (before !== null) {
                const fresh = items.filter((i) => i.action && !before.includes(i.key));
                if (fresh.length) {
                    bell.classList.remove('is-new'); void bell.offsetWidth; bell.classList.add('is-new');
                    if (window.CBS && CBS.toast) {
                        CBS.toast(fresh.length === 1 ? fresh[0].meta : 'Open the bell to see them.',
                                  { type: 'info', title: fresh.length === 1 ? fresh[0].title : fresh.length + ' new notifications' });
                    }
                }
            }
            remember(Array.from(new Set((before || []).concat(keys))));
        }

        // What the server rendered counts as already seen on first visit.
        announce(Array.from(list.querySelectorAll('[data-key]')).map((a) => ({
            key: a.dataset.key, action: a.classList.contains('is-action'),
            title: (a.querySelector('b') || {}).textContent || '', meta: (a.querySelector('small') || {}).textContent || ''
        })));

        let timer = null;
        async function poll() {
            if (document.hidden) return;
            try {
                const r = await fetch('notifications.php', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                if (r.status === 401) { clearInterval(timer); return; }
                if (!r.ok) return;
                const data = await r.json();
                render(data);
                announce(data.items);
            } catch (_) { /* offline: try again next minute */ }
        }
        timer = setInterval(poll, 60000);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
    }

    /* Small actions that would otherwise be inline handlers, which the
       Content-Security-Policy (script-src 'self') blocks. */
    function initActions() {
        document.addEventListener('click', (e) => {
            const t = e.target.closest('[data-print], [data-reload], [data-open]');
            if (!t) return;
            if (t.hasAttribute('data-print')) { e.preventDefault(); window.print(); }
            else if (t.hasAttribute('data-reload')) { location.reload(); }
            else {
                const d = document.getElementById(t.getAttribute('data-open'));
                if (d) { d.open = true; }
            }
        });
        document.addEventListener('change', (e) => {
            const t = e.target.closest('[data-autosubmit]');
            if (t && t.form) t.form.requestSubmit ? t.form.requestSubmit() : t.form.submit();
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        initActions();
        initBell();
        initAppBar();
        initShiftPreview();
        initConfirm();
        drainFlashes();
        initInstall();
        initOffline();
        initPasswordToggles();
        initSubmitGuard();
        initDirtyGuard();
    });

    initServiceWorker();
})();
