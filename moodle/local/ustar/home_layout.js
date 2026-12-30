(function(){
    'use strict';
function planner85(root,meeting){
 const box=document.createElement('section')
 box.id='home-planner';box.className='u-home-widget';box.dataset.homeBlock='planner';box.dataset.homeLabel='Календарь'
 const css=document.createElement('style')
 css.textContent='@media(min-width:1111px){[data-home-layout]>.u-home-widget[data-span="8"]:not([hidden]){grid-column:span 8!important}}@media(min-width:741px) and (max-width:1110px){[data-home-layout]>.u-home-widget[data-span="8"]:not([hidden]){grid-column:span 6!important}}@media(max-width:740px){[data-home-layout]>.u-home-widget[data-span]:not([hidden]){grid-column:1/-1!important}}#home-planner:not([hidden]){display:block;position:relative;min-width:0;padding:0!important;border-radius:var(--u-r-lg,18px);background:var(--u-surface,#fff);color:var(--u-text-primary,inherit);overflow:visible}'
 document.head.append(css)
 const panel=document.createElement('div'),sh=panel.attachShadow({mode:'open'})
 box.append(panel);meeting.after(box)
 sh.innerHTML=`<style>
 *{box-sizing:border-box}main{--a:var(--u-accent,#535899);--p:color-mix(in srgb,var(--a) 10%,transparent);--l:color-mix(in srgb,currentColor 12%,transparent);padding:16px;font-size:13px;line-height:1.35;container-type:inline-size}
 main[data-tone=iris]{--a:#7554be}main[data-tone=leaf]{--a:#167665}main[data-tone=sun]{--a:#aa4b22}
 button,select,input{font:inherit;color:inherit;background:transparent;border:0;border-radius:9px;min-width:0;padding:6px;cursor:pointer}button:hover,a:hover{background:var(--p)}button:focus-visible,a:focus-visible{outline:2px solid var(--a)}
 .row,header,footer,.slot{display:flex;align-items:center;gap:6px}header{margin-right:26px}header b{font-size:16px;flex:1}header b:first-letter{text-transform:uppercase}header button{font-size:22px;width:30px;padding:0}header .today{width:auto;font-size:12px}
 .grid{margin:8px 0;display:grid;grid-template-columns:repeat(7,minmax(0,1fr));text-align:center;gap:2px}.grid span,small{font-size:11px;opacity:.76}.grid button{position:relative;padding:5px 0 9px;line-height:18px;font-weight:550}
 [aria-current]{box-shadow:inset 0 0 0 1px var(--a)}[aria-pressed=true],.primary{color:white;background:var(--a)!important}
 i{display:inline-block;width:5px;height:5px;background:var(--a);border-radius:50%}i.note{background:#e69027}.dots{display:flex;gap:2px;position:absolute;bottom:3px;left:0;right:0;justify-content:center}[aria-pressed=true] i:first-child:not(.note){background:white}
 .legend{display:flex;gap:5px;align-items:center;font-size:11px}.legend select{margin-left:auto;max-width:38%}select,input{border:1px solid var(--l);padding:6px}option{color:#222;background:white}
 .room{border-top:1px solid var(--l);padding-top:10px;margin-top:8px}.room b{flex:1}.room select{max-width:57%;font-weight:600}
 .chart{max-height:168px;overflow:auto;margin:8px 0}.slot{font-size:12px;margin:6px 0;font-variant-numeric:tabular-nums}.slot>div{flex:1;background:repeating-linear-gradient(90deg,var(--l) 0 1px,transparent 1px 25%);padding:2px 0}.bar{height:12px;border-radius:0 6px 6px 0;background:linear-gradient(90deg,var(--a),color-mix(in srgb,var(--a),white 30%))}.axis{display:flex;justify-content:space-between;margin:0 53px 0 42px;font-size:10px;opacity:.8}.free{padding:10px;background:var(--p);border-radius:9px}
 footer{justify-content:space-between;flex-wrap:wrap;margin-top:10px}a{color:inherit;text-underline-offset:3px}footer button{padding:8px;font-weight:600;background:var(--p)}.notes div{display:flex;align-items:center;gap:5px;overflow-wrap:anywhere;padding:4px 0}.notes button{margin-left:auto;font-size:18px}form{margin-top:10px}input[name=title]{width:100%;margin-bottom:6px}form input{cursor:text}form button{margin-left:auto}input[type=time]{width:105px}output{display:block;font-size:12px;margin-top:5px}[hidden]{display:none!important}
 @container(max-width:275px){main header{flex-wrap:wrap}header b{font-size:14px}.today{display:none}.row,.legend{flex-wrap:wrap}.room select{max-width:100%}.legend select{max-width:100%}.grid button{font-size:12px}}
 </style><main><header><b></b><button class="today">Сегодня</button><button class="prev" aria-label="Предыдущий месяц">‹</button><button class="next" aria-label="Следующий месяц">›</button></header>
 <div class="grid"></div><div class="legend"><i></i>Встречи <i class="note"></i>Напоминания<select aria-label="Цвет календаря" class="tone"><option value="auto">По теме</option><option value="iris">Ирис</option><option value="leaf">Шалфей</option><option value="sun">Терракота</option></select></div>
 <div class="room row"><b></b><select aria-label="Переговорная"></select></div><small>Занятость · МСК</small><div class="chart"></div><div class="notes"></div>
 <footer><a>Открыть день</a><button>＋ Напоминание</button></footer>
 <form hidden><input name="title" placeholder="О чём напомнить?" aria-label="Текст напоминания" required maxlength="100"><div class="row"><input type="time" aria-label="Время по Москве" name="clock" value="09:00" required><select name="icon" aria-label="Значок"><option value="0">🔔</option><option value="1">⭐</option><option value="2">🎂</option><option value="3">📌</option><option value="4">☕</option></select><button class="primary">Добавить</button></div></form><output role="status"></output></main>`
 const $=s=>sh.querySelector(s),node=(tag,t,cl='')=>{let n=document.createElement(tag);n.className=cl;n.textContent=t;return n}
 const today=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Moscow'}).format(new Date())
 let date=today(),info={},busy=false,room=''
 const time=t=>String(Math.floor(t/60)).padStart(2,'0')+':'+String(t%60).padStart(2,'0')
 function chart(){
   const c=$('.chart');c.replaceChildren()
   const r=info.rooms?.find(x=>String(x.id)===room)
   if(!r)return c.append(node('div','Нет доступных переговорных','free'))
   if(!r.slots.length)return c.append(node('div','Бронирований нет','free'))
   const max=Math.max(60,Math.ceil(Math.max(...r.slots.map(([a,b])=>b-a))/60)*60)
   for(const [a,b] of r.slots.sort((x,y)=>x[0]-y[0])){
    const line=node('div',time(a),'slot'),track=node('div',''),bar=node('div','','bar')
    bar.style.width=100*(b-a)/max+'%';track.append(bar)
    line.title=time(a)+' – '+time(b);line.setAttribute('aria-label',line.title+' · '+(b-a)+' минут')
    line.append(track,node('small',(b-a)+' мин'));c.append(line)
   }
   const axis=node('div','','axis');for(let i=0;i<5;i++)axis.append(node('span',i*max/4));c.append(axis)
 }
 function draw(){
  const d=new Date(date+'T12:00:00Z'),fmt=o=>d.toLocaleDateString('ru-RU',{...o,timeZone:'UTC'})
  $('header b').textContent=fmt({month:'long'})+' '+d.getUTCFullYear()
  $('.room b').textContent=fmt({day:'numeric',month:'long'})
  const url=new URL(meeting.querySelector('a[href*="view=calendar"]')?.href||'/local/ustar/tasks.php?view=calendar',location.origin)
  url.searchParams.set('focusdate',date);url.searchParams.set('calview','day');$('a').href=url.href
  const g=$('.grid');g.replaceChildren()
  for(const x of 'Пн Вт Ср Чт Пт Сб Вс'.split(' '))g.append(node('span',x))
  const notes=info.notes||[],now=today()
  d.setUTCDate(1)
  while(d.toISOString().slice(0,7)===date.slice(0,7)){
   const iso=d.toISOString().slice(0,10),b=node('button',d.getUTCDate()),count=info.marks?.[iso]||0,ns=notes.filter(x=>x.date===iso),dots=node('div','','dots')
   if(d.getUTCDate()===1)b.style.gridColumnStart=(d.getUTCDay()+6)%7+1
   b.dataset.date=iso;b.setAttribute('aria-pressed',String(iso===date))
   if(iso===now)b.setAttribute('aria-current','date')
   b.title=fmt({dateStyle:'long'})+' · Встречи: '+count+' · Напоминания: '+ns.length
   b.setAttribute('aria-label',b.title)
   for(let j=0;j<Math.min(3,count);j++)dots.append(node('i',''))
   if(ns.length)dots.append(node('i','','note'))
   b.append(dots);g.append(b);b.onclick=()=>load(iso);d.setUTCDate(d.getUTCDate()+1)
  }
  $('.tone').value=$('main').dataset.tone=info.theme||'auto'
  const sel=$('.room select');sel.replaceChildren()
  for(const r of info.rooms||[])sel.add(new Option(r.name,r.id))
  if([...sel.options].some(o=>o.value===room))sel.value=room
  sel.hidden=!sel.options.length;room=sel.value;chart()
  $('.notes').replaceChildren()
  for(const n of notes.filter(n=>n.date===date).sort((a,b)=>a.clock.localeCompare(b.clock))){
    let line=node('div',['🔔','⭐','🎂','📌','☕'][n.icon]+' '+n.clock+' · '+n.title),del=node('button','×')
    del.setAttribute('aria-label','Удалить напоминание '+n.title);del.onclick=()=>{if(confirm('Удалить напоминание?'))load(date,'remove',{id:n.id})}
    line.append(del);$('.notes').append(line)
  }
 }
 async function load(next,op='read',extra={}){
  if(busy)return
  busy=true;$('output').textContent='Обновляем…';$('main').setAttribute('aria-busy','true')
  const ctrl=new AbortController(),timer=setTimeout(()=>ctrl.abort(),12000)
  try{
   const res=await fetch('/local/ustar/h85planner.php',{method:'POST',credentials:'same-origin',cache:'no-store',signal:ctrl.signal,body:new URLSearchParams({sesskey:root.dataset.sesskey,date:next,op,...extra})})
   const data=await res.json()
   if(!res.ok||!Array.isArray(data.rooms))throw Error(data.error||'Обновите страницу')
   date=next;info=data;draw()
   if(op==='add'){$('form').reset();$('form').hidden=true}
   $('output').textContent=op==='add'?'Сохранено в Академии':''
  }catch(e){$('output').textContent=e.name==='Error'?e.message:'Данные недоступны. Повторите выбор даты.';$('.tone').value=info.theme||'auto'}
  finally{clearTimeout(timer);busy=false;$('main').removeAttribute('aria-busy')}
 }
 $('.room select').onchange=e=>{room=e.target.value;chart()}
 $('.tone').onchange=e=>load(date,'style',{theme:e.target.value})
 $('.today').onclick=()=>load(today())
 for(const n of [-1,1])$(n<0?'.prev':'.next').onclick=()=>{const d=new Date(date+'T12:00:00Z');d.setUTCMonth(d.getUTCMonth()+n,1);load(d.toISOString().slice(0,10))}
 $('footer button').onclick=()=>{$('form').hidden=!$('form').hidden;if(!$('form').hidden)$('input').focus()}
 $('form').onsubmit=e=>{e.preventDefault();load(date,'add',Object.fromEntries(new FormData(e.target)))}
 draw();load(date)
 document.addEventListener('visibilitychange',()=>{if(!document.hidden&&!box.hidden)load(date)})
}

    function init(){
        var root=document.querySelector('[data-home-layout]');if(!root||root.dataset.initialized==='1')return;root.dataset.initialized='1';
        var data=JSON.parse(root.dataset.settings||'{}'),revision=data.revision||0,settings=data.items||{};
        const meeting=root.querySelector('#home-meetings');
        if(settings.planner && meeting)planner85(root,meeting);
        var blocks=Array.from(root.children).filter(function(el){return el.dataset.homeBlock;});
        var controls=document.querySelector('[data-home-controls]'),status=document.querySelector('[data-home-status]'),queue=Promise.resolve(),failed=false,pending=0,dragging=null;
        function defaults(id,index){return {order:index,span:['tasks','projects','checklists','notes','planner'].includes(id)?4:id==='meetings'?8:12,visible:!['team','competition','achievements'].includes(id),style:'plain'};}
        blocks.forEach(function(b,i){settings[b.dataset.homeBlock]=Object.assign(defaults(b.dataset.homeBlock,i),settings[b.dataset.homeBlock]||{});});
        function order(){return blocks.slice().sort(function(a,b){return settings[a.dataset.homeBlock].order-settings[b.dataset.homeBlock].order;});}
        function apply(){order().forEach(function(b){var s=settings[b.dataset.homeBlock];b.hidden=!s.visible;b.dataset.span=String(s.span);b.dataset.style=s.style;root.append(b);});}
        function save(){if(failed)return;pending++;status.textContent='Сохраняем…';var snapshot=JSON.stringify(settings);
            queue=queue.then(async function(){if(failed){pending--;return;}try{var response=await fetch(root.dataset.url,{method:'POST',credentials:'same-origin',headers:{Accept:'application/json'},body:new URLSearchParams({layout:snapshot,revision:String(revision),sesskey:root.dataset.sesskey})});var result=await response.json();if(!response.ok||!result.ok)throw new Error(result.error||'Не удалось сохранить настройки.');revision=result.revision;pending--;status.textContent=pending?'Сохраняем…':'Ваш вид главной сохранён';}catch(e){failed=true;pending--;status.textContent=e.message+' Обновите страницу.';controls.querySelectorAll('input,select,button').forEach(function(el){el.disabled=true;});}});
        }
        apply();if(root.dataset.editable!=='1'&&root.dataset.editable!=='true')return;
        // Harmony may reorder only the complete set of native blocks visible to this account.
        if (Number.isSafeInteger(data.actor) && data.actor > 0) root.dataset.actor = String(data.actor);
        root.addEventListener('ustar:reflow', function(event) {
            if (failed || document.documentElement.dataset.ustarDesign !== '04' || !event.detail) return;
            const {ids, spans} = event.detail;
            if (!Array.isArray(ids) || !spans || typeof spans !== 'object' ||
                    ids.length !== blocks.length || new Set(ids).size !== ids.length ||
                    blocks.some(b => !ids.includes(b.dataset.homeBlock)) ||
                    ids.some(id => spans[id] !== undefined && ![4,6,8,12].includes(spans[id]))) return;
            let changed = false;
            ids.forEach((id, i) => {
                const item = settings[id];
                if (item.order !== i) { item.order = i; changed = true; }
                if (spans[id] !== undefined && item.span !== spans[id]) {
                    item.span = spans[id];
                    changed = true;
                }
            });
            event.detail.accepted = true;
            if (changed) { apply(); render(); save(); }
        });
        root.dataset.batch04 = '1';
        function move(id,delta){if(failed)return;var list=order(),index=list.findIndex(function(b){return b.dataset.homeBlock===id;}),target=index+delta;if(target<0||target>=list.length)return;var b=list.splice(index,1)[0];list.splice(target,0,b);list.forEach(function(el,i){settings[el.dataset.homeBlock].order=i;});apply();render();save();}
        function field(label,element){var l=document.createElement('label');l.textContent=label;l.append(element);return l;}
        function render(){controls.replaceChildren();order().forEach(function(b){var id=b.dataset.homeBlock,s=settings[id],row=document.createElement('div');row.className='u-home-control';
            var visible=document.createElement('input');visible.type='checkbox';visible.checked=s.visible;visible.addEventListener('change',function(){s.visible=visible.checked;apply();save();});row.append(field(b.dataset.homeLabel,visible));
            var span=document.createElement('select');[[4,'Треть ширины'],[6,'Половина'],[8,'Две трети'],[12,'Вся ширина']].forEach(function(p){span.add(new Option(p[1],p[0]));});span.value=String(s.span);span.addEventListener('change',function(){s.span=Number(span.value);apply();save();});row.append(field('Размер',span));
            var style=document.createElement('select');[['plain','Обычный'],['soft','Мягкий фон'],['accent','Акцент']].forEach(function(p){style.add(new Option(p[1],p[0]));});style.value=s.style;style.addEventListener('change',function(){s.style=style.value;apply();save();});row.append(field('Оформление',style));
            [-1,1].forEach(function(delta){var button=document.createElement('button');button.type='button';button.className='uw-btn';button.textContent=delta<0?'↑':'↓';button.setAttribute('aria-label',(delta<0?'Поднять ':'Опустить ')+b.dataset.homeLabel);button.addEventListener('click',function(){move(id,delta);});row.append(button);});controls.append(row);
        });}
        blocks.forEach(function(b){var grip=document.createElement('button');grip.type='button';grip.className='u-home-grip';grip.draggable=true;grip.textContent='⠿';grip.title='Перетащите блок или используйте настройку порядка';grip.setAttribute('aria-label','Переместить '+b.dataset.homeLabel);b.prepend(grip);
            grip.addEventListener('dragstart',function(e){if(failed){e.preventDefault();return;}dragging=b;e.dataTransfer.setData('text/plain',b.dataset.homeBlock);});b.addEventListener('dragover',function(e){if(dragging){e.preventDefault();}});b.addEventListener('drop',function(e){e.preventDefault();if(!dragging||dragging===b||failed)return;var list=order().filter(function(el){return el!==dragging;}),index=list.indexOf(b);list.splice(index,0,dragging);list.forEach(function(el,i){settings[el.dataset.homeBlock].order=i;});dragging=null;apply();render();save();});grip.addEventListener('dragend',function(){dragging=null;});
        });
        document.querySelector('[data-home-reset]').addEventListener('click',function(){if(failed)return;blocks.forEach(function(b,i){settings[b.dataset.homeBlock]=defaults(b.dataset.homeBlock,i);});apply();render();save();});
        window.addEventListener('beforeunload',function(e){if(pending||failed){e.preventDefault();e.returnValue='';}});render();
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
}());
