'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const {performance} = require('node:perf_hooks');
const {chromium} = require('playwright');

const base = 'http://127.0.0.1:8087';
const fixture = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const resultPath = process.argv[3];
const afterReassignment = process.argv[4] === 'reassign';
const password = 'Fixture-Only-Password1!';

async function login(browser, username, viewport) {
    const context = await browser.newContext({viewport});
    const page = await context.newPage();
    page.on('pageerror', error => { page.errors.push(error.message); });
    page.errors = [];
    await page.goto(base + '/login/index.php');
    await page.locator('#username').fill(username);
    // Moodle renders the visibility toggle asynchronously and replaces the password input.
    await page.locator('.toggle-sensitive-wrapper #password').fill(password);
    const [submission] = await Promise.all([
        page.waitForResponse(reply => reply.url() === base + '/login/index.php' && reply.request().method() === 'POST'),
        page.locator('#loginbtn').click(),
    ]);
    assert.match(await submission.headerValue('location') || '', /[?&]testsession=/,
        `Moodle rejected login for the fixture account ${username}`);
    await page.waitForURL(url => !url.pathname.endsWith('/login/index.php'), {timeout: 15000});
    const response = await page.goto(base + '/local/ustar/messages.php');
    assert.equal(response.status(), 200);
    await page.locator('[data-chat-root]').waitFor();
    const sesskey = await page.locator('[data-chat-root]').getAttribute('data-sesskey');
    assert.ok(sesskey);
    return {context, page, sesskey};
}

async function post(actor, fields, endpoint = 'messages_api.php') {
    const body = new URLSearchParams({sesskey: actor.sesskey});
    for (const [key, value] of Object.entries(fields)) {
        if (Array.isArray(value)) value.forEach(item => body.append(key, String(item)));
        else body.set(key, String(value));
    }
    return actor.context.request.post(base + '/local/ustar/' + endpoint, {
        data: body.toString(), headers: {'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json'},
    });
}

async function metrics(actor, params, count = 16) {
    const times = [];
    let bytes = 0;
    for (let index = 0; index < count; index++) {
        const start = performance.now();
        const response = await post(actor, params);
        assert.equal(response.status(), 200);
        const raw = await response.body();
        if (params.delta) {
            const parsed = JSON.parse(raw.toString());
            assert.equal(parsed.html, '');
            assert.equal(parsed.ids.length, 50);
        }
        times.push(performance.now() - start);
        bytes += raw.length;
    }
    times.sort((a, b) => a - b);
    return {requests: count, bytes: bytes / count, p50_ms: Math.round(times[Math.floor(count / 2)]),
        p95_ms: Math.round(times[Math.ceil(count * 0.95) - 1])};
}

async function compose(actor, text, files = []) {
    const form = actor.page.locator('[data-chat-compose]');
    await form.locator('textarea').fill(text);
    if (files.length) await form.locator('input[type=file]').setInputFiles(files);
    const response = actor.page.waitForResponse(reply =>
        reply.url().endsWith('/local/ustar/messages_api.php') && reply.request().method() === 'POST'
        && reply.request().headers()['content-type']?.startsWith('multipart/form-data;'));
    await form.getByRole('button', {name: 'Отправить', exact: true}).click();
    const reply = await response;
    assert.equal(reply.status(), 200, await reply.text());
    await actor.page.locator('[data-chat-items]').getByText(text, {exact: true}).waitFor();
}

async function fixtureImage(page) {
    const source = await page.evaluate(() => {
        const canvas = document.createElement('canvas');
        canvas.width = 600;
        canvas.height = 550;
        const ctx = canvas.getContext('2d');
        const img = ctx.createImageData(canvas.width, canvas.height);
        let value = 83121;
        for (let index = 0; index < img.data.length; index++) {
            value = (Math.imul(value, 1664525) + 1013904223) >>> 0;
            img.data[index] = index % 4 === 3 ? 255 : value >>> 24;
        }
        ctx.putImageData(img, 0, 0);
        return canvas.toDataURL('image/png').split(',')[1];
    });
    return Buffer.from(source, 'base64');
}

async function main() {
    const executablePath = process.env.USTAR_TEST_CHROMIUM || undefined;
    const browser = await chromium.launch({headless: true, executablePath, args: ['--no-sandbox']});
    try {
        const member = await login(browser, 'work_member', {width: 390, height: 844});
        if (afterReassignment) {
            const data = JSON.parse(fs.readFileSync(resultPath, 'utf8'));
            const admin = await login(browser, 'admin');
            const taskurl = base + '/local/ustar/tasks.php?taskid=' + fixture.task;
            await admin.page.goto(taskurl);
            await Promise.all([
                admin.page.waitForURL(url => url.searchParams.get('form') === 'reassign'),
                admin.page.getByRole('link', {name: 'Сменить исполнителя'}).click(),
            ]);
            const picker = admin.page.locator('[data-recipient-filter]');
            for (const [name, value] of [['departmentid', 'retail'], ['positionid', 'retail_seller'],
                ['assigneeid', String(fixture.colleague)]]) {
                await Promise.all([
                    admin.page.waitForURL(url => url.searchParams.get(name) === value),
                    picker.locator('select[name=' + name + ']').selectOption(value),
                ]);
            }
            await Promise.all([
                admin.page.waitForURL(url => url.searchParams.get('saved') === '1'),
                admin.page.getByRole('button', {name: 'Переназначить'}).click(),
            ]);
            const denied = await post(member, {action: 'poll', taskid: fixture.task, delta: 1});
            assert.equal(denied.status(), 403);
            assert.equal((await member.context.request.get(data.download)).status(), 404);
            assert.equal((await member.context.request.get(data.thumbnail)).status(), 404);
            await member.page.goto(base + '/local/ustar/messages.php?taskchats=1');
            assert.equal(await member.page.getByText('Workplace review fixture', {exact: true}).count(), 0);
            const newOwner = await login(browser, 'work_colleague');
            assert.equal((await post(newOwner, {action: 'poll', taskid: fixture.task, delta: 1})).status(), 200);
            assert.equal((await newOwner.context.request.get(data.download)).status(), 200);
            console.log('WORKPLACE_HTTP_TASK_ACCESS_REVOKED=OK');
            return;
        }

        const admin = await login(browser, 'admin', {width: 1440, height: 1000});
        const outsider = await login(browser, 'work_outsider');
        let response = await admin.page.goto(base + '/local/ustar/messages.php?q=Archive+pilot');
        assert.equal(response.status(), 200);
        await Promise.all([
            admin.page.waitForURL(url => url.searchParams.get('conversationid') === String(fixture.chat)),
            admin.page.getByRole('link', {name: /Archive pilot group/}).click(),
        ]);
        const window = await admin.page.locator('[data-chat-items] > [data-message-id]').evaluateAll(nodes =>
            nodes.map(node => [Number(node.dataset.messageId), Number(node.dataset.messageRevision || 0)]));
        const ids = window.map(([id]) => id);
        const revisions = Object.fromEntries(window.filter(([, version]) => version)
            .map(([id, version]) => [`revisions[${id}]`, version]));
        assert.equal(ids.length, 50);
        const delta = await metrics(admin, {action: 'poll', conversationid: fixture.chat, delta: 1, 'known[]': ids, ...revisions});
        const full = await metrics(admin, {action: 'poll', conversationid: fixture.chat});
        assert.ok(delta.bytes < full.bytes * 0.1, 'Idle polling should not retransmit history');
        await Promise.all([
            admin.page.waitForURL(url => url.searchParams.has('before')),
            admin.page.getByRole('link', {name: /Предыдущие сообщения/}).click(),
        ]);
        const earlier = await admin.page.locator('[data-chat-items] > [data-message-id]').evaluateAll(nodes =>
            nodes.map(node => Number(node.dataset.messageId)));
        assert.equal(earlier.length, 50);
        assert.ok(earlier.every(id => !ids.includes(id)));
        await admin.page.getByRole("button", {name: "Поиск в чате"}).click();
        await admin.page.locator('[name=find]').fill('archive-search-key');
        await Promise.all([
            admin.page.waitForURL(url => url.searchParams.get('find') === 'archive-search-key'),
            admin.page.locator('.u-chat-thread-search').getByRole('button', {name: 'Найти'}).click(),
        ]);
        await admin.page.locator('[data-chat-items]').getByText(/History line 700/).waitFor();
        assert.equal(await admin.page.locator('[data-chat-items] > [data-message-id]').count(), 1);

        // A new task discussion reuses the composer and updates an open peer without replacing the previous DOM.
        const taskurl = base + '/local/ustar/tasks.php?taskid=' + fixture.task;
        await member.page.goto(taskurl);
        await member.page.locator('#uw-discussion').scrollIntoViewIfNeeded();
        await admin.page.goto(taskurl);
        await admin.page.locator('#uw-discussion').scrollIntoViewIfNeeded();
        await compose(admin, 'Fixture from the task creator');
        await member.page.locator('[data-chat-items]').getByText('Fixture from the task creator', {exact: true}).waitFor({timeout: 25000});
        const first = member.page.locator('[data-chat-items] > [data-message-id]').first();
        await first.evaluate(node => { node.dataset.fixtureStable = 'true'; });
        const image = await fixtureImage(admin.page);
        assert.ok(image.length > 256 * 1024 && image.length < 4 * 1024 * 1024);
        const file = Buffer.alloc(3 * 1024 * 1024, 0x61);
        await compose(admin, 'Fixture files', [
            {name: 'workplace-large.txt', mimeType: 'text/plain', buffer: file},
            {name: 'preview-fixture.png', mimeType: 'image/png', buffer: image},
        ]);
        await member.page.locator('[data-chat-items]').getByText('Fixture files', {exact: true}).waitFor({timeout: 25000});
        assert.equal(await first.getAttribute('data-fixture-stable'), 'true');
        await compose(admin, 'Fixture duplicate content', [{name: 'workplace-large.txt', mimeType: 'text/plain', buffer: file}]);
        const invalidImage = await admin.context.request.post(base + '/local/ustar/messages_api.php', {multipart: {
            sesskey: admin.sesskey, action: 'send', taskid: fixture.task, requestid: 'fixtureinvalidupload00000001',
            'attachments[]': {name: 'invalid.png', mimeType: 'image/png', buffer: Buffer.from('Synthetic invalid format')},
        }});
        assert.equal(invalidImage.status(), 400);
        assert.match((await invalidImage.json()).error, /Изображение повреждено/);

        const thumbnail = new URL(await admin.page.locator('[data-chat-media][data-name="preview-fixture.png"] img')
            .getAttribute('src'), base).href;
        const document = admin.page.locator('[data-chat-media][data-name="workplace-large.txt"]').first();
        await document.click();
        const viewer = admin.page.getByRole('dialog', {name: 'Просмотр вложения'});
        const download = new URL(await viewer.getByRole('link', {name: 'Скачать'}).getAttribute('href'), base).href;
        await viewer.getByRole('button', {name: 'Закрыть'}).click();
        const previewData = await member.context.request.get(thumbnail);
        assert.equal(previewData.status(), 200);
        const previewBytes = (await previewData.body()).length;
        assert.ok(previewBytes < image.length * 0.4, 'A bounded thumbnail should be smaller than the original');
        assert.ok(!previewData.headers()['cache-control'].includes('86400'));
        assert.deepEqual(await (await member.context.request.get(download)).body(), file);
        assert.equal((await outsider.context.request.get(thumbnail)).status(), 404);
        const denied = await post(outsider, {action: 'poll', taskid: fixture.task, delta: 1});
        assert.equal(denied.status(), 403);
        assert.doesNotMatch(await denied.text(), /Fixture files|preview-fixture\.png/);
        const mixed = await post(member, {action: 'poll', taskid: fixture.task, conversationid: fixture.chat, delta: 1});
        assert.equal(mixed.status(), 400);

        await admin.page.locator('#uw-discussion').getByRole('link', {name: 'Назначить встречу'}).click();
        const edit = admin.page.locator('form.uw-form').filter({has: admin.page.locator('[data-meeting-check]')});
        assert.equal(await edit.locator('[name=meetingtitle]').inputValue(), 'Workplace review fixture');
        assert.equal(await edit.locator('[name="participants[]"][value="' + fixture.member + '"]').isChecked(), true);
        await edit.locator('[name=starttime]').fill(fixture.date + 'T11:10');
        await edit.locator('[name=endtime]').fill(fixture.date + 'T11:40');
        await edit.locator('[name=roomid]').selectOption(String(fixture.room));
        await edit.getByRole('button', {name: 'Проверить занятость'}).click();
        await edit.locator('[role=status]').filter({hasText: 'Переговорная занята'}).waitFor();
        assert.match(await edit.locator('[role=status]').textContent(), /Заняты Work Member/);
        assert.doesNotMatch(await edit.locator('[role=status]').textContent(), /Private agenda|Private appointment name/);
        await edit.locator('[data-meeting-options] > summary').click();
        await edit.locator('[name=agenda]').fill('А'.repeat(11999) + 'Я');
        assert.match(await edit.locator('[role=status]').textContent(), /Переговорная занята/);
        await Promise.all([
            admin.page.waitForNavigation({waitUntil: 'domcontentloaded'}),
            edit.getByRole('button', {name: 'Создать встречу'}).click(),
        ]);
        const feedback = admin.page.locator('[role=alert], .alert').filter({hasText: 'Переговорная занята в выбранное время'});
        await feedback.first().waitFor();
        assert.equal((await edit.locator('[name=agenda]').inputValue()).length, 12000);
        await edit.locator('[name=agenda]').fill('');
        const availability = {starttime: fixture.date + 'T11:10', endtime: fixture.date + 'T11:40',
            roomid: fixture.room, 'participants[]': [fixture.member]};
        const freeBusy = await post(outsider, availability, 'meeting_availability.php');
        assert.equal(freeBusy.status(), 200);
        const occupancy = await freeBusy.json();
        assert.equal(occupancy.roomfree, false);
        assert.match(occupancy.busy.join(' '), /Work Member/);
        assert.doesNotMatch(JSON.stringify(occupancy), /Private agenda|Private appointment name/);
        const privateMeeting = await post(outsider, {...availability, meetingid: fixture.meeting}, 'meeting_availability.php');
        assert.equal(privateMeeting.status(), 403);
        await outsider.page.goto(base + '/local/ustar/tasks.php?view=meetings');
        await outsider.page.getByRole('link', {name: 'Назначить встречу', exact: true}).first().click();
        const employeeBooking = outsider.page.locator('form').filter({has: outsider.page.locator('[name=meetingtitle]')});
        await employeeBooking.locator('[name=meetingtitle]').fill('Meeting organized by an employee');
        await employeeBooking.locator('[name=starttime]').fill(fixture.date + 'T16:00');
        await employeeBooking.locator('[name=endtime]').fill(fixture.date + 'T16:30');
        await employeeBooking.getByRole('button', {name: 'Создать встречу'}).click();
        await outsider.page.getByRole('heading', {name: 'Meeting organized by an employee'}).waitFor();
        await edit.locator('[name=meetingtitle]').fill('New workplace meeting');
        await edit.locator('[name=starttime]').fill(fixture.date + 'T14:00');
        await edit.locator('[name=endtime]').fill(fixture.date + 'T15:00');
        await edit.getByRole('button', {name: 'Проверить занятость'}).click();
        await edit.locator('[role=status]').filter({hasText: 'Пересечений по выбранному времени нет'}).waitFor();
        await edit.getByRole('button', {name: 'Создать встречу'}).click();
        await admin.page.getByRole('heading', {name: 'New workplace meeting'}).waitFor();
        await member.page.goto(base + '/local/ustar/tasks.php?view=calendar&month=' + fixture.date.slice(0, 7));
        await member.page.locator('.uw-calendar').getByRole('link', {name: /New workplace meeting/}).waitFor();

        await admin.page.goto(base + '/local/ustar/tasks.php?form=create&scope=team');
        const composer = admin.page.locator('[data-task-assignment]');
        const audience = composer.locator('[data-assignment-picker]');
        await audience.locator('[name=targetmode]').selectOption('position');
        await audience.locator('[name=positionid]').selectOption('retail_seller');
        await composer.getByText('Получателей: 3.', {exact: false}).waitFor();
        await composer.locator('[name=title]').fill('Browser assignment by position');
        await audience.locator('[name=targetmode]').selectOption('person');
        await audience.locator('[name=assigneeid]').selectOption(String(fixture.member));
        assert.equal(await composer.locator('[name=title]').inputValue(), 'Browser assignment by position');
        await audience.locator('[name=targetmode]').selectOption('position');
        await audience.locator('[name=positionid]').selectOption('retail_seller');
        await composer.locator('[name=duedate]').fill(fixture.date);
        await composer.locator('input[type=file]').setInputFiles({name: 'assignment.txt', mimeType: 'text/plain',
            buffer: Buffer.from('Shared task instructions')});
        await Promise.all([
            admin.page.waitForURL(url => url.searchParams.get('scope') === 'outgoing'),
            composer.getByRole('button', {name: 'Назначить сотрудникам (3)', exact: true}).click(),
        ]);
        await admin.page.locator('.alert-success').filter({hasText: /Задача назначена\. Получателей: 3\.|Task assigned\. Recipients: 3\./}).waitFor();
        assert.equal(await admin.page.getByText('Browser assignment by position', {exact: true}).count(), 3);
        const colleague = await login(browser, 'work_colleague');
        for (const recipient of [member, colleague, outsider]) {
            // The overview shows the selected calendar week. Read the week of the assigned deadline.
            await recipient.page.goto(base + '/local/ustar/tasks.php?scope=mine&focusdate=' + encodeURIComponent(fixture.date));
            await recipient.page.getByRole('link', {name: /Browser assignment by position/}).click();
            const attachment = recipient.page.getByRole('link', {name: /assignment\.txt/});
            await attachment.waitFor();
            const fileURL = new URL(await attachment.getAttribute('href'), base).href;
            assert.equal(await (await recipient.context.request.get(fileURL)).text(), 'Shared task instructions');
        }

        await member.page.goto(base + '/local/ustar/home.php');
        const widget = member.page.locator('#home-meetings');
        const invitation = widget.locator('article').filter({hasText: 'New workplace meeting'});
        await invitation.getByRole('button', {name: 'Приму участие'}).waitFor();
        assert.match(await invitation.innerText(), /Fixture small room[\s\S]+Организатор:/);
        assert.equal(await member.page.getByRole('link', {name: 'Чаты задач', exact: true}).count(), 1);
        await Promise.all([
            member.page.waitForURL('**/local/ustar/home.php#home-meetings'),
            invitation.getByRole('button', {name: 'Приму участие'}).click(),
        ]);
        await invitation.getByText('Принято', {exact: true}).waitFor();
        assert.equal(await invitation.getByRole('button', {name: 'Приму участие'}).count(), 0);
        assert.equal(await invitation.getByRole('button', {name: 'Не смогу'}).isVisible(), false);
        const meetingHref = await invitation.getByRole('link').getAttribute('href');
        await member.page.goto(meetingHref);
        const detail = member.page.locator('.uw-meeting-detail');
        await detail.getByText('Принято', {exact: true}).waitFor();
        assert.equal(await detail.getByRole('button', {name: 'Не смогу'}).isVisible(), false);
        await member.page.goto(base + '/local/ustar/tasks.php?view=meetings');
        const listed = member.page.locator('.uw-meeting-card').filter({hasText: 'New workplace meeting'});
        await listed.getByText('Изменить ответ', {exact: true}).click();
        await Promise.all([
            member.page.waitForURL(url => url.searchParams.get('view') === 'meetings' && !url.searchParams.has('meetingid')),
            listed.getByRole('button', {name: 'Не смогу'}).click(),
        ]);
        await listed.getByText('Отклонено', {exact: true}).waitFor();
        await outsider.page.goto(base + '/local/ustar/home.php');
        assert.equal(await outsider.page.locator('#home-meetings').getByText('New workplace meeting').count(), 0);
        await outsider.page.goto(base + '/local/ustar/tasks.php?view=meetings');
        assert.equal(await outsider.page.locator('.uw-meeting-list').getByText('Private appointment name').count(), 0);

        await member.page.goto(base + '/local/ustar/tasks.php?view=plan');
        const board = member.page.locator('.uw-plan-board');
        await board.getByRole('heading', {name: 'Без плана'}).waitFor();
        await member.page.getByText('Добавить колонку', {exact: true}).click();
        const add = member.page.locator('.uw-plan-create');
        await add.locator('[name=columntitle]').fill('На сегодня');
        const addColumn = add.getByRole('button', {name: 'Добавить', exact: true});
        // At 390px the sticky shell can cover a button scrolled to the viewport edge.
        await addColumn.evaluate(button => button.scrollIntoView({block: 'center', behavior: 'instant'}));
        await addColumn.click();
        const lane = board.getByRole('region', {name: 'На сегодня'});
        const key = await lane.getAttribute('data-board-column');
        const card = board.locator('.uw-board-card').filter({hasText: 'Workplace review fixture'});
        await card.locator('select[name=column]').selectOption(key);
        await card.getByRole('button', {name: 'Переместить'}).click();
        await lane.getByRole('link', {name: 'Workplace review fixture'}).waitFor();
        assert.match(await lane.innerText(), /Назначена/);
        assert.ok(await member.page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 2), 'Phone page should not overflow');
        const minutesUrl = base + '/local/ustar/tasks.php?view=briefing&briefsection=minutes';
        await admin.page.goto(minutesUrl);
        const secondTab = await admin.context.newPage();
        await secondTab.goto(minutesUrl);
        await admin.page.locator('[name=briefminutes]').fill('Согласованный план');
        await Promise.all([
            admin.page.waitForURL(url => url.searchParams.get('saved') === '1'),
            admin.page.getByRole('button', {name: 'Сохранить протокол'}).click(),
        ]);
        await secondTab.locator('[name=briefminutes]').fill('Мои заметки со встречи');
        await secondTab.getByRole('button', {name: 'Сохранить протокол'}).click();
        await secondTab.getByRole('heading', {name: 'Ваша несохранённая версия'}).waitFor();
        assert.equal(await secondTab.locator('textarea[readonly]').inputValue(), 'Мои заметки со встречи');
        assert.equal(await secondTab.locator('[name=briefminutes]').inputValue(), 'Согласованный план');
        await secondTab.close();
        assert.deepEqual(admin.page.errors, []);
        assert.deepEqual(member.page.errors, []);

        const result = {moodle_http: true, browser_task_chat_group_search_plan_meeting: 'ok',
            fixture_history_rows: 700, full_poll: full, delta_poll: delta,
            image_original_bytes: image.length, preview_bytes: previewBytes, download, thumbnail};
        fs.writeFileSync(resultPath, JSON.stringify(result, null, 2) + '\n', {mode: 0o600});
        console.log(JSON.stringify({...result, download: undefined, thumbnail: undefined}));
    } finally {
        await browser.close();
    }
}

main().catch(error => { console.error(error); process.exit(1); });
