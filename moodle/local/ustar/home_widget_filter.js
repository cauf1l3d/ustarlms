(function () {
    'use strict';
    function planPreservation(protectedCards, incomingCards) {
        const matched = protectedCards.map(old => incomingCards.find(next => next.id === old.id && next.version === old.version && next.form === old.form));
        return matched.every(Boolean) ? matched : null;
    }
    function requestGate() {
        let current;
        return {
            start() {
                if (current) { current.abort(); }
                current = new AbortController();
                return current;
            },
            current(token) { return current === token && !token.signal.aborted; }
        };
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {planPreservation, requestGate};
        return;
    }
    function init() {
        const widget = document.querySelector('#hw-other[data-hw-fragment]');
        if (!widget || !window.fetch || !window.AbortController || !window.DOMParser) { return; }
        const gate = requestGate();
        const status = widget.querySelector('[data-hw-status]');
        if (!status || !widget.querySelector('[data-hw-list]')) { return; }
        function show(message) {
            status.hidden = !message;
            status.textContent = message;
        }
        const dirty = event => {
            const card = event.target.closest('[data-hw-task]');
            if (card && widget.contains(card)) { card.dataset.hwDirty = '1'; }
        };
        widget.addEventListener('input', dirty);
        widget.addEventListener('change', dirty);
        const info = node => ({
            id: node.dataset.hwTask, version: node.dataset.hwVersion, node,
            // A same-version task can lose its report action when actor rights change.
            form: JSON.stringify([...node.querySelectorAll('form')].map(form => [
                form.getAttribute('action'), form.getAttribute('method'),
                [...form.querySelectorAll('input,textarea,select')].map(input => [
                    input.name, input.type, input.required,
                    input.type === 'hidden' ? input.value : null
                ])
            ]))
        });
        widget.addEventListener('click', async event => {
            const link = event.target.closest('a[data-hw-filter]');
            if (!link || !widget.contains(link) || event.defaultPrevented || event.button !== 0 ||
                    event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target || link.hasAttribute('download')) { return; }
            const filter = link.dataset.hwFilter;
            if (!['active', 'late', 'review', 'done', 'all'].includes(filter)) { return; }
            const endpoint = new URL(widget.dataset.hwFragment, location.href);
            if (endpoint.origin !== location.origin) { return; }
            event.preventDefault();
            endpoint.searchParams.set('hwfilter', filter);
            const token = gate.start();
            widget.setAttribute('aria-busy', 'true');
            show('Загрузка…');
            try {
                const response = await fetch(endpoint.href, {credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: token.signal});
                if (!response.ok || response.redirected) { throw new Error('request'); }
                const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
                if (!gate.current(token)) { return; }
                const next = doc.querySelector('#hw-other');
                const list = next && next.querySelector('[data-hw-list]');
                const all = next && next.querySelector('[data-hw-all]');
                const oldList = widget.querySelector('[data-hw-list]');
                const oldAll = widget.querySelector('[data-hw-all]');
                const selected = next && next.querySelector('[data-hw-filter][aria-current=true]');
                if (!list || !all || !oldList || !oldAll || !selected || selected.dataset.hwFilter !== filter) {
                    throw new Error('invalid fragment');
                }
                const protectedCards = [...oldList.querySelectorAll('[data-hw-task]')]
                    .filter(card => card.dataset.hwDirty === '1' || card.querySelector('details[open] form')).map(info);
                const fresh = [...list.querySelectorAll('[data-hw-task]')].map(info);
                const matches = planPreservation(protectedCards, fresh);
                if (!matches) {
                    show('Открытый отчёт не входит в новый список или изменился. Сохраните отчёт или закройте его без изменений и повторите.');
                    return;
                }
                protectedCards.forEach((card, i) => matches[i].node.replaceWith(card.node));
                oldList.replaceWith(list);
                oldAll.replaceWith(all);
                widget.querySelectorAll('[data-hw-filter]').forEach(chip => {
                    if (chip.dataset.hwFilter === filter) { chip.setAttribute('aria-current', 'true'); }
                    else { chip.removeAttribute('aria-current'); }
                });
                const create = widget.querySelector('[data-hw-create]');
                if (create) {
                    const url = new URL(create.href);
                    url.searchParams.set('hwfilter', filter);
                    create.href = url.href;
                }
                const url = new URL(location.href);
                url.searchParams.set('hwfilter', filter);
                history.replaceState(history.state, '', url.href);
                show('');
            } catch (error) {
                if (gate.current(token)) { show('Не удалось обновить задачи. Повторите выбор фильтра.'); }
            } finally {
                if (gate.current(token)) { widget.removeAttribute('aria-busy'); }
            }
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); }
    else { init(); }
}());
