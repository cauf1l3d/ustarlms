// Run from the repository root with the tests/mobile dependencies. No Moodle writes.
process.chdir(require('node:path').resolve(__dirname, '../..'));
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');
const mustache = require('mustache');
const local = 'moodle/local/ustar/';
const theme = 'moodle/theme/ustar/';
const read = file => fs.readFileSync(file, 'utf8');
const render = (file, values) => mustache.render(read(local + 'templates/' + file + '.mustache'), values);
(async () => {
    const browser = await chromium.launch({executablePath: process.env.USTAR_CHROMIUM || undefined});
    try {
        const p = await browser.newPage({viewport: {width: 390, height: 844}, isMobile: true, hasTouch: true});
        p.setDefaultTimeout(3000);
        const errors = [];
        p.on('pageerror', e => errors.push(e.message));
        await p.route('**/*', route => route.fulfill({contentType: 'text/html', body: '<!doctype html>'}));
        await p.goto('https://fixture.test/tasks.php?form=reassign');
        const el = selector => p.locator(selector).first();
        const valid = selector => el(selector).evaluate(node => node.checkValidity());
        const load = async (content, script = 'js/form_checks.js') => {
            await p.setContent('<meta name="viewport" content="width=device-width,initial-scale=1">' + content);
            await p.addScriptTag({path: local + script});
            await p.evaluate(() => document.addEventListener('submit', event => {
                document.body.dataset.result = event.defaultPrevented ? 'blocked' : 'valid';
                event.preventDefault();
            }));
        };
        const target = {id: 5, fullname: 'Сотрудник', selected: true};
        await load(render('forced_retraining', {hastargets: true, targets: [target, {id: 8, fullname: 'Другой'}],
            hasselected: true, selected: target, hastopics: true, topics: [{policyid: 7, materialtitle: 'Курс'}]}));
        await el('#u-fr-user').selectOption('8');
        assert.equal(await el('.u-fr-form').isVisible(), false);
        await el('#u-fr-user').selectOption('5');
        await el('.u-fr-reason textarea').fill('Проверка');
        await el('.u-fr-submit button').tap();
        assert.equal(await valid('.u-fr-topic input'), false);
        await el('.u-fr-topic input').check();
        assert(await valid('.u-fr-form'));
        const fields = [{index: 0, number: 1, options: [0,1,2].map(index =>
            ({question: 0, questionnumber: 1, number: index + 1, index, checked: !index}))}];
        await load(render('library_manage', {writable: true, grantor: true, assessor: true, hastargets: true,
            targets: [{value: 1, label: 'Сотрудник'}], grantoffers: [{value: 2, label: 'Курс'}],
            checkid: 3, checktitle: 'Банк', questionfields: fields, questionlimit: 5, questioncount: 2,
            targetrefs: [{value:'topic'}, {value:'skill:1'}], passpercent: 80, maxattempts: 2}));
        assert(!await valid('[name=targetuserid]'));
        assert(!await valid('[name=offerid]'));
        assert(!await valid('[name=topic]'));
        await el('[name=targetref]').selectOption('skill:1');
        assert(!await el('[name=topic]').isVisible());
        await el('.u-library__questionedit textarea').fill('Тест');
        const answer = n => el('[aria-label="Ответ ' + n + ' на вопрос 1"]');
        await answer(1).fill('А');
        const check = () => el('[name=questioncount]').evaluate(node => node.form.requestSubmit());
        await check();
        assert(!await valid('[aria-label="Ответ 2 на вопрос 1"]'));
        await answer(2).fill('А');
        await check();
        assert(!await valid('[aria-label="Ответ 2 на вопрос 1"]'));
        await answer(2).fill('Б');
        await check();
        assert(!await valid('[name=questioncount]'));
        await el('[name=questioncount]').fill('1');
        await check();
        assert.equal(await el('body').getAttribute('data-result'), 'valid');
        const people = [{id: 7, name: 'Тест'}];
        await load(render('connect_invitations', {enabled: true, haspeople: true, people}));
        assert(!await valid('[name=userid]'));
        await el('[name=userid]').selectOption('7');
        assert(await valid('[name=userid]'));
        await load(render('connect_announcements', {enabled: true, retrycreate: true, draftbody: 'А & Б',
            departments: [{id: 'sales', selected: true}], preview: {sendable: true, people, peoplecount: 1}}));
        assert.equal(await el('#announce-body').inputValue(), 'А & Б');
        assert.equal(await el('#announce-department').inputValue(), 'sales');
        const recipients = 'input[name="recipients[]"]';
        await el(recipients).evaluate(node => node.form.requestSubmit());
        assert(!await valid(recipients));
        await el(recipients).check();
        assert(await valid(recipients));
        await load(render('chat_channel_editor', {bulklabel:'Добавить',channelmembers:[{id:7,caneditmember:true}]}));
        assert(!await valid('[name=name]'));
        assert(!await valid('[name=confirmbulk]'));
        assert(!await valid('#ustar-role-7'));
        assert(await el('[data-channel-add]').isDisabled());
        await load(render('development_assessment', {canstart:true,questions:[{questionkey:'q',options:[{key:'a',text:'Да'}]}]}));
        assert(!await valid('input[type=radio]'));
        await el('input[type=radio]').check();
        assert(await valid('input[type=radio]'));
        await load(render('reward_shop_admin', {showoffers:true,offer:{title:'Награда',price:0,stock:-1}}));
        assert(!await valid('[name=price]'));
        assert(!await valid('[name=stock]'));
        const choices = {peers:false, positions:{role:['a','Роль']}, people:{7:['a','role','Имя']}};
        await load(`<div class="u-workspace"><section data-reassign='${JSON.stringify(choices)}'>
            <form data-recipient-filter><select name="departmentid"><option value=""></option>
            <option value="a">А</option><option value="b">Б</option></select>
            <select name="positionid"><option value=""></option></select>
            <select name="assigneeid"><option value="0"></option></select><button>Применить</button></form>
            <div data-reassign-confirm hidden><form><input name="departmentid"><input name="positionid">
            <input name="assigneeid"><button>ОК</button></form></div></section></div>`, 'task_workspace.js');
        let requests = 0;
        p.on('request', () => requests++);
        await el('select[name=departmentid]').selectOption('a');
        await el('select[name=positionid]').selectOption('role');
        await el('select[name=assigneeid]').selectOption('7');
        assert.equal(await el('input[name=assigneeid]').inputValue(), '7');
        assert(await el('[data-reassign-confirm]').isVisible());
        await el('select[name=departmentid]').selectOption('b');
        assert(!await el('[data-reassign-confirm]').isVisible());
        assert.equal(await el('input[name=assigneeid]').inputValue(), '0');
        assert.equal(requests, 0);
        await load(`<form><select id="feed-publisher"><option value="person">Я</option>
            <option value="academy">Академия</option><option value="department">Отдел</option></select>
            <div data-feed-publisher-field="department"><select id="feed-department">
            <option value="">Выберите</option><option value="a">А</option></select></div>
            <fieldset data-feed-audience data-feed-can-academy-audience="1">
            <label data-feed-mode-for="both"><input required type="radio" name="audiencemode" value="all"></label>
            <label data-feed-mode-for="person"><input required type="radio" checked name="audiencemode" value="mydepartment"></label>
            <div data-feed-audience-options="people"><input type="search"><div data-feed-people-results></div>
            <div data-feed-people-selected></div></div></fieldset></form>`, 'js/feed.js');
        await el('#feed-publisher').selectOption('academy');
        assert.equal(await p.locator('[name=audiencemode]:checked').count(), 0);
        assert(!await valid('form'));
        await el('#feed-publisher').selectOption('department');
        assert(!await valid('#feed-department'));
        await el('#feed-department').selectOption('a');
        assert(await valid('form'));
        await el('#feed-publisher').selectOption('person');
        assert(await el('#feed-department').isDisabled());
        const shell = read(theme + 'templates/shell.mustache');
        const search = shell.slice(shell.indexOf('<div class="u-search-panel"'), shell.indexOf('<div class="u-preset-panel"'));
        const palette = shell.match(/<div class="u-preset-panel"[\s\S]+?(?=\s*{{#viewasactive}})/)[0];
        const menu = shell.match(/<dialog id="u-mobile-menu"[\s\S]*?<\/dialog>/)[0];
        await load('<button id="u-search-trigger">Поиск</button><button id="u-preset-trigger">Цвет</button>'
            + '<button data-mobile-menu-open>Ещё</button>' + mustache.render(search + palette + menu, {searchapiurl:'/search'}), 'app.js');
        await p.addScriptTag({content:'window.define=(...args)=>args.at(-1)().init()'});
        await p.addScriptTag({path:theme + 'amd/build/shell.min.js'});
        await el('[data-mobile-menu-open]').tap();
        await el('[data-mobile-preset]').tap();
        await p.waitForFunction(() => document.activeElement.matches('[data-u-preset]'));
        await p.keyboard.press('Escape');
        assert(await p.evaluate(() => document.activeElement.matches('[data-mobile-menu-open]')));
        await el('#u-search-trigger').tap();
        await p.keyboard.press('Shift+Tab');
        assert.equal(await p.evaluate(() => document.activeElement.id), 'u-search-close');
        let release;
        const wait = new Promise(resolve => { release = resolve; });
        await p.route('**/search?*', async route => {
            await wait;
            await route.fulfill({json:{ok:true, groups:[{label:'Старый',items:[]}]}});
        });
        const started = p.waitForRequest('**/search?*');
        await el('#u-global-search-input').fill('Курс');
        await started;
        await el('#u-global-search-input').fill('');
        release();
        await p.waitForLoadState('networkidle');
        assert.match(await el('#u-global-search-results').innerText(), /минимум 2/);
        assert.deepEqual(errors, []);
        console.log('DEEP_FORMS_OK 11 scenarios, zero requests switching recipients');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
