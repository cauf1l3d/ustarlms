(() => {
    'use strict';
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && !e.defaultPrevented && !document.querySelector('dialog[open], [aria-modal=true]:not([hidden])')) {
            document.querySelector('.hc-close')?.click();
        }
    });
    const root = document.querySelector('.hc-board');
    if (!root) return;
    const scroller = root.querySelector('.hc-scroll');
    const today = root.querySelector('.hc-today');
    const line = root.querySelector('.hc-now');
    if (line) {
        const tick = () => {
            line.style.top = (Date.now()/1000 - Number(line.dataset.start))/30 + 'px';
            line.hidden = line.offsetTop >= line.parentElement.clientHeight;
        };
        tick();
        setInterval(tick,60000);
    }
    const timed = root.querySelector('.hc-track');
    if (timed) scroller.scrollTop = 8*120;
    if (today) scroller.scrollLeft = today.getBoundingClientRect().left - scroller.getBoundingClientRect().left - scroller.clientWidth/2 + today.clientWidth/2;
    const list = root.querySelector('[data-hc-list]');
    root.querySelector('[data-agenda]').onclick = e => {
        list.hidden = !list.hidden;
        scroller.hidden = !list.hidden;
        e.currentTarget.textContent = list.hidden ? 'Расписание' : 'Вернуться к сетке';
    };
    root.querySelector('[data-hc-search]').oninput = e => {
        const q = e.target.value.toLowerCase().trim();
        root.querySelectorAll('.hc-card').forEach(card => { card.hidden = !card.textContent.toLowerCase().includes(q); });
        root.querySelectorAll('details:not(.hc-add)').forEach(more => { more.open = !!q; });
        list.querySelectorAll('section').forEach(day => { day.hidden = !day.querySelector('.hc-card:not([hidden])'); });
    };
    const form = root.querySelector('[data-hc-move]');
    if (!form) return;
    let active, over;
    const clear = () => {
        over?.classList.remove('hc-over');
        over = null;
    };
    scroller.addEventListener('dragstart', e => {
        active = e.target.closest('[data-mid]');
        if (!active) { e.preventDefault(); return; }
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain',active.dataset.mid);
    });
    function target(e) {
        const col = document.elementFromPoint(e.clientX,e.clientY)?.closest('[data-date]');
        if (!scroller.contains(col)) return;
        if (!col || !active) return;
        const track = col.querySelector('.hc-track');
        let clock = active.dataset.clock;
        let slot = col;
        if (track) {
            const y = Math.floor((e.clientY-track.getBoundingClientRect().top)/2);
            slot = track.querySelectorAll('.hc-hour')[Math.floor(y/60)];
            if (!slot) return;
            clock = slot.dataset.clock.slice(0,3) + String(Math.floor(y%60/15)*15).padStart(2,'0');
        }
        return {slot,clock,date:col.dataset.date};
    }
    scroller.addEventListener('dragover', e => {
        const dest = target(e);
        clear();
        if (!dest) return;
        e.preventDefault();
        over = dest.slot;
        over.classList.add('hc-over');
    });
    scroller.addEventListener('dragend', () => { clear(); active = null; });
    scroller.addEventListener('drop', e => {
        const dest = target(e);
        if (!dest) return;
        e.preventDefault();
        clear();
        move(dest);
    });
    let touch;
    scroller.addEventListener('pointerdown', e => {
        if (touch || !e.isPrimary || !e.target.closest('.hc-touch')) return;
        e.preventDefault();
        active = e.target.closest('[data-mid]');
        touch = e.pointerId;
        e.target.setPointerCapture(touch);
    });
    scroller.addEventListener('pointermove', e => {
        if (e.pointerId !== touch) return;
        clear();
        over = target(e)?.slot;
        over?.classList.add('hc-over');
    });
    scroller.addEventListener('lostpointercapture', e => {
        if (e.pointerId !== touch) return;
        touch = active = null;
        clear();
    });
    scroller.addEventListener('pointerup', e => {
        if (e.pointerId !== touch) return;
        const dest = target(e);
        clear();
        if (dest) move(dest);
        touch = active = null;
    });
    scroller.addEventListener('click', e => {
        if (e.target.closest('.hc-touch')) e.preventDefault();
    });
    function move(dest) {
        if (!confirm('Перенести только эту встречу на ' + dest.date.split('-').reverse().join('.') + ' в ' + dest.clock + '?')) return;
        form.elements.meetingid.value = active.dataset.mid;
        form.elements.briefrevision.value = active.dataset.rev;
        form.elements.targetdate.value = dest.date;
        form.elements.targetclock.value = dest.clock;
        form.requestSubmit();
    }
})();
