/* Only the public offline notice and icon are cached. Moodle pages, API, media and POST stay on the network. */
self.addEventListener('install', function (event) {
    event.waitUntil(caches.open(USTAR_APP_CACHE).then(async function (cache) {
        for (const url of USTAR_PUBLIC_ASSETS) {
            const response = await fetch(url, {credentials: 'omit', cache: 'reload'});
            if (!response.ok) throw new Error('Public app asset unavailable');
            await cache.put(url, response);
        }
        // Activate Web Push for open installations after the public assets are ready.
        await self.skipWaiting();
    }));
});
self.addEventListener('activate', function (event) {
    event.waitUntil(caches.keys().then(function (keys) {
        return Promise.all(keys.filter(function (key) { return key.startsWith('ustar-app-') && key !== USTAR_APP_CACHE; })
            .map(function (key) { return caches.delete(key); }));
    }).then(function () { return self.clients.claim(); }));
});
self.addEventListener('fetch', function (event) {
    if (event.request.method !== 'GET' || new URL(event.request.url).origin !== self.location.origin) return;
    if (USTAR_PUBLIC_ASSETS.includes(event.request.url)) {
        event.respondWith(caches.open(USTAR_APP_CACHE).then(async function (cache) {
            return await cache.match(event.request.url) || fetch(event.request);
        }));
    } else if (event.request.mode === 'navigate') {
        event.respondWith(fetch(event.request).catch(function () {
            return caches.open(USTAR_APP_CACHE).then(function (cache) { return cache.match(USTAR_PUBLIC_ASSETS[0]); });
        }));
    }
});

const ustarChatUrl = function (data) {
    const url = new URL('local/ustar/messages.php', self.registration.scope);
    if (Number.isSafeInteger(data.taskid) && data.taskid > 0) {
        url.searchParams.set('taskid', data.taskid);
    } else if (Number.isSafeInteger(data.conversationid) && data.conversationid > 0) {
        url.searchParams.set('conversationid', data.conversationid);
    }
    return url.href;
};

self.addEventListener('push', function (event) {
    let data = {};
    try { data = event.data?.json() || {}; } catch (_) { /* A generic notification is still visible. */ }
    const tag = Number.isSafeInteger(data.messageid) && data.messageid > 0 ? 'ustar-chat-' + data.messageid : 'ustar-chat';
    const title = typeof data.sender === 'string' && data.sender ? data.sender : 'USTAR Академия';
    const body = typeof data.body === 'string' && data.body ? data.body : 'Новое сообщение';
    event.waitUntil(self.registration.showNotification(title, {
        body,
        icon: USTAR_PUBLIC_ASSETS[1],
        tag,
        data: {taskid: data.taskid, conversationid: data.conversationid},
    }));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    const url = ustarChatUrl(event.notification.data || {});
    event.waitUntil(self.clients.matchAll({type: 'window', includeUncontrolled: true}).then(function (windows) {
        const existing = windows.find(client => client.url === url);
        return existing ? existing.focus() : self.clients.openWindow(url);
    }));
});
