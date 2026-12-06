(function () {
    'use strict';

    function init() {
        const panel = document.querySelector('[data-ustar-webpush]');
        if (!panel) return;
        const button = panel.querySelector('button');
        const label = button.querySelector('span');
        const status = panel.querySelector('[role=status]');
        const showStatus = (text) => {
            status.textContent = text;
            status.hidden = !text;
        };
        const ios = /iPhone|iPad|iPod/.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        if (ios && !navigator.standalone && !window.matchMedia('(display-mode: standalone)').matches) {
            panel.hidden = false;
            button.hidden = true;
            showStatus('Для уведомлений откройте Академию с экрана «Домой».');
            return;
        }
        if (!window.isSecureContext || !('serviceWorker' in navigator)
                || !('PushManager' in window) || !('Notification' in window)) return;

        const call = async (action, subscription) => {
            const body = new URLSearchParams({action, sesskey: panel.closest('[data-chat-root]').dataset.sesskey});
            if (subscription && action === 'status') body.set('endpoint', subscription.endpoint);
            if (subscription && action === 'subscribe') body.set('subscription', JSON.stringify(subscription.toJSON()));
            const response = await fetch(panel.dataset.url, {method: 'POST', credentials: 'same-origin', body});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || 'Не удалось изменить настройку уведомлений.');
            return result;
        };
        const raw = panel.dataset.key.replace(/-/g, '+').replace(/_/g, '/');
        const key = Uint8Array.from(atob(raw.padEnd(Math.ceil(raw.length / 4) * 4, '=')), char => char.charCodeAt(0));
        panel.hidden = false;
        button.disabled = true;
        const timeout = setTimeout(() => showStatus('Веб-приложение не готово к подписке. Откройте его заново.'), 8000);
        navigator.serviceWorker.ready.then(async registration => {
            let subscription = await registration.pushManager.getSubscription();
            let active = Boolean((await call('status', subscription)).active && subscription);
            if (subscription && !active) {
                // Release a browser subscription left by a previous account before showing the opt-in button.
                await subscription.unsubscribe();
                subscription = null;
            }
            const render = () => {
                label.textContent = active ? 'Отключить уведомления' : 'Включить уведомления';
                button.setAttribute('aria-pressed', String(active));
                button.disabled = false;
            };
            clearTimeout(timeout);
            showStatus('');
            render();

            button.addEventListener('click', async () => {
                button.disabled = true;
                showStatus('');
                try {
                    if (active) {
                        await call('unsubscribe');
                        active = false;
                        if (subscription) {
                            const previous = subscription;
                            subscription = null;
                            await previous.unsubscribe();
                        }
                        showStatus('Уведомления на этом устройстве отключены.');
                    } else {
                        // Safari needs subscribe() to be invoked from the user's gesture.
                        subscription = subscription || await registration.pushManager.subscribe({
                            userVisibleOnly: true, applicationServerKey: key,
                        });
                        await call('subscribe', subscription);
                        active = true;
                        showStatus('Уведомления на этом устройстве включены.');
                    }
                } catch (error) {
                    showStatus(Notification.permission === 'denied'
                        ? 'Разрешите уведомления для Академии в настройках устройства.'
                        : (error.message || 'Не удалось настроить уведомления.'));
                } finally {
                    render();
                }
            });
        }).catch(() => {
            clearTimeout(timeout);
            showStatus('Не удалось проверить подписку. Откройте Академию заново.');
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once: true});
    else init();
}());
