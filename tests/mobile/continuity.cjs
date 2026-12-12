// Exercise shipped scripts with local HTTP responses only. Run from repository root.
process.chdir(require('node:path').resolve(__dirname, '../..'));
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');
const Mustache = require('mustache');
const src = 'moodle/local/ustar/';
function render(name, data) {
    return Mustache.render(fs.readFileSync(src + 'templates/' + name + '.mustache', 'utf8'), data);
}
(async () => {
    const browser = await chromium.launch({executablePath:process.env.USTAR_CHROMIUM || undefined});
    try {
        const p = await browser.newPage({viewport:{width:390,height:844},isMobile:true,hasTouch:true});
        const errors = [];
        p.on('pageerror', e => errors.push(e.message));
        p.setDefaultTimeout(3500);
        const first = s => p.locator(s).first();
        const root = 'https://fixture.test/';
        await p.route('**/*', route => route.fulfill({contentType:'text/html',body:'<!doctype html>'}));
        await p.goto(root);
        let navigations = 0;
        p.on('framenavigated', () => navigations++);
        async function load(html, script) {
            await p.setContent('<meta name="viewport" content="width=device-width,initial-scale=1">' + html);
            await p.addScriptTag({path:src + script});
        }
        const notices = (ids, nexturl='') => render('notifications', {notifications:ids.map(id => ({
            source:'local',id,subject:'Тема ' + id,unread:true,canack:true
        })), hasnotifications:true, unread:3, hasunread:true, acklabel:'Принял', nexturl});
        await load(notices([3,2],root+'more'), 'js/notifications.js');
        let requests = 0;
        await p.route(root, async route => {
            requests++;
            const action = route.request().postData().match(/name="action"\s+(\w+)/)[1];
            if (requests === 1) return route.abort();
            return route.fulfill({json:{ok:true,action,label:action==='ack'?'Принято':'Прочитано',unread:action==='all'?0:2}});
        });
        await p.route(root+'more?*',route=>route.fulfill({contentType:'text/html',body:notices([2,1])}));
        const read = '[data-notice="local-3"] .u-btn--quiet';
        await first(read).tap();
        await p.waitForFunction(()=>document.querySelector('[data-notice-status]').textContent.includes('Повторите'));
        assert(await first(read).isVisible());
        await first(read).tap();
        await first(read).waitFor({state:'detached'});
        assert.equal(await first('[data-unread-total]').innerText(),'2');
        await first('[data-notice="local-3"] button').tap();
        await p.waitForFunction(()=>document.querySelector('[data-receipt]').textContent==='Принято');
        await first('[data-next-notices]').tap();
        await first('[data-next-notices]').waitFor({state:'detached'});
        assert.equal(await p.locator('[data-notice]').count(),3);
        await first('header button').tap();
        await first('header form').waitFor({state:'hidden'});
        assert.equal(await p.locator('.is-unread').count(),0);
        assert.equal(await p.locator('[data-notice] button').count(),2);
        assert.equal(requests,4);

        const commands=[];
        await p.route(root+'board',route=>{
            const body = Object.fromEntries(new URLSearchParams(route.request().postData()));
            commands.push(body);
            if(commands.length===1)return route.abort();
            return route.fulfill({json:{ok:true,revision:Number(body.revision)+1}});
        });
        await load(render('notebook',{boardjson:'{}',revision:4,url:root+'board'}),'notebook.js');
        await first('select[data-background]').selectOption('mint');
        await p.getByText('Повторить сохранение',{exact:true}).waitFor();
        await first('select[data-background]').selectOption('sky');
        assert.equal(commands.length,1);
        await p.getByText('Повторить сохранение',{exact:true}).tap();
        await p.getByText('Доска сохранена',{exact:true}).waitFor();
        assert.equal(commands.length,3);
        assert.deepEqual(commands[0],commands[1]);
        assert.equal(commands[2].revision,'5');
        assert.equal(JSON.parse(commands[2].patch).background,'sky');

        const row = id => `<div class="u-feed__comment" id="feed-comment-item-${id}">
            <p data-comment-text>Текст</p><form data-feed-action="revise"><input type="hidden" name="version" value="1">
            <textarea name="body">Текст</textarea><button type="submit" name="action" value="commentedit">Сохранить</button>
            <button type="submit" name="action" value="commentdelete">Удалить</button></form></div>`;
        const discussion = html => `<div class="u-feed__discussion" tabindex="-1" id="discussion-7">
            <span data-feed-comment-count>2</span><div data-feed-comments>${html}</div></div>`;
        await load(`<div data-feed-url="/feed"><article class="u-feed__post">${discussion(row(2))}
            <textarea id="draft"></textarea></article></div>`, 'js/feed.js');
        await p.evaluate(()=>document.querySelector('.u-feed__discussion').insertAdjacentHTML('beforeend',
            '<a href="/older?beforecomment=2" data-comments-more>Ещё</a>'));
        await p.route(root+'older?*',route=>route.fulfill({contentType:'text/html',
            body:'<div data-feed-fragment="card">'+discussion(row(2)+row(1))+'</div>'}));
        await p.route(root+'feed',route=>{
            const edit = route.request().postData().includes('commentedit');
            return route.fulfill({json:{ok:true,count:edit?2:1,version:2,body:'Обновлено <b>'}});
        });
        await first('#draft').fill('Не потерять');
        await first('[data-comments-more]').tap();
        await first('#feed-comment-item-1').waitFor();
        assert.equal(await p.locator('.u-feed__comment').count(),2);
        await first('button[value=commentedit]').tap();
        await p.waitForFunction(()=>document.querySelector('[name=version]').value==='2');
        assert.equal(await first('[data-comment-text]').textContent(),'Обновлено <b>');
        p.once('dialog',dialog=>dialog.accept());
        await first('button[value=commentdelete]').tap();
        await first('#feed-comment-item-2').waitFor({state:'detached'});
        assert.equal(await first('#draft').inputValue(),'Не потерять');
        assert.equal(await first('[data-feed-comment-count]').innerText(),'1');

        const column = id=>`<section class="uw-board-column" data-board-column="${id}"><header><h3>${id}</h3>
            <span class="uw-badge">1</span></header><input></section>`;
        await load(`<div class="u-workspace"><div class="uw-board" data-task-board>${column('one')+column('two')}</div></div>`,
            'task_workspace.js');
        await p.addStyleTag({path:src+'styles/task_workspace.css'});
        assert(await first('.is-stacked').isVisible());
        await first('section input').fill('Черновик');
        await first('.uw-board-layout select').selectOption('two');
        assert(!await first('section').isVisible());
        await first('.uw-board-layout button').tap();
        assert(await first('section').isVisible());
        assert.equal(await first('section input').inputValue(),'Черновик');
        await p.route(root+'conflict', route => route.fulfill({status:409,
            json:{ok:false, conflict:true, error:'Доска изменилась в другой вкладке.'}}));
        await load(render('notebook',{boardjson:'{}',revision:4,url:root+'conflict'}),'notebook.js');
        await first('select[data-background]').selectOption('mint');
        await p.getByText(/Доска изменилась в другой вкладке/).waitFor();
        assert(await first('select[data-background]').isDisabled());
        assert(!await p.getByText('Повторить сохранение',{exact:true}).isVisible());
        assert.equal(navigations,0);
        assert.deepEqual(errors,[]);
        console.log('CONTINUITY_OK read/ack/all/paging, queue retry/conflict, comment more/edit/delete, kanban, zero navigations');
    } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
