(function () {
    'use strict';
    function gate() {
        let active;
        return {
            start(epoch) {
                if (active) { active.controller.abort(); }
                const controller = new AbortController();
                active = {controller, signal:controller.signal, epoch};
                return active;
            },
            current(token,epoch) { return token === active && !token.signal.aborted && token.epoch===epoch; },
            cancel() { if (active) { active.controller.abort(); active=null; } }
        };
    }
    function matchesOption(label,q) {
        return label.toLocaleLowerCase().includes(q.trim().toLocaleLowerCase());
    }
    function safeDestination(value,endpoint,base) {
        try {
            const url=new URL(value,base);
            return url.origin===endpoint.origin && url.pathname===endpoint.pathname ? url : null;
        } catch(e) { return null; }
    }
    function formDestination(form,endpoint,base) {
        // A submit button named action shadows the HTMLFormElement.action property.
        return safeDestination(form.getAttribute('action') || base,endpoint,base);
    }
    function draftGuard() {
        const dirty=new Set();
        return {mark(form){dirty.add(form);},clear(form){dirty.delete(form);},pending(){return dirty.size>0;}};
    }
    function renderPicker(picker) {
        const select=picker.querySelector('select'), search=picker.querySelector('[data-smart-option-search]');
        const chips=picker.querySelector('[data-smart-selected]');
        if(!select||!search||!chips)return;
        [...select.options].forEach(option=>{option.hidden=!option.selected&&!matchesOption(option.textContent,search.value);});
        chips.replaceChildren();
        [...select.selectedOptions].forEach(option=>{
            const chip=document.createElement('button');chip.type='button';chip.className='uw-chip';
            chip.textContent=option.textContent+' ×';chip.setAttribute('aria-label','Убрать '+option.textContent);
            chip.addEventListener('click',()=>{option.selected=false;select.dispatchEvent(new Event('change',{bubbles:true}));});
            chips.append(chip);
        });
    }
    // Plain board/plan intentionally retain native GET navigation and existing POST workflows.
    function initBoard() {
        const toolbar=document.querySelector('[data-smart-board-filter]');
        if(!toolbar)return;
        const guard=draftGuard(), workspace=toolbar.closest('.u-workspace')||document;
        function warn(event){if(guard.pending()){event.preventDefault();event.returnValue='';}}
        let listening=false;
        function refreshGuard(){
            if(guard.pending()&&!listening){window.addEventListener('beforeunload',warn);listening=true;}
            else if(!guard.pending()&&listening){window.removeEventListener('beforeunload',warn);listening=false;}
        }
        toolbar.querySelectorAll('.uw-smart-picker').forEach(renderPicker);
        function changed(event){
            if(!workspace.contains(event.target))return;
            const picker=event.target.closest('.uw-smart-picker');
            if(picker)renderPicker(picker);
            if(event.target.matches('[data-smart-option-search]'))return;
            const form=event.target.closest('form');
            if(form){guard.mark(form);refreshGuard();}
        }
        document.addEventListener('input',changed);
        document.addEventListener('change',changed);
        document.addEventListener('reset',event=>{
            if(workspace.contains(event.target)){guard.clear(event.target);refreshGuard();}
        });
        document.addEventListener('submit',event=>{
            if(!event.defaultPrevented&&workspace.contains(event.target)){
                guard.clear(event.target);refreshGuard();
            }
        });
        document.addEventListener('keydown',event=>{
            if(event.key!=='Escape')return;
            const pop=event.target.closest('.uw-smart-pop[open],.uw-smart-presets[open]');
            if(pop&&toolbar.contains(pop)){pop.open=false;pop.querySelector('summary').focus();event.preventDefault();}
        });
    }
    if (typeof module !== 'undefined' && module.exports) {
        module.exports={gate,matchesOption,safeDestination,formDestination,draftGuard}; return;
    }
    function init() {
        let root=document.querySelector('[data-smart-overview]');
        if (!root) { initBoard(); return; }
        if (!window.fetch || !window.AbortController || !window.DOMParser || !history.pushState) { return; }
        const requests=gate(), endpoint=new URL(location.href);
        let epoch=0, filterDirty=false, saving=false, applied=location.href;
        const dirtyPresets=new Set();
        function show(message) {
            const status=root.querySelector('[data-smart-status]');
            status.hidden=!message; status.textContent=message;
        }
        function busy(on) { if(on)root.setAttribute('aria-busy','true');else root.removeAttribute('aria-busy'); }
        function safeURL(value) {
            return safeDestination(value,endpoint,location.href);
        }
        function enhance() { root.querySelectorAll('.uw-smart-picker').forEach(renderPicker); }
        function cancelEdit() {
            epoch++;requests.cancel();busy(false);
            if(!saving)show('');
        }
        document.addEventListener('input',event=>{
            if(!root.contains(event.target))return;
            const form=event.target.closest('form');
            const local=event.target.closest('[data-smart-option-search]');
            cancelEdit();
            if(local){renderPicker(local.closest('.uw-smart-picker'));return;}
            if(form && form.matches('[data-smart-preset]'))dirtyPresets.add(form);
            else if(form && form.matches('.uw-smart-filter'))filterDirty=true;
        });
        document.addEventListener('change',event=>{
            if(!root.contains(event.target))return;
            cancelEdit();
            const picker=event.target.closest('.uw-smart-picker');if(picker)renderPicker(picker);
            const form=event.target.closest('form');
            if(form&&form.matches('[data-smart-preset]'))dirtyPresets.add(form);
            else if(form&&form.matches('.uw-smart-filter'))filterDirty=true;
        });
        document.addEventListener('reset',event=>{
            if(root.contains(event.target)&&event.target.matches('[data-smart-preset]'))dirtyPresets.delete(event.target);
        });
        async function load(target,mode='push',presetsOnly=false) {
            const url=safeURL(target);
            if(!url)return;
            if(!presetsOnly&&dirtyPresets.size){show('Сначала сохраните или отмените ввод названия фильтра.');return;}
            const request=new URL(url.href);
            request.searchParams.set('view','overview');request.searchParams.set('sf_fragment','1');
            request.searchParams.delete('taskid');request.searchParams.delete('form');
            const token=requests.start(epoch);
            busy(true);show('Обновляем задачи…');
            try {
                const response=await fetch(request.href,{credentials:'same-origin',cache:'no-store',redirect:'error',signal:token.signal});
                let data; try{data=await response.json();}catch(e){throw new Error('Сервер не вернул ожидаемый ответ. Проверьте соединение и вход.');}
                if(!requests.current(token,epoch))return;
                if(!response.ok||!data.ok||typeof data.html!=='string')throw new Error(data.error||'Не удалось обновить задачи.');
                const doc=new DOMParser().parseFromString(data.html,'text/html');
                const next=doc.querySelector('[data-smart-overview]');
                const canonical=safeURL(data.url);
                if(!next||!canonical||canonical.searchParams.get('view')!=='overview')throw new Error('Некорректный ответ.');
                if(presetsOnly){
                    const old=root.querySelector('.uw-smart-presets'), incoming=next.querySelector('.uw-smart-presets');
                    if(!old||!incoming)throw new Error('Не удалось обновить сохранённые фильтры.');
                    const opened=old.open;old.replaceWith(incoming);incoming.open=opened;dirtyPresets.clear();
                    show('Список фильтров обновлён.');return;
                }
                // Outside task details, report forms and attachments remain attached and untouched.
                const current=new URL(location.href);
                if(current.searchParams.has('taskid'))canonical.searchParams.set('taskid',current.searchParams.get('taskid'));
                canonical.hash=current.hash;
                root.replaceWith(next);root=next;filterDirty=false;dirtyPresets.clear();enhance();
                const search=root.querySelector('.uw-smart-search input');
                if(search&&mode==='push')search.focus({preventScroll:true});
                if(mode==='push')history.pushState({ustarSmart:true},'',canonical.href);
                else if(mode==='pop')history.replaceState(history.state,'',canonical.href);
                applied=canonical.href;
                show('');
            } catch(error) {
                if(requests.current(token,epoch))show(error.message||'Не удалось обновить задачи. Повторите.');
            } finally {if(requests.current(token,epoch))busy(false);}
        }
        document.addEventListener('submit',async event=>{
            const form=event.target;
            if(!root.contains(form)||(!form.matches('.uw-smart-filter')&&!form.matches('[data-smart-preset]')))return;
            if(event.defaultPrevented)return;
            const destination=formDestination(form,endpoint,location.href);
            if(!destination)return;
            if(form.matches('.uw-smart-filter')){
                event.preventDefault();
                if(saving){show('Дождитесь сохранения фильтра.');return;}
                if(dirtyPresets.size){show('Сначала сохраните или отмените ввод названия фильтра.');return;}
                const target=new URL(destination.href);
                target.search=new URLSearchParams(new FormData(form)).toString();
                await load(target.href);return;
            }
            const button=event.submitter;
            if(!button||!['sf_save','sf_rename','sf_delete'].includes(button.value))return;
            event.preventDefault();
            if(saving)return;
            if([...dirtyPresets].some(other=>other!==form)){show('Сначала сохраните или отмените другое название.');return;}
            saving=true;requests.cancel();busy(true);show('Сохраняем фильтр…');
            const at=epoch;
            try {
                const body=new URLSearchParams(new FormData(form));
                body.set('action',button.value);body.set('sf_preset_ajax','1');
                const response=await fetch(destination.href,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',body});
                let data; try{data=await response.json();}catch(e){throw new Error('Сервер не вернул ожидаемый ответ. Проверьте соединение и вход.');}
                if(!response.ok||!data.ok)throw new Error(data.error||'Не удалось сохранить фильтр.');
                if(epoch!==at){show('Фильтр сохранён; новый ввод оставлен. Обновите список фильтров.');return;}
                dirtyPresets.delete(form);
                await load(applied,'none',true);
            } catch(error){show((error.message||'Не удалось сохранить фильтр.')+' Проверьте список перед повтором.');}
            finally{saving=false;busy(false);}
        });
        document.addEventListener('click',event=>{
            const link=event.target.closest('a');
            if(!link||!root.contains(link)||event.defaultPrevented||event.button!==0||event.ctrlKey||event.metaKey||
                event.shiftKey||event.altKey||link.target||link.hasAttribute('download'))return;
            const url=safeURL(link.href);
            if(!url||url.searchParams.get('view')!=='overview'||url.searchParams.get('taskid')||url.searchParams.get('form'))return;
            event.preventDefault();
            if(saving){show('Дождитесь сохранения фильтра.');return;}
            // Applying a saved filter or explicit reset intentionally replaces unapplied filter fields.
            const explicit=url.searchParams.has('sf_preset')||link.textContent.trim()==='Сбросить';
            if(filterDirty&&!explicit){show('Есть неприменённые условия. Нажмите «Найти» или «Сбросить».');return;}
            load(url.href);
        });
        document.addEventListener('keydown',event=>{
            if(event.key!=='Escape')return;
            const pop=event.target.closest('.uw-smart-pop[open],.uw-smart-presets[open]');
            if(pop&&root.contains(pop)){pop.open=false;pop.querySelector('summary').focus();event.preventDefault();}
        });
        window.addEventListener('popstate',()=>{
            if(saving||filterDirty||dirtyPresets.size){
                history.pushState({ustarSmart:true},'',applied);
                show('Есть незавершённый ввод. Сохраните или сбросьте его перед возвратом.');return;
            }
            load(location.href,'pop');
        });
        enhance();
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
}());
