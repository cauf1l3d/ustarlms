define([], function() {
    'use strict';
    const THEME_KEY='ustar-theme', RAIL_KEY='ustar-rail';
    const sun='<svg class="u-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.42"></path></svg>';
    const moon='<svg class="u-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3 7 7 0 0 0 21 12.8z"></path></svg>';
    const applyTheme=(theme)=>{const b=document.getElementById('u-theme-toggle');document.documentElement.setAttribute('data-ustar-theme',theme);if(b){const dark=theme==='dark';b.innerHTML=dark?sun:moon;b.setAttribute('aria-pressed',dark?'true':'false');b.setAttribute('aria-label',dark?'Включить светлую тему':'Включить тёмную тему');}};
    const applyRail=(mode)=>{const b=document.getElementById('u-rail-toggle');document.documentElement.setAttribute('data-ustar-rail',mode);if(b){const mini=mode==='mini';b.setAttribute('aria-pressed',mini?'true':'false');b.setAttribute('aria-label',mini?'Развернуть навигацию':'Свернуть навигацию');b.title=mini?'Развернуть навигацию':'Свернуть навигацию';}};
    const applyPreset=(preset)=>{document.documentElement.setAttribute('data-ustar-preset',preset);};
    const escapeHtml=(s)=>String(s||'').replace(/[&<>'"]/g,(c)=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
    const initSearch=()=>{
        const trigger=document.getElementById('u-search-trigger'), panel=document.getElementById('u-search-panel'), input=document.getElementById('u-global-search-input'), results=document.getElementById('u-global-search-results'), close=document.getElementById('u-search-close'); if(!trigger||!panel||!input||!results)return;
        let timer=null, controller=null;
        const hide=()=>{panel.hidden=true;trigger.focus();}; const show=()=>{panel.hidden=false;setTimeout(()=>input.focus(),0);};
        trigger.addEventListener('click',show); if(close)close.addEventListener('click',hide); panel.addEventListener('click',(e)=>{if(e.target===panel)hide();});
        document.addEventListener('keydown',(e)=>{if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){e.preventDefault();show();}else if(e.key==='Escape'&&!panel.hidden){e.preventDefault();hide();}});
        input.addEventListener('input',()=>{clearTimeout(timer);const q=input.value.trim();if(q.length<2){results.innerHTML='<p>Начните вводить минимум 2 символа.</p>';return;}timer=setTimeout(async()=>{if(controller)controller.abort();controller=new AbortController();results.innerHTML='<p>Ищем…</p>';try{const r=await fetch(panel.dataset.api+'?q='+encodeURIComponent(q),{credentials:'same-origin',signal:controller.signal});const d=await r.json();if(!d.ok)throw new Error();if(!d.groups||!d.groups.length){results.innerHTML='<p>Ничего не найдено.</p>';return;}results.innerHTML=d.groups.map(g=>'<section><strong>'+escapeHtml(g.label)+'</strong>'+g.items.map(i=>'<a href="'+escapeHtml(i.url)+'"><span>'+escapeHtml(i.label)+'</span><small>'+escapeHtml(i.meta)+'</small></a>').join('')+'</section>').join('');}catch(e){if(e.name!=='AbortError')results.innerHTML='<p>Поиск временно недоступен.</p>'; }},180);});
    };
    const initPresets = () => {
        const trigger = document.getElementById('u-preset-trigger');
        const panel = document.getElementById('u-preset-panel');
        if (!trigger || !panel) {
            return;
        }
        const options = Array.from(panel.querySelectorAll('[data-u-preset]'));
        const status = panel.querySelector('[role="status"]');
        let saving = false;

        const updateSelection = () => {
            const selected = document.documentElement.dataset.ustarPreset;
            options.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.uPreset === selected)));
        };
        const toggle = (open, restoreFocus = false) => {
            panel.hidden = !open;
            trigger.setAttribute('aria-expanded', String(open));
            if (open) {
                updateSelection();
                if (options.length) {
                    options[0].focus();
                }
            } else if (restoreFocus) {
                trigger.focus();
            }
        };
        trigger.addEventListener('click', () => toggle(panel.hidden, true));
        document.addEventListener('click', event => {
            if (!panel.hidden && !panel.contains(event.target) && !trigger.contains(event.target)) {
                toggle(false);
            }
        });
        document.addEventListener('focusin', event => {
            if (!panel.hidden && !panel.contains(event.target) && !trigger.contains(event.target)) {
                toggle(false);
            }
        });
        panel.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault();
                toggle(false, true);
            }
        });
        options.forEach(button => button.addEventListener('click', async () => {
            if (saving) {
                return;
            }
            const preset = button.dataset.uPreset;
            saving = true;
            status.textContent = 'Сохраняем оформление…';
            try {
                const response = await fetch(panel.dataset.prefUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: new URLSearchParams({preset, sesskey: panel.dataset.sesskey})
                });
                const data = await response.json();
                if (!response.ok || !data.ok || data.preset !== preset) {
                    throw new Error('Preset preference was not saved');
                }
                applyPreset(preset);
                updateSelection();
                status.textContent = '';
                if (!panel.hidden) {
                    toggle(false, true);
                }
            } catch (error) {
                status.textContent = 'Не удалось сохранить оформление. Попробуйте ещё раз.';
            } finally {
                saving = false;
            }
        }));
    };
    const init=()=>{let theme='light',rail='full',preset=document.documentElement.getAttribute('data-ustar-preset')||'yellow';try{const t=localStorage.getItem(THEME_KEY),r=localStorage.getItem(RAIL_KEY);if(['light','dark'].includes(t))theme=t;if(['full','mini'].includes(r))rail=r;}catch(e){}applyTheme(theme);applyRail(rail);applyPreset(preset);
        const tb=document.getElementById('u-theme-toggle');if(tb)tb.addEventListener('click',()=>{const n=document.documentElement.getAttribute('data-ustar-theme')==='dark'?'light':'dark';applyTheme(n);try{localStorage.setItem(THEME_KEY,n);}catch(e){}});
        const rb=document.getElementById('u-rail-toggle');if(rb&&!rb.dataset.ready){rb.addEventListener('click',()=>{const n=document.documentElement.getAttribute('data-ustar-rail')==='mini'?'full':'mini';applyRail(n);try{localStorage.setItem(RAIL_KEY,n);}catch(e){}});rb.dataset.ready='true';rb.disabled=false;}
        initSearch(); initPresets();
    };
    return {init:init};
});
