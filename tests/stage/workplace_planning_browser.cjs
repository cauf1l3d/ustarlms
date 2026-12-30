const assert = require('node:assert/strict');
const {chromium, devices} = require('playwright');

const origin = 'http://127.0.0.1:8087';
const workplace = origin + '/local/ustar/tasks.php';
const year = '2027';

(async () => {
    const browser = await chromium.launch(process.env.USTAR_TEST_CHROMIUM
        ? {executablePath: process.env.USTAR_TEST_CHROMIUM, args: ['--no-sandbox']} : {args: ['--no-sandbox']});
    async function login(name, options) {
        const page = await browser.newPage(options);
        await page.goto(origin + '/login/index.php');
        await page.locator('#username').fill(name);
        await page.locator('#password').fill('Fixture-Only-Password1!');
        await page.locator('#loginbtn').click();
        await page.waitForURL(u => !u.pathname.endsWith('/login/index.php'));
        return page;
    }
    try {
        const manager = await login('manager_ready', {viewport:{width:1440,height:940}});
        await manager.goto(workplace + '?view=calendar&calview=year&focusdate=' + year + '-01-01');
        assert.equal(await manager.locator('.uw-year-month').count(), 12);
        const scale = manager.getByRole('navigation', {name:'Масштаб календаря'});
        for (const [label, mode] of [['Неделя','week'],['Месяц','month'],['День','day'],['Рабочий день','workday']]) {
            await scale.getByRole('link', {name:label, exact:true}).click();
            assert.equal(new URL(manager.url()).searchParams.get('calview'), mode);
            assert.equal(await scale.getByRole('link', {name:label, exact:true}).getAttribute('aria-current'),'true');
        }
        await manager.goto(workplace + '?view=projects');
        await manager.getByRole('link', {name:'Planning rollout',exact:true}).click();
        await manager.getByRole('heading', {name:'К выпуску',exact:true}).waitFor();
        await manager.locator('.uw-board [data-work-color=amber]').first().waitFor();
        await manager.getByRole('link', {name:'Создать задачу',exact:true}).click();
        const editor = manager.locator('#uw-editor');
        await editor.locator('input[name=title]').fill('Browser nested checklist');
        const search = editor.locator('[data-assignment-search] input');
        await search.fill('retail_worker');
        await editor.locator('.uw-matches button').filter({hasText:'retail_worker'}).first().click();
        assert.equal(await editor.locator('input[name=title]').inputValue(), 'Browser nested checklist');
        await editor.locator('select[name=taskcolor]').selectOption('red');
        const checklist = editor.locator('[data-inline-checklist]');
        await checklist.locator('summary').click();
        await checklist.getByRole('button', {name:'Добавить пункт'}).click();
        await checklist.locator('input[name="inline_item[]"]').fill('Основной пункт');
        await checklist.getByRole('button', {name:'Подпункт',exact:true}).click();
        await checklist.locator('input[name="inline_item[]"]').last().fill('Вложенный пункт');
        assert.deepEqual(await checklist.locator('[data-checklist-number]').allTextContents(), ['1','1.1']);
        await editor.getByRole('button', {name:'Назначить задачу',exact:true}).click();
        await manager.locator('#uw-detail h2').filter({hasText:'Browser nested checklist'}).waitFor();

        await manager.goto(workplace + '?view=meetings&meetingsection=edit');
        await manager.getByRole('heading', {name:'Назначить встречу',exact:true}).waitFor();
        await manager.locator('details[data-meeting-repeat] > summary').click();
        await manager.locator('select[name=meetingfreq]').selectOption('week');
        await manager.locator('select[name=meetingends]').selectOption('count');
        assert.ok(await manager.locator('[name=meetingcount]').isVisible());
        await manager.locator('[name=meetingcount]').fill('2');
        await manager.locator('details[data-meeting-options] > summary').click();
        await manager.locator('select[name=meetingcolor]').selectOption('blue');
        await manager.getByRole('checkbox', {name:/Весь день/}).check();
        assert.ok(!(await manager.locator('input[name=endtime]').isEnabled()));
        await manager.locator('input[name=meetingtitle]').fill('Browser meeting series');
        const future = new Date(Date.now() + 8 * 86400000).toISOString().slice(0, 10);
        await manager.locator('input[name=starttime]').fill(future + 'T09:00');
        await manager.getByRole('button', {name:'Проверить занятость',exact:true}).click();
        await manager.locator('.uw-meeting-check-result').getByText(/Пересечений/).waitFor();
        await manager.getByRole('button', {name:'Создать встречу',exact:true}).click();
        await manager.locator('.uw-meeting-detail h2').filter({hasText:'Browser meeting series'}).waitFor();

        const mobile = await login('retail_worker', devices['iPhone 13']);
        await mobile.goto(origin + '/local/ustar/messages.php');
        const folders = mobile.locator('.u-chat-folder-settings');
        const folderToggle = folders.locator(':scope > summary');
        const edit = folders.locator('.u-chat-folder-editor > summary');
        assert.ok(!(await edit.isVisible()));
        await folderToggle.click();
        await edit.waitFor();
        const create = folders.locator('.u-chat-folder-create');
        assert.ok(!(await create.isVisible()));
        await edit.click();
        await create.locator('input[name=name]').fill('Планы');
        await create.locator('select').selectOption('violet');
        await create.getByRole('button', {name:'Создать'}).click();
        const item = folders.locator('.u-chat-folder-links [data-folder-color=violet]');
        await item.waitFor();
        assert.equal((await item.textContent()).trim(), 'Планы');
        await edit.click();
        const entry = folders.locator('.u-chat-folder-entry');
        await entry.locator('summary').click();
        await entry.getByRole('checkbox', {name:'Скрыть из списка'}).check();
        await entry.getByRole('button', {name:'Сохранить',exact:true}).click();
        assert.equal(await folders.locator('.u-chat-folder-links a').count(), 0);
        await edit.click();
        assert.ok(await entry.getByText('Планы · скрыта').isVisible());

        const admin = await login('admin', {viewport:{width:1440,height:800}});
        await admin.goto(workplace + '?view=briefing&briefsection=present');
        const summary = admin.locator('.uw-brief-summary.is-presentation');
        const index = summary.getByRole('navigation', {name:'Отделы'});
        const numeric = summary.locator('.uw-brief-question').filter({hasText:'Выработка за неделю'});
        assert.equal(await numeric.locator('tbody tr').count(), 6);
        assert.equal((await numeric.locator('.uw-brief-current .uw-brief-answer-text').textContent()).trim(), '155');
        assert.equal(await numeric.locator('.uw-brief-current .uw-brief-marked-value').getAttribute('data-brief-tone'), 'green');
        assert.match((await numeric.locator('.uw-brief-current .uw-brief-highlight').textContent()).trim(), /выросло|выше|увеличение|рост/i);
        await index.getByRole('link').first().click();
        const top = await index.evaluate(e => getComputedStyle(e).top);
        await admin.evaluate(() => window.scrollBy(0, 360));
        const position = await index.evaluate(e => [getComputedStyle(e).position, e.getBoundingClientRect().top]);
        assert.equal(position[0], 'sticky');
        assert.ok(Math.abs(position[1] - parseFloat(top)) < 3, 'department links stay on screen');
        assert.ok(await index.isVisible());
        console.log('PLANNING_CALENDAR_PROJECT_MEETING_FOLDERS_BRIEFING_BROWSER=OK');
    } finally {
        await browser.close();
    }
})().catch(err => {console.error(err); process.exitCode = 1;});
