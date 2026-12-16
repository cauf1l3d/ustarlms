const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');
const origin = 'http://127.0.0.1:8087';
const fixture = JSON.parse(fs.readFileSync(process.argv[2] || __dirname + '/fixture.json'));
const suffix = Date.now().toString(36);
const original = 'Messenger acceptance original ' + suffix;
let edited = 'Messenger acceptance edited ' + suffix;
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
        async function assertFlush(page) {
            await page.locator('.u-messenger').waitFor();
            assert.equal(await page.locator('.u-topbar').isVisible(), false);
            const gap = await page.evaluate(() => document.querySelector('.u-messenger').getBoundingClientRect().top -
                document.querySelector('.u-topbar').getBoundingClientRect().bottom);
            assert.ok(Math.abs(gap) <= 1, `Messenger gap below the topbar: ${gap}px`);
            assert.equal(await page.locator('.u-chat-page-head').count(), 0);
        }
        const desktop = await login('admin', {width: 1440, height: 960});
        const groupUrl = url + '?conversationid=' + fixture.chat;
        await desktop.goto(url + '?folder=' + fixture.numericFolder);
        const tabs = desktop.getByRole('navigation', {name: 'Папки чатов'});
        await tabs.getByRole('link', {name: 'Календарь команды', exact: true}).waitFor();
        assert.equal(await tabs.locator('a[aria-current="page"]').innerText(), 'Календарь команды');
        await desktop.goto(groupUrl);
        const history = desktop.locator('[data-chat-messages]');
        await history.locator('[data-message-id]').first().waitFor();
        await assertFlush(desktop);
        const railToggle = desktop.locator('#u-rail-toggle');
        await railToggle.and(desktop.locator(':enabled')).waitFor();
        const initialRailState = await railToggle.getAttribute('aria-pressed');
        for (let i = 0; i < 2; ++i) {
            await railToggle.click();
            const expected = i === 0 ? String(initialRailState !== 'true') : initialRailState;
            assert.equal(await railToggle.getAttribute('aria-pressed'), expected);
            await desktop.locator('.u-rail').evaluate(async rail => {
                rail.getBoundingClientRect();
                await Promise.allSettled(rail.getAnimations().map(animation => animation.finished));
            });
            const gap = await desktop.evaluate(() =>
                document.querySelector('.u-messenger').getBoundingClientRect().left -
                document.querySelector('.u-rail').getBoundingClientRect().right);
            assert.ok(Math.abs(gap) <= 1, `Messenger gap beside the rail: ${gap}px`);
        }
        const list = desktop.getByRole('complementary', {name: 'Список чатов'});
        assert.equal(await list.getByRole('link', {name: 'Чаты задач'}).locator('svg').count(), 1);
        const showChats = desktop.locator('[data-chat-sidebar-toggle]');
        const input = desktop.locator('textarea[name=message]');
        const width = (await history.boundingBox()).width;
        const composerHeight = (await input.boundingBox()).height;
        await input.fill('Первая строка\nВторая строка\nТретья строка');
        await input.evaluate(async area => {
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        });
        assert.ok((await input.boundingBox()).height > composerHeight);
        await input.fill('Черновик');
        await showChats.click();
        assert.equal(await showChats.getAttribute('aria-expanded'), 'false');
        assert.equal(await list.isVisible(), false);
        assert.ok((await history.boundingBox()).width > width);
        assert.equal(await input.inputValue(), 'Черновик');
        await desktop.reload();
        await desktop.getByRole('button', {name: 'Показать список чатов'}).waitFor();
        assert.equal(await list.isVisible(), false);
        await desktop.goto(url);
        await list.waitFor();
        await desktop.goto(groupUrl);
        await desktop.getByRole('button', {name: 'Показать список чатов'}).click();
        await list.waitFor();
        const emoji = desktop.getByRole('button', {name: 'Эмодзи', exact: true});
        await emoji.click();
        await desktop.getByRole('button', {name: 'Улыбка', exact: true}).press('Escape');
        assert.equal(await emoji.getAttribute('aria-expanded'), 'false');
        assert.equal(await emoji.evaluate(element => element === document.activeElement), true);
        const thumbsUp = 'До 👍 после ' + suffix;
        await input.fill('До замена после ' + suffix);
        await input.evaluate(element => element.setSelectionRange(3, 9));
        await emoji.click();
        await desktop.getByRole('button', {name: 'Палец вверх', exact: true}).click();
        assert.equal(await input.inputValue(), thumbsUp);
        assert.equal(await input.evaluate(element => element === document.activeElement && element.selectionStart === 5), true);
        await desktop.getByRole('button', {name: 'Отправить', exact: true}).click();
        const message = history.locator('[data-message-id]').filter({hasText: thumbsUp});
        await message.locator('[data-reaction-picker] summary').click();
        await message.locator('[data-reaction-picker] [data-reaction="🔥"]').click();
        const reaction = message.locator('[data-chat-reactions] [data-reaction="🔥"][aria-pressed="true"]');
        await reaction.click();
        await reaction.waitFor({state: 'detached'});
        await desktop.getByRole('button', {name: 'Выключить уведомления чата', exact: true}).click();
        await desktop.getByRole('button', {name: 'Включить уведомления чата', exact: true}).click();
        await desktop.getByRole('button', {name: 'Выключить уведомления чата', exact: true}).waitFor();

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
            await message.locator('[data-chat-enhanced] > summary').click();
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
        const source = history.locator('[data-message-id]').filter({has: desktop.locator('[data-message-text]').getByText(edited, {exact: true})});
        await source.locator('[data-chat-enhanced] > summary').click();
        await source.getByRole('button', {name: 'Изменить', exact: true}).click();
        edited += ' v2';
        await send(desktop, edited);
        await history.locator('[data-chat-jump]').filter({hasText: edited}).waitFor();
        const inboxUpdate = desktop.waitForResponse(response => response.request().method() === 'POST'
            && response.url().includes('/messages.php') && response.request().postData()?.includes('action=inbox'));
        await desktop.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        const listDelta = await (await inboxUpdate).json();
        assert.equal(listDelta.ok, true);
        await desktop.locator('[data-chat-inbox] .u-conversation-row').filter({hasText: reply}).first().waitFor();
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
        await desktop.locator('.u-chat-folder-editor > summary').click();
        await desktop.getByLabel('Новая папка').fill(folder);
        await desktop.getByRole('button', {name:'Создать', exact: true}).click();
        await desktop.getByText('В этой папке пока нет чатов.').waitFor();
        await desktop.goto(groupUrl);
        await desktop.locator('summary[aria-label="Папка чата"]').click();
        await desktop.locator('select[name=targetfolder]').selectOption({label:folder});
        await desktop.locator('.u-chat-folder-assignment').getByRole('button', {name:'Сохранить', exact:true}).click();
        await desktop.waitForURL(address => address.searchParams.has('folder'));
        const activeFolder = desktop.locator('.u-chat-folder-links a[aria-current="page"]');
        await activeFolder.getByText(folder, {exact:true}).waitFor();
        assert.equal(await activeFolder.locator('svg').count(), 1);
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
        await Promise.all([
            desktop.waitForNavigation({waitUntil: 'domcontentloaded'}),
            desktop.getByRole('button', {name: 'Сохранить аватар'}).click(),
        ]);
        const avatarImage = desktop.locator('.u-chat-thread-avatar img');
        await avatarImage.waitFor();
        const avatarUrl = await avatarImage.getAttribute('src');
        assert.equal((await desktop.request.get(avatarUrl)).status(), 200);
        const outsider = await login('work_outsider', {width: 1100, height: 850});
        assert.equal((await outsider.request.get(avatarUrl)).status(), 404);

        await desktop.goto(url + '?taskchats=1');
        const create = list.locator('summary[aria-label="Создать групповой чат"]');
        await create.click();
        const groupName = 'Messenger toolbar ' + suffix;
        await list.getByLabel('Название группы').fill(groupName);
        await list.getByLabel('Добавить коллег').fill('Work');
        await list.getByRole('button', {name: /Work Colleague/}).click();
        await list.getByLabel('Добавить коллег').fill('Work');
        await list.getByRole('button', {name: /Work Member/}).click();
        await list.getByRole('button', {name: 'Создать чат', exact: true}).click();
        await desktop.getByRole('heading', {name: groupName, exact: true}).waitFor();

        const mobile = await login('work_member', {width: 390, height: 844});
        await mobile.goto(url + '?taskid=' + fixture.task);
        await assertFlush(mobile);
        assert.equal(await mobile.locator('[data-chat-sidebar-toggle]').isVisible(), false);
        assert.equal(await mobile.locator(".u-bottomnav").isVisible(), false);
        await mobile.locator(".u-thread-more > summary").click();
        assert.ok(await mobile.locator("[data-chat-mute] button").isVisible());
        await mobile.keyboard.press("Escape");
        await mobile.getByRole('link', {name: 'Назад к списку чатов'}).click();
        await mobile.getByRole('complementary', {name: 'Список чатов'}).waitFor();
        assert.ok(await mobile.locator(".u-bottomnav").isVisible());
        await assertFlush(mobile);
        await mobile.goto(url + '?taskid=' + fixture.task);
        await desktop.goto(url);
        const direct = await desktop.request.post(url, {form: {action: 'start', userid: String(fixture.member),
            sesskey: await desktop.locator('[data-chat-root]').getAttribute('data-sesskey')}});
        assert.ok(new URL(direct.url()).searchParams.get('conversationid'));
        await desktop.goto(direct.url());
        await mobile.goto(direct.url());
        await send(desktop, 'Live incoming ' + suffix);
        await mobile.locator('[data-message-text]').getByText('Live incoming ' + suffix, {exact:true}).waitFor({timeout: 5000});
        await send(mobile, 'Live return ' + suffix);
        await desktop.locator('[data-message-text]').getByText('Live return ' + suffix, {exact:true}).waitFor({timeout: 5000});
        const mobileHistory = mobile.locator('[data-chat-messages]');
        async function historyGap() {
            return mobileHistory.evaluate(node => node.scrollHeight - node.clientHeight - node.scrollTop);
        }
        // Give the direct conversation enough history to scroll before the viewport shrinks.
        for (let n = 0; n < 6; n++) await send(mobile, 'Mobile viewport ' + suffix + ' ' + n);
        async function waitForLatest() {
            await mobile.waitForFunction(() => {
                const node = document.querySelector('[data-chat-messages]');
                return node.scrollHeight - node.clientHeight - node.scrollTop < 8;
            }, undefined, {timeout: 4000});
        }
        await waitForLatest();
        await mobile.locator('textarea[name=message]').focus();
        await mobile.setViewportSize({width: 390, height: 520});
        await send(desktop, 'After mobile viewport resize ' + suffix);
        const afterResize = mobile.locator('[data-message-text]').getByText('After mobile viewport resize ' + suffix, {exact: true});
        await afterResize.waitFor({timeout: 5000});
        await waitForLatest();
        await mobile.setViewportSize({width: 390, height: 844});

        await mobileHistory.evaluate(node => { node.scrollTop = 0; });
        const toLatest = mobile.locator('[data-chat-latest]');
        await toLatest.waitFor();
        await send(desktop, 'While reading history ' + suffix);
        await mobile.getByRole('button', {name: 'Новые сообщения ↓', exact: true}).waitFor({timeout: 5500});
        assert.ok(await historyGap() > 85, 'Reading earlier messages must not jump to the latest');
        await toLatest.click();
        await waitForLatest();

        // Leave the dialog open while transport fails, then resume on focus without reloading.
        await mobile.evaluate(() => {
            const originalFetch = window.fetch;
            window.fetch = (input, options) => {
                if (options?.body?.get?.('action') === 'poll') {
                    window.fetch = originalFetch;
                    document.body.dataset.testPollFailed = '1';
                    return Promise.reject(new TypeError('Simulated temporary network failure'));
                }
                return originalFetch(input, options);
            };
        });
        await mobile.waitForFunction(() => document.body.dataset.testPollFailed === '1', undefined, {timeout: 5000});
        await mobile.evaluate(() => window.dispatchEvent(new Event('focus')));
        await send(desktop, 'After mobile reconnect ' + suffix);
        await mobile.locator('[data-message-text]').getByText('After mobile reconnect ' + suffix, {exact: true})
            .waitFor({timeout: 6000});
        await mobile.goto(url);
        await send(desktop, 'Mobile inbox preview ' + suffix);
        await mobile.locator('[data-chat-inbox]').getByText('Mobile inbox preview ' + suffix, {exact: true})
            .waitFor({timeout: 8500});

        await mobile.locator('.u-bottomnav').getByRole('link', {name:'Сообщения'}).waitFor();
        await mobile.goto(url + '?taskid=' + fixture.task);
        const tasklink = mobile.getByRole('link', {name: 'К задаче', exact: true});
        await tasklink.waitFor();
        assert.equal(await tasklink.isVisible(), true);
        assert.equal(new URL(await tasklink.getAttribute('href')).hash, '#uw-detail');
        await mobile.getByRole('button', {name: 'Эмодзи', exact: true}).tap();
        await mobile.getByRole('button', {name: 'Рукопожатие', exact: true}).tap();
        assert.equal(await mobile.locator('textarea[name=message]').inputValue(), '🤝');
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
        console.log('MESSENGER_BROWSERS_OK desktop+390 flush sidebar emoji group-create search edit reply pin focus folder avatar task-link scroll live-resize reconnect latest-link inbox');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
