// SW Version: 4 — takes over at once; config from the server, Firebase-shown notifications not repeated.
// Served by the route /firebase-messaging-sw.js from config('services.firebase')
// (the public web values of the Firebase console; no secret here), so a
// site uses whatever project its .env names.

importScripts('https://www.gstatic.com/firebasejs/10.7.1/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/10.7.1/firebase-messaging-compat.js');

firebase.initializeApp({
    apiKey: @json(config('services.firebase.api_key')),
    authDomain: @json(config('services.firebase.auth_domain')),
    projectId: @json(config('services.firebase.project_id')),
    storageBucket: @json(config('services.firebase.storage_bucket')),
    messagingSenderId: @json(config('services.firebase.messaging_sender_id')),
    appId: @json(config('services.firebase.app_id')),
});

const messaging = firebase.messaging();

// A new version (e.g. another Firebase project in .env) takes over at once
// instead of waiting until every panel tab is closed.
self.addEventListener('install', function () {
    self.skipWaiting();
});
self.addEventListener('activate', function (event) {
    event.waitUntil(self.clients.claim());
});

// Page-visibility tracking via BroadcastChannel. The page posts its
// document.hidden state on visibilitychange (and once at load); the SW
// uses the latest value to decide whether to show the OS notification.
// This is more reliable than client.focused — Chrome treats unfocused
// (but visible) tabs as "focused: true" sometimes and "false" other times.
let pageVisible = false;
let _channel = null;
try {
    _channel = new BroadcastChannel('fcm-channel');
    _channel.onmessage = function (e) {
        if (e.data && e.data.type === 'visibility') {
            pageVisible = !e.data.hidden;
        }
    };
} catch (_) {
    // Older browsers / private mode may not support BroadcastChannel —
    // fall back to client.focused below.
}

messaging.onBackgroundMessage(function (payload) {
    // A message with a notification block (GYS Notification service) is
    // already shown by Firebase itself.
    if (payload.notification) {
        return;
    }

    const title = (payload.data && payload.data.title)
        || (payload.notification && payload.notification.title)
        || 'Arıza Takip';
    const body = (payload.data && payload.data.body)
        || (payload.notification && payload.notification.body)
        || '';
    const url = (payload.data && payload.data.url) || '/';

    // Multi-layer dedup. Any one signal that the page is alive in this
    // browser suppresses the OS popup so the user never sees both the
    // Filament toast AND a duplicate native notification:
    //
    //   1) pageVisible — set via the BroadcastChannel handshake from
    //      fcm-init.blade.php on visibilitychange / pageshow.
    //   2) clients.matchAll — at least one window scoped to this SW
    //      reports visibilityState === 'visible'.
    //   3) clients.focused — fallback when the browser doesn't expose
    //      visibilityState on the Client interface (some Chromium builds).
    self.clients.matchAll({ type: 'window', includeUncontrolled: true })
        .then(function (clientList) {
            const anyVisible = clientList.some(function (c) {
                return c.visibilityState === 'visible' || c.focused;
            });
            if (pageVisible || anyVisible) {
                return;
            }
            self.registration.showNotification(title, {
                body: body,
                icon: '/img/talep-mark-192.png',
                badge: '/img/talep-mark-192.png',
                data: { url: url },
                requireInteraction: false,
            });
        });
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    const url = (event.notification.data && event.notification.data.url) || '/';

    event.waitUntil(
        clients.matchAll({ type: 'window' }).then(function (clientList) {
            for (const client of clientList) {
                if (client.url.includes(self.location.origin) && 'focus' in client) {
                    client.focus();
                    if ('navigate' in client) {
                        client.navigate(url);
                    }
                    return;
                }
            }
            return clients.openWindow(url);
        })
    );
});
