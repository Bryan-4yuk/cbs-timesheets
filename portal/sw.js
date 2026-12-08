/**
 * Service worker — CBS Timesheet Portal
 *
 * Caching policy is deliberately conservative, because this application
 * shows payroll data behind a login:
 *
 *   - The app shell (CSS, JS, icons, offline page) is cached. Static,
 *     public, safe.
 *   - HTML pages are NEVER cached. A cached dashboard would survive
 *     sign-out and could be read by the next person holding the phone.
 *     Navigations go to the network; if the network is gone, the user
 *     gets the offline page instead of stale hours.
 *   - No POST is ever intercepted. Submitting a timesheet must reach the
 *     server or fail loudly — a queued write that silently lands hours
 *     later is worse than an error.
 */

const VERSION    = 'cbs-portal-v2';
const SHELL      = `${VERSION}-shell`;
const OFFLINE_URL = '/portal/offline.html';

const SHELL_ASSETS = [
    OFFLINE_URL,
    '/portal/assets/portal.css',
    '/portal/assets/portal.js',
    '/portal/manifest.webmanifest',
    '/assets/brand/icon-96.png',
    '/assets/brand/icon-192.png',
    '/assets/brand/icon-512.png',
    '/assets/brand/apple-touch-icon.png'
];

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(SHELL);
        // addAll is atomic: one 404 would reject the whole install and
        // leave the user with no offline page at all. Add individually.
        await Promise.all(SHELL_ASSETS.map(async (url) => {
            try { await cache.add(new Request(url, { cache: 'reload' })); }
            catch (err) { console.warn('[sw] skipped', url, err); }
        }));
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(
            keys.filter(k => k.startsWith('cbs-portal-') && k !== SHELL)
                .map(k => caches.delete(k))
        );
        if (self.registration.navigationPreload) {
            await self.registration.navigationPreload.enable();
        }
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    const { request } = event;

    // Only ever touch same-origin GETs.
    if (request.method !== 'GET') return;
    if (new URL(request.url).origin !== self.location.origin) return;

    // --- Navigations: network only, offline page as the fallback --------
    if (request.mode === 'navigate') {
        event.respondWith((async () => {
            try {
                const preload = await event.preloadResponse;
                if (preload) return preload;
                return await fetch(request);
            } catch {
                const cache = await caches.open(SHELL);
                return (await cache.match(OFFLINE_URL)) ||
                       new Response('Offline', { status: 503, headers: { 'Content-Type': 'text/plain' } });
            }
        })());
        return;
    }

    // --- Static shell assets: stale-while-revalidate --------------------
    if (/\.(css|js|png|svg|webp|ico|woff2?|webmanifest)$/i.test(new URL(request.url).pathname)) {
        event.respondWith((async () => {
            const cache  = await caches.open(SHELL);
            const cached = await cache.match(request);

            const network = fetch(request).then((res) => {
                if (res && res.status === 200 && res.type === 'basic') {
                    cache.put(request, res.clone());
                }
                return res;
            }).catch(() => null);

            return cached || (await network) ||
                   new Response('', { status: 504 });
        })());
    }

    // Everything else (API-ish GETs) falls through to the network
    // untouched. No caching of authenticated JSON.
});

/** Lets the page tell a waiting worker to take over immediately. */
self.addEventListener('message', (event) => {
    if (event.data === 'SKIP_WAITING') self.skipWaiting();
});
