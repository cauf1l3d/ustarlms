// Harmony presentation for the Academy shell.
(() => {
    'use strict';
    if (!location.pathname.includes('/local/ustar/')) return;
    const root = document.documentElement;
    let enabled = true;
    try {if(localStorage.getItem('ustar-harmony-wine')==='1') root.setAttribute('data-wine','');}catch(_){}
    if (enabled) root.dataset.ustarDesign = '04';
    function el(tag, cls, text) {
        const node = document.createElement(tag);
        node.className = cls;
        node.textContent = text;
        return node;
    }
    const now = new Date();
    const date = new Intl.DateTimeFormat('ru-RU',{dateStyle:'full',timeZone:'Europe/Moscow'});
    const [year,month,day] = new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Moscow'}).format(now).split('-').map(Number);
    const moscow = new Date(year,month-1,day);
    function calendar(link) {
        const box = el('section','lab-calendar','');
        box.setAttribute('aria-label','Перейти к дате в календаре');
        const head = el('div','lab-month','');
        const title = el('strong','','');
        title.setAttribute('aria-live','polite');
        const grid = el('div','lab-days','');
        const cursor = new Date(moscow.getFullYear(),moscow.getMonth(),1);
        function draw() {
            title.textContent = cursor.toLocaleString('ru-RU',{month:'long'})+' '+cursor.getFullYear();
            grid.replaceChildren();
            for (const day of 'Пн Вт Ср Чт Пт Сб Вс'.split(' ')) grid.append(el('span','',day));
            const d = new Date(cursor);
            while (d.getMonth() === cursor.getMonth()) {
                const url = new URL(link.href);
                const iso = [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');
                url.searchParams.set('focusdate',iso);
                url.searchParams.set('calview','day');
                const a = el('a','',d.getDate());
                a.href = url.href;
                a.setAttribute('aria-label',d.toLocaleDateString('ru-RU',{dateStyle:'full'}));
                if (d.getDate()===1) a.style.gridColumnStart = (d.getDay()+6)%7+1;
                if (d.toDateString()===moscow.toDateString()) a.setAttribute('aria-current','date');
                grid.append(a);
                d.setDate(d.getDate()+1);
            }
        }
        head.append(title);
        for (const step of [-1,1]) {
            const b = el('button','',step<0?'‹':'›');
            b.type='button';
            b.setAttribute('aria-label',step<0?'Предыдущий месяц':'Следующий месяц');
            b.onclick=()=>{cursor.setMonth(cursor.getMonth()+step);draw();};
            head.append(b);
        }
        box.append(head,grid);
        draw();
        return box;
    }
    let teardown=()=>{};
    function button(text,run,cls='plus-btn'){
        const b=el('button',cls,text);
        b.type='button';
        b.addEventListener('click',run);
        return b;
    }
    function dashboard(){
        const grid=document.querySelector('[data-home-layout]');
        if(!grid || !enabled) return;
        const actor=document.querySelector('[data-actor]')?.dataset.actor||window.M?.cfg?.userId;
        const storage='ustar04.widgets.'+actor;
        const stop=new AbortController(), signal=stop.signal;
        const hero=grid.querySelector('.u-home-hero');
        const art=hero?.querySelector('.u-home-hero__brand');
        const motion=matchMedia('(prefers-reduced-motion: reduce)');
        let timer,anim,io;
        if(art){
            const plate=el('span','plus-art','');
            plate.setAttribute('aria-hidden','true');
            plate.append(el('i','plus-mark',''),el('i','plus-leaf',''),el('i','plus-leaf second',''));
            hero.append(plate);
            let last=-10000;
            function turn(){
                if(motion.matches || performance.now()-last<3800) return;
                last=performance.now();
                hero.classList.add('turn04');
                anim=setTimeout(()=>hero.classList.remove('turn04'),3400);
            }
            hero.addEventListener('pointerenter',e=>{if(e.pointerType==='mouse') turn();},{signal});
            hero.addEventListener('click',e=>{if(!e.target.closest('button,a')) turn();},{signal});
            if(window.IntersectionObserver){
                let seen=false;
                io=new IntersectionObserver(([entry])=>{
                    if(entry.intersectionRatio>.88) seen=true;
                    if(seen && entry.boundingClientRect.top<0 && entry.intersectionRatio<.87 && entry.intersectionRatio>.2){
                        seen=false;turn();
                    }
                },{threshold:[.3,.65,.86,.9]});
                io.observe(hero);
            }
        }
        teardown=()=>{
            stop.abort();io?.disconnect();clearInterval(timer);clearTimeout(anim);
            hero?.classList.remove('turn04');grid.classList.remove('plus-grid');
            document.querySelectorAll('.plus-art,.plus-bar,.plus-dialog,.plus-extra,.plus-slot').forEach(n=>n.remove());
        };
        grid.classList.add('plus-grid');
        if(!grid.matches('[data-editable="1"],[data-editable="true"]'))return;
        const native=()=>Array.from(grid.children).filter(n=>n.dataset.homeBlock);
        const all=()=>Array.from(grid.children).filter(n=>n.dataset.homeBlock||n.dataset.extra);
        const label=n=>n.dataset.homeLabel;
        const bar=el('div','plus-bar','');
        const edit=button('＋ Виджеты',()=>open());
        let undoState;
        const undo=button('Отменить',()=>{
            if(!undoState)return;
            const prev=undoState;
            commit(prev.list,prev.spans,true);
            undo.hidden=true;undoState=null;info.textContent='Предыдущая раскладка восстановлена';
        });
        undo.hidden=true;
        const settings=document.querySelector('.u-home-settings details');
        const info=el('span','plus-status','');
        info.setAttribute('role','status');
        bar.append(el('strong','','Моя главная'),info,undo,edit);
        if(settings)bar.append(button('Настроить блоки',()=>{settings.open=true;settings.querySelector('summary').focus();settings.scrollIntoView({block:'start'});}));
        grid.before(bar);
        if(!grid.dataset.batch04){
            info.textContent='Обновите страницу через Ctrl + F5';
            edit.disabled=true;
            return;
        }
        const dialog=el('dialog','plus-dialog','');
        dialog.setAttribute('aria-labelledby','plus-title');
        document.body.append(dialog);
        const definitions=[
          ['plan','Мой план','Перейти к доске','tasks.php?view=plan','M4 5h16v14H4z M9 5v14 M15 5v14 M6 9h1 M11 12h2 M17 8h1'],
          ['inbox','Сообщения','Открыть диалоги','messages.php','M3 4h18v13H9l-5 4V4 M7 9h10 M7 12h6'],
          ['study','Обучение','Мой учебный путь','home.php?view=learning','M2 5q6-2 10 1 4-3 10-1v14q-6-2-10 1-4-3-10-1Z M12 6v14'],
          ['focus','Фокус','25 минут работы',null,'M20 13a8 8 0 1 1-16 0 8 8 0 1 1 16 0 M12 13l3-4 M10 2h4'],
          ['notes','Блокнот','Перейти к заметкам','notebook.php','M5 3h14v18H5z M3 7h4 M3 12h4 M3 17h4 M10 8h6 M10 12h4'],
          ['day','Сегодня','Мой календарь','tasks.php?view=calendar','M3 5h18v16H3z M3 10h18 M8 3v4 M16 3v4 M8 15h3'],
          ['checks','Чек-листы','Проверить пункты','view=checklists','M4 4h16v16H4z M7 12l3 3 7-7'],
          ['news','Лента','Новости компании','feed.php','M3 4h15v16H3z M18 8h3v11l-2 1 M7 8h7 M7 12h7 M7 16h4'],
          ['library','Библиотека','Найти материалы','library.php','M4 4v16 M8 4v16 M12 4v16 M16 5l5 14'],
          ['bell','Уведомления','Центр событий','notifications.php','M4 18h16l-2-4V9a6 6 0 0 0-12 0v5z M10 21h4'],
          ['team','Моя команда','Перейти к команде','team.php','M15 8a3 3 0 1 1-6 0 3 3 0 1 1 6 0 M6 20v-1a6 5 0 0 1 12 0v1 M18 6q5 3 0 6 M6 6q-5 3 0 6'],
          ['chat','Чаты задач','Рабочие обсуждения','taskchats=1','M4 4h16v13H9l-5 4Z M8 10l3 3 5-6']
        ];
        const cards=new Map(), counters=[];
        let remaining=1500,end=0;
        for(const [id,title,sub,part,path] of definitions){
            const origin=part&&document.querySelector('.u-app a[href*="'+part+'"]:not(.lab-calendar a)');
            if(part&&(!origin||origin.origin!==location.origin))continue;
            const card=el('section','u-home-widget plus-extra','');
            card.dataset.extra=id;card.dataset.homeLabel=title;card.dataset.span='4';
            const grip=button('⠿',()=>{},'u-home-grip');grip.draggable=true;grip.setAttribute('aria-label','Переместить '+title);
            const content=el(part?'a':'div','plus-body','');
            if(origin)content.href=origin.href;
            const icon=el('span','plus-symbol','');
            icon.innerHTML='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'+path+'"/></svg>';
            const detail=el('span','plus-sub',id==='day'?date.format(now):sub);
            content.append(icon,el('strong','',title),detail);
            if(part) content.append(el('span','plus-arrow','↗'));
            if(['bell','inbox'].includes(id)){
                const badge=origin.querySelector('[data-attention-badge]');
                if(badge)counters.push([badge,detail,sub]);
            }
            if(!part){
                const start=button('Старт',()=>{
                    if(end){remaining=Math.max(0,Math.ceil((end-Date.now())/1000));end=0;}
                    else {if(!remaining)remaining=1500;end=Date.now()+remaining*1000;}
                    tick();
                });
                function tick(){
                    if(end)remaining=Math.max(0,Math.ceil((end-Date.now())/1000));
                    if(!remaining)end=0;
                    start.textContent=end?'Пауза':remaining===1500?'Старт':remaining?'Продолжить':'Ещё раз';
                    detail.textContent=remaining?String(Math.floor(remaining/60)).padStart(2,'0')+':'+String(remaining%60).padStart(2,'0'):'Готово';
                    card.style.setProperty('--elapsed',((1500-remaining)*.24)+'deg');
                }
                const row=el('div','plus-timer','');
                row.append(start,button('Сбросить',()=>{remaining=1500;end=0;tick();}));
                content.append(row);tick();timer=setInterval(()=>{if(end)tick();},500);
            }
            card.append(grip,content);cards.set(id,card);
        }
        const counts=new MutationObserver(refresh);
        function refresh(){for(const [badge,detail,sub] of counters)detail.textContent=!badge.hidden&&badge.textContent.trim()!=='0'?'Новых · '+badge.textContent.trim():sub;}
        counters.forEach(([b])=>counts.observe(b,{childList:true,attributes:true,subtree:true,characterData:true}));refresh();
        const half=native().find(n=>!n.hidden)?.dataset.span==='6';
        let added=[...cards.keys()].slice(0,half?4:3).map((id,i)=>({id,pos:i+1,span:half&&i===0?6:4}));
        try{
            const value=actor&&JSON.parse(localStorage.getItem(storage));
            if(Array.isArray(value))added=value.filter(v=>v&&cards.has(v.id)&&[4,6,12].includes(v.span)&&Number.isInteger(v.pos));
        }catch(_){}
        const sync=()=>{
            const nodes=native();
            for(const item of added){
                const n=cards.get(item.id);n.dataset.span=String(item.span);nodes.splice(item.pos,0,n);
            }
            for(let i=nodes.length-1;i>=0;i--)if(nodes[i].dataset.extra)grid.insertBefore(nodes[i],nodes[i+1]||null);
        };
        sync();
        document.querySelector('[data-home-reset]')?.addEventListener('click',()=>{
            undo.hidden=true;undoState=null;added=[];cards.forEach(c=>c.remove());
            try{if(actor)localStorage.setItem(storage,'[]');}catch(_){}
        },{signal});
        document.querySelector('[data-home-controls]')?.addEventListener('change',()=>{undoState=null;undo.hidden=true;},{signal});
        const observer=new MutationObserver(records=>{
            if(records.some(r=>Array.from(r.addedNodes).some(n=>n.dataset?.homeBlock)))sync();
        });
        observer.observe(grid,{childList:true});
        signal.addEventListener('abort',()=>{observer.disconnect();counts.disconnect();});
        function commit(list,spans={},restoring=false){
            const previous=all();
            const old={list:previous,spans:Object.fromEntries(previous.map(n=>[keyOf(n),Number(n.dataset.span)]))};
            const detail={ids:list.map(n=>n.dataset.homeBlock).filter(Boolean),spans};
            grid.dispatchEvent(new CustomEvent('ustar:reflow',{detail}));
            if(!detail.accepted){info.textContent='Не удалось сохранить. Обновите страницу.';return;}
            if(!restoring){undoState=old;undo.hidden=false;info.textContent='';}
            added=[];
            for(const card of cards.values())if(!list.includes(card))card.remove();
            list.forEach((n,pos)=>{if(n.dataset.extra)added.push({id:n.dataset.extra,pos,span:spans[keyOf(n)]||Number(n.dataset.span)});});
            sync();
            try{if(actor)localStorage.setItem(storage,JSON.stringify(added));}catch(_){info.textContent='Виджеты доступны до перезагрузки';}
        }
        const keyOf=n=>n.dataset.homeBlock||'extra-'+n.dataset.extra;
        function group(anchor,others,size){
            const list=all().filter(n=>!others.includes(n));
            list.splice(list.indexOf(anchor)+1,0,...others);
            const spans=Object.fromEntries([anchor,...others].map(n=>[keyOf(n),size]));
            // Close incomplete rows before the chosen group so its cards cannot straddle two rows.
            let line=[],used=0;
            const closeRow=()=>{
                for(const n of line)spans[keyOf(n)]=12/line.length;
                line=[];used=0;
            };
            for(const n of list){
                if(n.hidden)continue;
                const width=spans[keyOf(n)]||Number(n.dataset.span);
                if(n===anchor||used+width>12)closeRow();
                line.push(n);used+=width;
                if(used===12){line=[];used=0;}
            }
            closeRow();
            commit(list,spans);
        }
        function open(card){
            dialog.replaceChildren();
            const top=el('div','plus-dialog-head','');
            const title=el('h2','',card?label(card):'Настроить главную');title.id='plus-title';
            top.append(title,button('Готово',()=>dialog.close()));
            dialog.append(top);
            if(card){
                const tools=el('div','plus-tools','');
                for(const [w,text] of [[4,'⅓ ширины'],[6,'½ ширины'],[12,'Весь ряд']]){
                    const b=button(text,()=>{commit(all(),{[keyOf(card)]:w});open(card);});
                    b.setAttribute('aria-pressed',String(Number(card.dataset.span)===w));tools.append(b);
                }
                dialog.append(tools,el('h3','','Поставить рядом'));
                const picker=el('select','plus-picker','');
                picker.setAttribute('aria-label','Соседняя карточка');
                const others=all().filter(n=>n!==card&&!n.hidden);
                others.forEach((n,i)=>picker.add(new Option(label(n),i)));
                if(others.length){
                    dialog.append(picker,button('Две в ряд',()=>{group(card,[others[picker.value]],6);dialog.close();}));
                    if(others.length>1){
                        const third=el('select','plus-picker','');
                        third.setAttribute('aria-label','Третья карточка');
                        function populate(){
                            third.replaceChildren();
                            others.forEach((n,i)=>{if(String(i)!==picker.value)third.add(new Option(label(n),i));});
                        }
                        picker.onchange=populate;populate();
                        dialog.append(el('h3','','Третья карточка'),third,button('Три в ряд',()=>{
                            group(card,[others[picker.value],others[third.value]],4);dialog.close();
                        }));
                    }
                }
                dialog.append(button('Все виджеты',()=>open()));
            }else{
                dialog.append(el('p','','Размер и порядок штатных блоков сохраняются в Академии. Дополнительные виджеты — в этом браузере.'));
                const tools=el('div','plus-tools','');
                for(const [count,text] of [[2,'Две в ряд'],[3,'Три в ряд']])tools.append(button(text,()=>{
                    const visible=all().filter(n=>!n.hidden);
                    const spans=Object.fromEntries(visible.map(n=>[keyOf(n),12/count]));
                    if(visible.length%count===1)spans[keyOf(visible.at(-1))]=12;
                    if(visible.length%count===2)visible.slice(-2).forEach(n=>spans[keyOf(n)]=6);
                    commit(all(),spans);dialog.close();
                }));
                dialog.append(tools,el('h3','','На главной'));
                const visible=all().filter(n=>!n.hidden);
                const tray=el('div','plus-tools','');
                for(const n of cards.values())if(!grid.contains(n))tray.append(button('＋ '+label(n),()=>{
                    const list=all();list.push(n);commit(list);open();
                    info.textContent='Добавлено · '+label(n);
                }));
                if(tray.children.length) dialog.insertBefore(tray,tools);
                if(tray.children.length)dialog.insertBefore(el('h3','','Добавить виджет'),tray);
                dialog.insertBefore(el('h3','','Разложить все карточки'),tools);
                visible.forEach((n,i)=>{
                    const row=el('div','plus-row','');
                    row.append(button(label(n),()=>open(n),'plus-name'));
                    for(const dir of [-1,1]){
                        const move=button(dir<0?'↑':'↓',()=>{
                            const list=all(),at=list.indexOf(visible[i+dir]);
                            list.splice(list.indexOf(n),1);list.splice(at,0,n);commit(list);open();
                            dialog.querySelectorAll('.plus-name')[i+dir]?.focus();
                        });
                        move.disabled=!visible[i+dir];move.setAttribute('aria-label',(dir<0?'Поднять ':'Опустить ')+label(n));row.append(move);
                    }
                    if(n.dataset.extra){
                        const remove=button('−',()=>{commit(all().filter(x=>x!==n));open();});
                        remove.setAttribute('aria-label','Убрать '+label(n));row.append(remove);
                    }
                    dialog.append(row);
                });
            }
            if(!dialog.open)dialog.showModal();
            top.querySelector('button').focus({preventScroll:true});
        }
        let source,slot;
        const clear=()=>{grid.querySelectorAll('[data-drop04]').forEach(x=>delete x.dataset.drop04);slot?.remove();slot=null;source=null;grid.querySelectorAll('.plus-over').forEach(x=>x.classList.remove('plus-over'));};
        // A swipe on the grip moves one visible card, or drops it on a distant card.
        let swipe=null, suppressUntil=0;
        const finishSwipe=()=>{
            if (!swipe) return;
            swipe.card.classList.remove('plus-moving');
            swipe=null;
            clear();
        };
        grid.addEventListener('pointerdown',e=>{
            const handle=e.target.closest('.u-home-grip');
            if(!handle || e.pointerType==='mouse' || !e.isPrimary || swipe) return;
            const card=handle.closest('.u-home-widget');
            if(!card || card.parentElement!==grid) return;
            swipe={card, id:e.pointerId, x:e.clientX, y:e.clientY};
            handle.setPointerCapture(e.pointerId);
        },{signal});
        grid.addEventListener('pointermove',e=>{
            if(swipe?.id!==e.pointerId || Math.hypot(e.clientX-swipe.x,e.clientY-swipe.y)<12) return;
            swipe.card.classList.add('plus-moving');
            const dest=document.elementFromPoint(e.clientX,e.clientY)?.closest('.u-home-widget');
            grid.querySelectorAll('.plus-over').forEach(n=>n.classList.remove('plus-over'));
            if(dest?.parentElement===grid && dest!==swipe.card) dest.classList.add('plus-over');
        },{signal});
        grid.addEventListener('pointerup',e=>{
            if(swipe?.id!==e.pointerId) return;
            const {card,x,y}=swipe;
            const dx=e.clientX-x,dy=e.clientY-y;
            const dest=document.elementFromPoint(e.clientX,e.clientY)?.closest('.u-home-widget');
            finishSwipe();
            if(Math.hypot(dx,dy)<24) return;
            suppressUntil=performance.now()+500;
            const nodes=all(), visible=nodes.filter(n=>!n.hidden);
            const direction=Math.sign(Math.abs(dy)>=Math.abs(dx)?dy:dx);
            const to=dest!==card && visible.includes(dest)?dest:visible[visible.indexOf(card)+direction];
            if(!to) return;
            const at=nodes.indexOf(to);
            nodes.splice(nodes.indexOf(card),1);
            nodes.splice(at,0,card);
            commit(nodes);
            card.scrollIntoView({block:'nearest',behavior:'instant'});
        },{signal});
        for(const name of ['pointercancel','lostpointercapture']) grid.addEventListener(name,e=>{
            if(swipe?.id===e.pointerId) finishSwipe();
        },{signal});
        grid.addEventListener('click',e=>{
            if(performance.now()<suppressUntil) { e.preventDefault();return; }
            const grip=e.target.closest('.u-home-grip');if(grip)open(grip.parentElement);
        },{signal});
        grid.addEventListener('dragstart',e=>{
            const grip=e.target.closest('.u-home-grip');if(!grip)return;
            e.stopPropagation();source=grip.parentElement;e.dataTransfer.setData('text/plain',label(source));
            e.dataTransfer.setDragImage(source,35,20);
            slot=el('div','plus-slot','Перенести в конец');grid.append(slot);
        },{capture:true,signal});
        grid.addEventListener('dragover',e=>{
            if(!source)return;
            e.preventDefault();e.stopPropagation();
            const dest=e.target.closest('.u-home-widget,.plus-slot');
            grid.querySelectorAll('.plus-over').forEach(n=>n.classList.remove('plus-over'));
            if(dest&&dest!==source){
                const r=dest.getBoundingClientRect();
                dest.classList.add('plus-over');
                dest.dataset.drop04=dest===slot?'В конец':e.clientX>r.left+r.width/2?'Рядом · ½ + ½':'Перед карточкой';
            }
        },{capture:true,signal});
        grid.addEventListener('drop',e=>{
            if(!source)return;
            e.preventDefault();e.stopPropagation();
            const dest=e.target.closest('.u-home-widget,.plus-slot');
            const list=all().filter(n=>n!==source);
            if(dest===slot){commit([...list,source]);}
            else if(dest && dest!==source){
                const r=dest.getBoundingClientRect();
                const after=e.clientX>r.left+r.width/2;
                list.splice(list.indexOf(dest)+Number(after),0,source);
                if(after)group(dest,[source],6);else commit(list);
            }else if(!dest){
                const anchor=list.find(n=>{const r=n.getBoundingClientRect();return r.height&&r.top<=e.clientY&&r.bottom>=e.clientY&&r.right<e.clientX;});
                if(anchor)group(anchor,[source],6);
            }
            clear();
        },{capture:true,signal});
        window.addEventListener('dragend',clear,{signal});
    }
    function disable() {
        teardown();
        const heading = document.querySelector('.u-home-hero__welcome h1');
        if (heading?.dataset.original04) {
            heading.textContent = heading.dataset.original04;
            delete heading.dataset.original04;
        }
        const wrap = document.querySelector('.lab-meetings');
        if (wrap) wrap.replaceWith(...wrap.childNodes);
        document.querySelectorAll('.lab-calendar,.lab-date,.lab-feature,.lab-links').forEach(node=>node.remove());
        root.removeAttribute('data-ustar-design');
    }
    function enable() {
        setTimeout(dashboard,0);
        root.dataset.ustarDesign = '04';
        const h = document.querySelector('.u-home-hero__welcome h1');
        const greeting='Добро пожаловать,';
        if (h && h.textContent.startsWith(greeting)) {
            const name=h.textContent.slice(greeting.length).trim();
            if (name) {
                h.dataset.original04=h.textContent;
                h.replaceChildren(greeting,el('em','',name+'!'));
            }
            h.before(el('div','lab-date',date.format(now)));
        }
        const events = document.querySelector('#home-meetings');
        const link = events?.querySelector('a[href*="view=calendar"]');
        if (link && !isNaN(moscow)) {
            const wrap=el('div','lab-meetings','');
            for (const child of [...events.children]) if (!child.matches('.u-home-grip')) wrap.append(child);
            events.append(wrap,calendar(link));
        }
        const meeting=document.querySelector('.uw-overview-grid .uw-agenda a.uw-event-meeting');
        const tabs=document.querySelector('.uw-tabs');
        if (meeting && tabs && !document.querySelector('.uw-recipient-fields')) {
            const card=el('a','lab-feature','');
            card.href=meeting.href;
            card.append(el('span','','Встреча в выбранном периоде'),el('strong','',meeting.textContent.trim()),el('b','','Открыть →'));
            tabs.after(card);
        }
        const agenda = document.querySelector('.uw-overview-grid .uw-agenda');
        if (agenda && tabs) {
            const nav=el('nav','lab-links','');
            nav.setAttribute('aria-label','Быстрый доступ');
            nav.append(el('h3','','Быстрый доступ'));
            for (const original of [tabs.querySelector('a[href*="view=plan"]'),
                tabs.querySelector('a[href*="view=projects"]'),document.querySelector('.uw-heading a[href*="/notebook.php"]')]) {
                if (!original) continue;
                const a=el('a','',original.textContent.trim());
                a.href=original.href;
                nav.append(a);
            }
            if (nav.childElementCount>1) agenda.append(nav);
        }
    }
    // Same articles, forms, revision queue and attachments in either view.
    function notebook04(book){
        const cards=[...book.querySelectorAll('.un-card')];
        const area=book.querySelector('.un-viewport');
        const toolbar=book.querySelector('.un-toolbar');
        if(!area || !toolbar) return;
        const phone=matchMedia('(max-width:740px), (max-height:500px) and (pointer:coarse)');
        let manual=false;
        const bar=el('div','notes04','');
        const board=button('Доска',()=>choose(false),'note-mode04');
        const list=button('Список',()=>choose(true),'note-mode04');
        const locate=el('select','locate04','');
        locate.setAttribute('aria-label','Перейти к заметке на странице');
        locate.add(new Option('К заметке…',''));
        const hint=el('span','note-hint04','');
        hint.role='status';
        bar.append(board,list,locate,hint);
        const focus=button('Развернуть',()=>{
            const wide=book.classList.toggle('focus04');
            focus.textContent=wide?'Свернуть':'Развернуть';
            focus.setAttribute('aria-pressed',String(wide));
            if(wide) book.scrollIntoView({block:'start'});
        },'note-mode04 focus-btn04');
        bar.append(focus);
        toolbar.before(bar);
        book.addEventListener('keydown',e=>{
            if(e.key==='Escape' && enabled && !e.defaultPrevented && book.classList.contains('focus04') &&
               !e.target.closest('[data-menu],input,textarea,select')){
                focus.click();focus.focus();
            }
        });
        let offset=[0,0];
        function view(asList){
            if(!book.classList.contains('list04')) offset=[area.scrollLeft,area.scrollTop];
            book.classList.toggle('list04',asList);
            board.setAttribute('aria-pressed',String(!asList));
            list.setAttribute('aria-pressed',String(asList));
            if(!asList) area.scrollTo(...offset);
        }
        function choose(asList){manual=true;view(asList)}
        phone.addEventListener('change',()=>{if(!manual)view(phone.matches)});
        cards.forEach((card,i)=>{
            const title=card.querySelector('.un-handle').firstChild.textContent.trim();
            locate.add(new Option(title,String(i)));
            const heading=el('h2','note-title04',title);
            card.querySelector('.un-handle').after(heading);
            const menu=card.querySelector('[data-menu]');
            const toggle=card.querySelector('[data-menu-toggle]');
            toggle.addEventListener('click',()=>requestAnimationFrame(()=>{
                if(!enabled || menu.hidden) return;
                if(book.classList.contains('list04')) menu.scrollIntoView({block:'nearest'});
                else if(menu.getBoundingClientRect().right>area.getBoundingClientRect().right ||
                    menu.getBoundingClientRect().left<area.getBoundingClientRect().left) card.scrollIntoView({block:'nearest',inline:'center'});
            }));
            card.addEventListener('keydown',e=>{
                if(enabled && e.key==='Escape' && !menu.hidden && !e.defaultPrevented){
                    e.preventDefault();toggle.click();toggle.focus();
                }
            });
            const text=card.querySelector('.un-text');
            if(navigator.clipboard && text.textContent.trim()){
                menu.prepend(button('Копировать текст',async()=>{
                    try{await navigator.clipboard.writeText(text.innerText);hint.textContent='Текст скопирован';}
                    catch{hint.textContent='Копирование запрещено браузером';}
                },'uw-btn copy04'));
            }
        });
        if(!cards.length){bar.remove();}
        locate.addEventListener('change',()=>{
            if(!locate.value) return;
            const card=cards[Number(locate.value)];
            locate.value='';
            card.querySelector('[data-menu-toggle]').focus({preventScroll:true});
            card.scrollIntoView({block:'center',inline:'center',behavior:'instant'});
        });
        book.querySelectorAll('textarea[name=description]').forEach(field=>{
            const tools=el('div','writing04','');
            for(const [label,prefix] of [['Список','• '],['Пункт','☐ '],['Готово','☑ ']]){
                tools.append(button(label,()=>{
                    const start=field.value.slice(0,field.selectionStart).lastIndexOf('\n')+1;
                    const marker=field.value.slice(start).match(/^[•☐☑] /);
                    const end=Math.max(field.selectionEnd,start+(marker?2:0));
                    const value=field.value.slice(start,end).replace(/^(?:[•☐☑] )?/gm,prefix);
                    field.setRangeText(value,start,end,'end');
                    field.dispatchEvent(new Event('input',{bubbles:true}));
                    field.focus();
                    if(phone.matches) field.scrollIntoView({block:'center',behavior:'instant'});
                },'uw-btn'));
            }
            field.closest('label').after(tools);
        });
        view(phone.matches);
    }
    document.addEventListener('DOMContentLoaded',()=>{
        const work=document.querySelector('.u-workspace');
        if(work){
            if(work.matches('[data-notebook]')) notebook04(work);
            work.querySelectorAll('.uw-hour-line').forEach(line=>{
                const time=line.querySelector('time')?.textContent;
                if(time) line.querySelectorAll('.uw-chip').forEach(link=>{
                    link.setAttribute('aria-label',link.textContent+' на '+time);
                });
            });
            work.querySelectorAll('.uw-hour-event .uw-event').forEach(item=>{
                if(!item.title) item.title=item.textContent.trim();
            });
            // Server positions are CSS pixels. Only enlarge a target inside free space in its lane.
            const next=new Map();
            for(const box of [...work.querySelectorAll('.uw-hour-event')].reverse()){
                const lane=box.style.getPropertyValue('--uw-event-left');
                const top=parseFloat(box.style.getPropertyValue('--uw-hour-y'));
                const end=next.get(lane)??parseFloat(box.closest('.uw-hours').style.getPropertyValue('--uw-hours-height'));
                if(end-top>=46) box.classList.add('room04');
                next.set(lane,top);
            }
            work.querySelector('.uw-hours')?.classList.toggle('lanes04',next.size>1);
            const board=work.querySelector('[data-task-board]');
            if(board){
                const jump=el('select','jump04');
                jump.setAttribute('aria-label','Перейти к колонке задач');
                jump.add(new Option('К колонке…',''));
                const columns=[...board.querySelectorAll('[data-board-column]')];
                columns.forEach((column,i)=>{
                    const count=column.querySelector('.uw-badge')?.textContent;
                    jump.add(new Option(column.getAttribute('aria-label')+(count?' · '+count:''),String(i)));
                });
                jump.addEventListener('change',()=>{
                    if(!jump.value) return;
                    const dest=columns[Number(jump.value)];
                    dest.tabIndex=-1;
                    dest.focus({preventScroll:true});
                    dest.scrollIntoView({block:'nearest',inline:'start',behavior:'instant'});
                    jump.value='';
                });
                if(columns.length) work.querySelector('.uw-board-filters')?.before(jump);
                const form=work.querySelector('.uw-board-filters form');
                if(form && (form.elements.labelcolor?.value || form.elements.colorsort?.value==='1')){
                    form.append(button('Сбросить фильтры',()=>{
                        const clean=new URL(location.href);
                        for(const key of ['labelcolor','colorsort','q','pageno','boardstatus']) clean.searchParams.delete(key);
                        location.assign(clean.href);
                    },'uw-btn reset04'));
                }
            }
            const menu='.uw-section-menu, .uw-day-tools';
            document.addEventListener('click',event=>{
                if(!root.hasAttribute('data-ustar-design')) return;
                work.querySelectorAll(menu).forEach(item=>{
                    if(item.open && !item.contains(event.target)) item.open=false;
                });
            });
            work.addEventListener('keydown',event=>{
                const item=event.target.closest(menu);
                if(enabled && event.key==='Escape' && item?.open && !event.defaultPrevented){
                    event.preventDefault();
                    item.open=false;
                    item.querySelector('summary').focus();
                }
            });
        }
        if (enabled) enable();
        const panel = document.querySelector('#u-preset-panel');
        if (!panel) return;
        const toggle = panel.querySelector('[data-classic]');
        if (!toggle) return;
        function choose() {}
        const wine=button('Бордо 04',()=>{
            root.setAttribute('data-wine','');
            choose(true);
            try {localStorage.setItem('ustar-harmony-wine','1');}catch(_){}
            paint();
        },'plus-wine');
        toggle.after(wine);
        const menu=document.querySelector('#u-mobile-menu');
        const trigger=document.querySelector('#u-preset-trigger');
        if(menu&&trigger)menu.querySelector('nav:last-of-type')?.prepend(button('Оформление',()=>{
            menu.close();
            setTimeout(()=>trigger.click(),50);
        },'plus-mobile-style'));
        const palette=panel.querySelectorAll('[data-u-preset]');
        function paint(){
            const active=enabled&&root.hasAttribute('data-wine');
            wine.setAttribute('aria-pressed',String(active));
            palette.forEach(b=>b.setAttribute('aria-pressed',String(!active&&b.dataset.uPreset===root.dataset.ustarPreset)));
        }
        new MutationObserver(paint).observe(panel,{attributes:true,attributeFilter:['hidden']});
        new MutationObserver(paint).observe(root,{attributes:true,attributeFilter:['data-ustar-design','data-ustar-preset']});
        panel.addEventListener('click',event=>{
            if(event.target.closest('[data-u-preset]')){
                root.removeAttribute('data-wine');
                try{localStorage.removeItem('ustar-harmony-wine');}catch(_){}
                paint();
            }
        });
        paint();
    });
})();
