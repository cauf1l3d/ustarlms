(function () {
    'use strict';
    const source = document.currentScript;
    if (!source || !window.M?.cfg?.sesskey) return;
    const endpoint = new URL('messages_api.php', source.src);
    let last = 0;
    function record() {
        const now = Date.now();
        if (document.hidden || now - last < 60000) return;
        last = now;
        const body = new URLSearchParams({action: 'activity', sesskey: M.cfg.sesskey});
        fetch(endpoint, {method: 'POST', body, credentials: 'same-origin', cache: 'no-store'}).catch(() => {});
    }
    document.addEventListener('pointerdown', record, {passive: true});
    document.addEventListener('keydown', record);
    document.addEventListener('visibilitychange', record);
    record();
}());
