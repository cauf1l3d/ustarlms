const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');

const fixture = JSON.parse(fs.readFileSync(process.argv[2]));
const origin = 'http://127.0.0.1:8087';
const base = origin + '/local/ustar/';
const stamp = Date.now().toString(36);
const errors = [];

async function login(browser, user, width) {
    const page = await browser.newPage({viewport: {width, height: 820}, isMobile: width < 500, hasTouch: width < 500});
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(origin + '/login/index.php');
    await page.locator('#username').fill(user);
    await page.locator('.toggle-sensitive-wrapper #password').fill('Fixture-Only-Password1!');
    await page.locator('#loginbtn').click();
    await page.waitForURL(url => url.pathname !== '/login/index.php');
    return page;
}

async function checkChannelDialog(page, width) {
    const editor = page.locator('#ustar-channel-editor');
    await editor.locator('input[name="name"]').waitFor();
    assert.ok(await editor.evaluate(dialog => dialog.matches(':modal')));
    const bounds = await editor.boundingBox();
    assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width + 1, JSON.stringify(bounds));
    assert.ok(bounds.y >= 0 && bounds.y + bounds.height <= page.viewportSize().height + 1, JSON.stringify(bounds));
    const layout = await editor.evaluate(dialog => {
        const close = dialog.querySelector('[data-channel-close]').getBoundingClientRect();
        const scroll = dialog.querySelector('[data-channel-content]');
        return {close: close.width, overflow: scroll.scrollWidth - scroll.clientWidth};
    });
    assert.ok(layout.close >= 44 && layout.overflow <= 1, JSON.stringify(layout));
    return editor;
}

(async () => {
    const browser = await chromium.launch({executablePath: process.env.USTAR_TEST_CHROMIUM || undefined, args: ['--no-sandbox']});
    try {
        const admin = await login(browser, 'admin', 1440);
        const phone = await login(browser, 'work_member', 390);
        await admin.goto(base + 'home.php');
        assert.deepEqual(await admin.locator('.u-rail__group .u-navitem__label').allTextContents()
            .then(labels => labels.slice(0, 3).map(text => text.trim())), ['Главная', 'Мессенджер', 'Календарь']);
        await admin.locator('.u-rail__group').getByText('Календарь', {exact: true}).click();
        assert.equal(await admin.locator('.u-rail__group [aria-current="page"]').innerText().then(text => text.trim()), 'Календарь');

        await admin.goto(base + 'messages.php?channels=1');
        const create = admin.locator('[data-chat-create]');
        await create.locator('summary').click();
        await create.locator('input[name="name"]').fill('Channel ' + stamp);
        await create.getByRole('button', {name: 'Создать закрытый канал'}).click();
        await admin.waitForURL(/channelsettings=1/);
        let editor = await checkChannelDialog(admin, 1440);
        const settingsURL = admin.url();
        const channel = new URL(settingsURL).searchParams.get('conversationid');
        assert.ok(channel);
        await editor.locator('input[name="name"]').fill('Announcement ' + stamp);
        await editor.getByRole('button', {name: 'Сохранить название'}).click();
        await editor.getByText('Название сохранено.', {exact: true}).waitFor();
        assert.equal(await admin.locator('.u-chat-thread-title h2').innerText(), 'Announcement ' + stamp);
        await editor.locator('[data-chat-person-search]').fill('Work Member');
        await editor.getByRole('button', {name: 'Work Member', exact: true}).click();
        await editor.getByRole('button', {name: 'Добавить выбранных'}).click();
        await editor.getByText('Добавлено участников: 1', {exact: true}).waitFor();
        await editor.locator('[name="confirmbulk"]').check();
        await editor.getByRole('button', {name: 'Добавить всех сотрудников'}).click();
        await editor.getByText('Добавлено участников: 2', {exact: true}).waitFor();
        assert.equal(await editor.locator('.u-channel-member').count(), 4);
        await editor.locator('#ustar-role-' + fixture.colleague).selectOption('channeledit');
        await editor.locator('.u-channel-member').filter({hasText: 'Work Colleague'}).getByRole('button', {name: 'Применить'}).click();
        await editor.getByText('Роль участника сохранена.', {exact: true}).waitFor();
        assert.equal(admin.url(), settingsURL);
        await editor.getByRole('button', {name: 'Закрыть настройки канала'}).click();
        await editor.waitFor({state: 'hidden'});
        await admin.waitForFunction(() => document.activeElement === document.querySelector('[data-channel-open]'));
        await admin.setViewportSize({width: 320, height: 600});
        await admin.evaluate(() => {
            localStorage.setItem('ustar-theme', 'dark');
            document.documentElement.dataset.ustarTheme = 'dark';
        });
        await admin.locator('[data-channel-open]').click();
        editor = await checkChannelDialog(admin, 320);
        await editor.locator('[data-chat-person-search]').scrollIntoViewIfNeeded();
        assert.ok(await editor.locator('[data-chat-person-search]').evaluate(input => {
            const rect = input.getBoundingClientRect();
            return document.elementFromPoint(rect.left + 20, rect.top + rect.height / 2) === input;
        }));
        await editor.getByRole('button', {name: 'Закрыть настройки канала'}).click();

        await phone.goto(base + 'home.php');
        await phone.locator('.u-bottomnav').getByRole('link', {name: 'Сообщения'}).waitFor();
        await phone.locator('[data-mobile-menu-open]').click();
        assert.deepEqual(await phone.locator('#u-mobile-menu nav').first().locator('a > span:first-of-type')
            .allTextContents().then(labels => labels.slice(0, 3)), ['Главная', 'Мессенджер', 'Календарь']);
        await phone.locator('[data-mobile-menu-close]').click();
        const sent = 'Channel preview ' + stamp;
        const composer = admin.locator('[data-chat-compose]');
        await composer.locator('textarea').fill(sent);
        await composer.getByRole('button', {name: 'Отправить', exact: true}).click();
        const card = phone.locator('.u-attention-card').filter({hasText: sent});
        await card.waitFor({timeout: 24000});
        const mobileBadge = phone.locator('.u-bottomnav a[data-attention-count="messages"] [data-attention-badge]');
        assert.ok(Number(await mobileBadge.innerText()) > 0);
        assert.match(await card.locator('a').getAttribute('href'), new RegExp('conversationid=' + channel));
        await card.locator('a').click();
        await phone.locator('[data-message-id]').filter({hasText: sent}).waitFor();
        assert.equal(await phone.locator('[data-channel-open]').count(), 0);
        await phone.goto(base + 'messages.php?conversationid=' + fixture.chat);
        assert.equal(await phone.locator('.u-conversation-row .u-chat-presence').count(), 0);
        assert.equal(await phone.locator('.u-chat-thread-title [data-chat-presence]').count(), 1);

        await phone.goto(base + 'home.php');
        await admin.setViewportSize({width: 1440, height: 900});
        const date = new Date(Date.parse(fixture.date + 'T00:00:00Z') + 15 * 86400000).toISOString().slice(0, 10);
        await admin.goto(base + 'tasks.php?view=meetings&meetingsection=edit&meetingdate=' + date);
        const meeting = admin.locator('form').filter({has: admin.locator('input[name="meetingtitle"]')});
        const meetingTitle = 'Attention meeting ' + stamp;
        await meeting.locator('input[name="meetingtitle"]').fill(meetingTitle);
        await meeting.locator('input[name="starttime"]').fill(date + 'T16:45');
        await meeting.locator('input[name="endtime"]').fill(date + 'T17:15');
        await meeting.locator(".uw-invite summary").click();
        await meeting.locator('input[name="participants[]"][value="' + fixture.member + '"]').check();
        await meeting.getByRole('button', {name: 'Создать встречу', exact: true}).click();
        const invitation = phone.locator('.u-attention-card').filter({hasText: meetingTitle});
        await invitation.waitFor({timeout: 24000});
        assert.match(await invitation.innerText(), /Приглашение на встречу/);
        await invitation.getByRole('button', {name: 'Скрыть уведомление'}).click();
        await invitation.waitFor({state: 'detached'});

        await admin.goto(base + 'tasks.php?form=create&newdue=' + date);
        const form = admin.locator('#uw-editor');
        await form.locator('[data-assignment-picker] select[name="assigneeid"]').selectOption(String(fixture.member));
        const taskTitle = 'Attention task ' + stamp;
        await form.locator('input[name="title"]').fill(taskTitle);
        await form.getByRole('button', {name: 'Назначить задачу', exact: true}).click();
        const task = phone.locator('.u-attention-card').filter({hasText: taskTitle});
        await task.waitFor({timeout: 24000});
        const taskBadge = phone.locator('.u-bottomnav button[data-attention-count="tasks"] [data-attention-badge]');
        const before = Number(await taskBadge.innerText());
        assert.ok(before > 0);
        await task.locator('a').click();
        await phone.locator('#uw-detail h2').filter({hasText: taskTitle}).waitFor();
        await phone.waitForFunction(count => Number(document.querySelector(
            '.u-bottomnav button[data-attention-count="tasks"] [data-attention-badge]').textContent) < count, before);
        assert.deepEqual(errors, []);
        console.log('WORKPLACE_ATTENTION_BROWSER=OK desktop=1440 mobile=320,390');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
