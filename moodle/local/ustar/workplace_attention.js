(() => {
    'use strict';

    function init() {
        const stack = document.querySelector('[data-workplace-attention]');
        if (!stack) return;
        const cards = stack.querySelector('[data-attention-cards]');
        const announce = stack.querySelector('[data-attention-announce]');
        const phone = window.matchMedia('(max-width: 767px)');
        const baseDelay = 12000;
        const storageKey = 'ustar-attention-seen-' + stack.dataset.actor;
        let since = Number(stack.dataset.since);
        let seen = new Set();
        let timer;
        let pending = false;
        let stopped = false;
        let delay = baseDelay;
        let revision = '';
        let countsAt = 0;
        let refreshGeneration = 0;

        try {
            const remembered = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
            if (Array.isArray(remembered)) seen = new Set(remembered.slice(-100));
        } catch (e) {
            // The in-memory set also covers browsers where storage is unavailable.
        }

        function request(values, options = {}) {
            return fetch(stack.dataset.url, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                body: new URLSearchParams({sesskey: stack.dataset.sesskey, ...values}),
                ...options,
            });
        }

        function showCounts(counts) {
            document.querySelectorAll('[data-attention-count]').forEach(item => {
                const count = Number(counts[item.dataset.attentionCount]) || 0;
                const label = item.dataset.attentionLabel;
                const badge = item.querySelector('[data-attention-badge]');
                badge.hidden = count === 0;
                badge.textContent = count > 99 ? '99+' : count;
                item.setAttribute('aria-label', count ? label + ' · непрочитано ' + count : label);
            });
        }

        function present(event, url) {
            const card = document.createElement('article');
            card.className = 'u-attention-card';
            const link = document.createElement('a');
            link.href = url.href;
            const kind = document.createElement('small');
            kind.textContent = event.label;
            const title = document.createElement('strong');
            title.textContent = event.title;
            link.append(kind, title);
            if (event.text) {
                const preview = document.createElement('p');
                preview.textContent = event.text;
                link.append(preview);
            }
            const close = document.createElement('button');
            close.type = 'button';
            close.textContent = '×';
            close.setAttribute('aria-label', 'Скрыть уведомление');
            card.append(link, close);

            let expiry;
            function expire() {
                clearTimeout(expiry);
                expiry = setTimeout(() => {
                    if (card.matches(':hover, :focus-within')) {
                        expire();
                    } else {
                        card.remove();
                    }
                }, 10000);
            }
            close.addEventListener('click', () => {
                clearTimeout(expiry);
                const fallback = (card.nextElementSibling || card.previousElementSibling)?.querySelector('a')
                    || document.querySelector('.u-iconbtn[data-attention-count="notifications"]');
                card.remove();
                fallback?.focus({preventScroll: true});
            });
            if (event.noticeid) {
                link.addEventListener('click', () => {
                    request({noticeid: event.noticeid, source: event.source}, {keepalive: true}).catch(() => {});
                });
            }
            cards.prepend(card);
            announce.textContent = event.label + '. ' + event.title;
            expire();
        }

        function showEvents(events) {
            const chat = document.querySelector('[data-chat-root]');
            const candidates = [];
            for (const event of events) {
                if (seen.has(event.key)) continue;
                seen.add(event.key);
                const currentChat = event.task
                    ? Number(chat?.dataset.taskid) === event.task
                    : Number(chat?.dataset.conversation) === event.conversation;
                if (event.kind === 'message' && currentChat) continue;
                const url = new URL(event.url, location.href);
                if (url.origin === location.origin) candidates.push({event, url});
            }
            const maximum = phone.matches ? 1 : 3;
            const available = Math.max(0, maximum - cards.childElementCount);
            if (available) {
                candidates.slice(0, available).reverse().forEach(({event, url}) => present(event, url));
            }
            seen = new Set([...seen].slice(-100));
            try {
                sessionStorage.setItem(storageKey, JSON.stringify([...seen]));
            } catch (e) {
                // Keep deduplication for this document.
            }
        }

        function schedule(ms = delay) {
            clearTimeout(timer);
            if (!stopped && !document.hidden) timer = setTimeout(poll, ms);
        }

        async function poll() {
            if (pending || stopped || document.hidden) return;
            if (document.body.classList.contains('u-chat-keyboard') || document.querySelector('dialog[open]')) {
                schedule();
                return;
            }
            pending = true;
            const generation = refreshGeneration;
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 8000);
            try {
                const known = Date.now() - countsAt < 48000 ? revision : '';
                const response = await request({since, revision: known}, {signal: controller.signal});
                if (response.status === 401 || response.status === 403) {
                    stopped = true;
                    cards.replaceChildren();
                    return;
                }
                const data = await response.json();
                if (!response.ok || !data.ok) throw new Error();
                // A notification write may have finished while this older read was in flight.
                if (generation !== refreshGeneration) return;
                if (data.counts) {
                    showCounts(data.counts);
                    countsAt = Date.now();
                }
                revision = data.revision;
                if (!document.hidden) showEvents(data.events);
                // Keep a rolling overlap so a message committed after the read still appears.
                since = Math.max(since, data.time - 120);
                delay = baseDelay;
            } catch (e) {
                delay = Math.min(60000, delay * 2);
            } finally {
                clearTimeout(timeout);
                pending = false;
                schedule(generation !== refreshGeneration ? 0 : delay);
            }
        }

        document.addEventListener('ustar-attention-counts-changed', () => {
            refreshGeneration++;
            revision = '';
            countsAt = 0;
            if (!pending) schedule(0);
        });
        document.addEventListener('visibilitychange', () => schedule(0));
        window.addEventListener('pageshow', event => {
            if (event.persisted) schedule(0);
        });
        schedule(2000);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, {once: true});
    } else {
        init();
    }
})();
