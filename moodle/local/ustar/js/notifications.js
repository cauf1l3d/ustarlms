(() => {
    'use strict';
    function init() {
        const root = document.querySelector('.u-notifications-page');
        if (!root || !window.fetch) return;
        const list = root.querySelector('.u-notification-list');
        const status = root.querySelector('[data-notice-status]');
        const total = root.querySelector('[data-unread-total]');
        let busy = false;
        async function run(control, operation) {
            if (busy) return;
            busy = true;
            root.setAttribute('aria-busy', 'true');
            control?.setAttribute('aria-disabled', 'true');
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 15000);
            try {
                status.textContent = 'Обновляем…';
                await operation(controller.signal);
            } catch (error) {
                status.textContent = 'Не удалось подтвердить результат. Повторите попытку.';
            } finally {
                clearTimeout(timer);
                control?.removeAttribute('aria-disabled');
                root.removeAttribute('aria-busy');
                busy = false;
            }
        }
        root.addEventListener('click', event => {
            const link = event.target.closest('[data-next-notices]');
            if (!link || event.button || event.ctrlKey || event.shiftKey || event.metaKey || event.altKey) return;
            event.preventDefault();
            run(link, async signal => {
                const url = new URL(link.href);
                url.searchParams.set('portion', '1');
                const response = await fetch(url, {signal, cache: 'no-store'});
                if (!response.ok || response.redirected) throw new Error();
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                if (!page.querySelector('.u-notification-list')) throw new Error();
                const next = page.querySelector('[data-next-notices]');
                const seen = new Set([...list.children].map(node => node.dataset.notice));
                const rows = [...page.querySelectorAll('[data-notice]')].filter(row => !seen.has(row.dataset.notice));
                list.append(...rows);
                if (document.activeElement === link && rows.length) rows[0].focus({preventScroll:true});
                if (next) link.href = next.href;
                else link.remove();
                status.textContent = 'Добавлено уведомлений — ' + rows.length;
            });
        });
        root.addEventListener('submit', event => {
            const form = event.target;
            const data = new FormData(form);
            const action = data.get('action');
            if (!['all','read','ack'].includes(action)) return;
            event.preventDefault();
            data.set('inline', '1');
            run(event.submitter, async signal => {
                const response = await fetch(form.getAttribute('action') || location.href, {method:'POST', body:data, signal, headers:{Accept:'application/json'}});
                if (!response.ok || response.redirected) throw new Error();
                const result = await response.json();
                if (!result.ok || result.action !== action || !Number.isInteger(result.unread)) throw new Error();
                const current = form.closest('[data-notice]');
                const rows = current ? [current] : list.querySelectorAll('.is-unread');
                if (form.contains(document.activeElement)) (current || rows[0])?.focus({preventScroll:true});
                for (const row of rows) {
                    row.classList.remove('is-unread');
                    row.querySelector('input[name=action][value=read]')?.form.remove();
                    if (action === 'ack') form.remove();
                    let receipt = row.querySelector('[data-receipt]');
                    if (!receipt) {
                        receipt = document.createElement('span');
                        receipt.dataset.receipt = '';
                        row.querySelector('.u-notification-actions').append(receipt);
                    }
                    receipt.textContent = result.label;
                }
                if (total) {
                    total.textContent = result.unread;
                    total.closest('form').hidden = !result.unread;
                }
                document.querySelectorAll('[data-attention-count="notifications"]').forEach(item => {
                    const badge = item.querySelector('[data-attention-badge]');
                    if (!badge) return;
                    badge.hidden = !result.unread;
                    badge.textContent = result.unread > 99 ? '99+' : result.unread;
                    item.setAttribute('aria-label', item.dataset.attentionLabel +
                        (result.unread ? ' · непрочитано ' + result.unread : ''));
                });
                // The task badge is a separate server-derived subset of unread notifications.
                // Refresh all shell counters after the successful write, without guessing task counts.
                document.dispatchEvent(new Event('ustar-attention-counts-changed'));
                status.textContent = action === 'all' ? 'Все уведомления прочитаны.' : result.label;
            });
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
