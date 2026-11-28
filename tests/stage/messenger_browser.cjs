const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');
const origin = 'http://127.0.0.1:8087';
const fixture = JSON.parse(fs.readFileSync(process.argv[2] || __dirname + '/fixture.json'));
const suffix = Date.now().toString(36);
const original = 'Messenger acceptance original ' + suffix;
const edited = 'Messenger acceptance edited ' + suffix;
const reply = 'Messenger acceptance reply ' + suffix;
const folder = 'Команда ' + suffix;
const url = origin + '/local/ustar/messages.php';
(async () => {
    const browser = await chromium.launch({executablePath: process.env.USTAR_TEST_CHROMIUM || undefined, args: ['--no-sandbox']});
    try {
        async function login(name, viewport) {
            const page = await browser.newPage({viewport, isMobile: viewport.width < 500, hasTouch: viewport.width < 500});
            page.on('pageerror', error => console.error(error));
            await page.goto(origin + '/login/index.php');
            await page.locator('#username').fill(name);
            await page.locator('.toggle-sensitive-wrapper #password').fill('Fixture-Only-Password1!');
            await page.locator('#loginbtn').click();
            await page.waitForURL(address => !address.pathname.endsWith('/login/index.php'));
            return page;
        }
        const desktop = await login('admin', {width: 1440, height: 960});
        await desktop.goto(url + '?conversationid=' + fixture.chat);
        const history = desktop.locator('[data-chat-messages]');
        await history.locator('[data-message-id]').first().waitFor();
        assert.equal(await desktop.locator('[name=find]').isVisible(), false);
        const search = desktop.getByRole('button', {name: 'Поиск в чате', exact: true});
        await search.click();
        assert.equal(await desktop.locator('[name=find]').isVisible(), true);
        await desktop.locator('[name=find]').press('Escape');
        assert.equal(await desktop.locator('[name=find]').isVisible(), false);
        async function send(page, text) {
            await page.locator('textarea[name=message]').fill(text);
            await page.getByRole('button', {name: 'Отправить', exact: true}).click();
            await page.locator('[data-message-text]').getByText(text, {exact: true}).waitFor({timeout: 10000});
        }
        async function menu(page, text, action) {
            const message = page.locator('[data-message-id]').filter({has: page.getByText(text, {exact: true})});
            await message.locator('summary').click();
            await message.getByRole('button', {name: action, exact: true}).click();
            return message;
        }
        await send(desktop, original);
        await menu(desktop, original, 'Изменить');
        await send(desktop, edited);
        assert.equal(await history.getByText(original, {exact: true}).count(), 0);
        await menu(desktop, edited, 'Ответить');
        await send(desktop, reply);
        await desktop.locator('[data-chat-jump]').filter({hasText: edited}).waitFor();
        await menu(desktop, reply, 'Закрепить');
        await desktop.locator('[data-chat-pin]').getByText(reply).waitFor();
        await desktop.getByRole('button', {name: 'Открепить'}).click();
        await desktop.locator('[data-chat-pin]').waitFor({state: 'hidden'});
        const messageId = await history.locator('[data-message-id]').filter({hasText: edited}).first()
            .getAttribute('data-message-id');
        await desktop.goto(url + '?conversationid=' + fixture.chat + '&focus=' + messageId);
        assert.equal(await history.locator('[data-message-id]').count(), 1);
        await history.getByText(edited, {exact: true}).waitFor();
        await history.getByRole('link', {name: /К последним/}).click();


        await desktop.getByText('Папки', {exact:true}).click();
        await desktop.getByLabel('Новая папка').fill(folder);
        await desktop.getByRole('button', {name:'Создать', exact: true}).click();
        await desktop.getByText('В этой папке пока нет чатов.').waitFor();
        await desktop.goto(url + '?conversationid=' + fixture.chat);
        await desktop.locator('summary[aria-label="Папка чата"]').click();
        await desktop.locator('select[name=targetfolder]').selectOption({label:folder});
        await desktop.locator('.u-chat-folder-assignment').getByRole('button', {name:'Сохранить', exact:true}).click();
        await desktop.waitForURL(address => address.searchParams.has('folder'));
        await desktop.locator('.u-chat-tabs a[aria-current="page"]').getByText(folder, {exact:true}).waitFor();
        assert.equal(await desktop.locator('.u-conversation-row').count(), 1);

        await desktop.locator('summary[aria-label="Участники"]').click();
        const avatar = await desktop.evaluate(() => {
            const canvas = document.createElement('canvas');
            canvas.width = 96;
            canvas.height = 96;
            const draw = canvas.getContext('2d');
            draw.fillStyle = '#155978';
            draw.fillRect(0, 0, 96, 96);
            return canvas.toDataURL('image/png').split(',')[1];
        });
        await desktop.locator('[name=avatar]').setInputFiles({
            name: 'group.png', mimeType: 'image/png', buffer: Buffer.from(avatar, 'base64'),
        });
        await desktop.getByRole('button', {name: 'Сохранить аватар'}).click();
        const avatarImage = desktop.locator('.u-chat-thread-avatar img');
        await avatarImage.waitFor();
        const avatarUrl = await avatarImage.getAttribute('src');
        assert.equal((await desktop.request.get(avatarUrl)).status(), 200);
        const outsider = await login('work_outsider', {width: 1100, height: 850});
        assert.equal((await outsider.request.get(avatarUrl)).status(), 404);

        const mobile = await login('work_member', {width: 390, height: 844});
        await mobile.goto(url + '?taskid=' + fixture.task);
        const tasklink = mobile.getByRole('link', {name: 'К задаче', exact: true});
        await tasklink.waitFor();
        assert.equal(await tasklink.isVisible(), true);
        for (let i = 0; i < 11; i++) await send(mobile, 'Mobile history ' + suffix + ' ' + i);
        const thread = mobile.locator('[data-chat-messages]');
        const scroll = await thread.evaluate(node => {
            const before = node.scrollTop;
            node.scrollTop = 0;
            return {before, after:node.scrollTop, height:node.clientHeight, content:node.scrollHeight};
        });
        assert.ok(scroll.before > 0 && scroll.after === 0 && scroll.content > scroll.height);
        const bottom = await mobile.locator('[data-chat-compose]').evaluate(node => node.getBoundingClientRect().bottom);
        assert.ok(bottom < 844);
        await tasklink.click();
        assert.ok(mobile.url().includes('/tasks.php?taskid='));
        console.log('MESSENGER_BROWSERS_OK desktop+390 search edit reply pin focus folder avatar task-link scroll');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
