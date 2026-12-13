const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');

const fixture = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:8087';
const url = origin + '/local/ustar/messages.php';
const group = url + '?conversationid=' + fixture.chat;
const stamp = Date.now().toString(36);

(async () => {
    const browser = await chromium.launch({executablePath: process.env.USTAR_TEST_CHROMIUM || undefined, args: ['--no-sandbox']});
    const errors = [];
    try {
        const login = async (name, width) => {
            const page = await browser.newPage({viewport: {width, height: 840}, hasTouch: width < 500});
            page.setDefaultTimeout(12000);
            page.on('pageerror', error => errors.push(error.message));
            await page.goto(origin + '/login/index.php');
            await page.locator('#username').fill(name);
            await page.locator('.toggle-sensitive-wrapper #password').fill('Fixture-Only-Password1!');
            await page.locator('#loginbtn').click();
            await page.waitForURL(address => !address.pathname.endsWith('/login/index.php'));
            return page;
        };
        async function assertToolbar(page, width) {
            await page.evaluate(() => document.fonts.ready);
            const toolbar = page.locator('.u-chat-list-toolbar');
            const controls = [toolbar.getByRole('link', {name: 'Диалоги'}), toolbar.getByRole('link', {name: 'Чаты задач'}),
                toolbar.getByRole('link', {name: 'Каналы'}),
                toolbar.getByLabel('Папки', {exact: true}), toolbar.getByRole('button', {name: 'Поиск по чатам'})];
            const create = toolbar.getByLabel('Создать групповой чат');
            if (await create.isVisible()) controls.push(create);
            const boxes = await Promise.all(controls.map(control => control.boundingBox()));
            assert.ok(boxes.every(box => box && box.x >= 0 && box.x + box.width <= width));
            assert.ok(boxes.every(box => Math.abs(box.y + box.height / 2 - boxes[0].y - boxes[0].height / 2) <= 3));
            assert.ok(boxes.slice(1).every((box, index) => box.x + 0.5 >= boxes[index].x + boxes[index].width),
                JSON.stringify({width, boxes}));
        }
        const sender = await login('admin', 1260);
        await sender.goto(group);
        await sender.setViewportSize({width: 820, height: 840});
        await assertToolbar(sender, 820);
        await sender.setViewportSize({width: 1260, height: 840});
        const stylesheet = await sender.locator('link[rel=stylesheet][href*="/styles/workchat.css?v="]').getAttribute('href');
        const script = await sender.locator('script[src*="/messages.js?v="]').getAttribute('src');
        assert.equal(new URL(stylesheet, origin).searchParams.get('v'), new URL(script, origin).searchParams.get('v'));
        const composer = sender.locator('textarea[name=message]');
        const searchToggle = sender.getByRole('button', {name: 'Поиск по чатам'});
        const search = sender.getByRole('searchbox', {name: /Имя.*должность.*группа/});
        assert.equal(await search.isVisible(), false);
        await searchToggle.click();
        await search.fill('продавец консультант');
        const results = sender.locator('[data-chat-search-results]');
        await results.getByRole('button', {name: /Work Member.*Продавец/}).waitFor();
        assert.equal(sender.url(), group);
        await search.fill('Archive pilot');
        await results.getByRole('link', {name: /Archive pilot group/}).waitFor();
        await search.press('Escape');
        assert.equal(await results.isVisible(), false);
        assert.equal(await searchToggle.evaluate(button => button === document.activeElement), true);
        const text = 'Composer regression ' + stamp;
        await composer.fill(text);
        await composer.press('Shift+Enter');
        assert.equal(await composer.inputValue(), text + '\n');
        await composer.dispatchEvent('keydown', {key: 'Enter', isComposing: true});
        assert.equal(await composer.inputValue(), text + '\n');
        await composer.press('Enter');
        const sent = sender.locator('.u-message-bubble').filter({hasText: text});
        await sent.waitFor();
        const shape = await sent.evaluate(bubble => {
            const css = getComputedStyle(bubble);
            return {width: bubble.clientWidth, radii: [css.borderTopLeftRadius, css.borderTopRightRadius,
                css.borderBottomRightRadius, css.borderBottomLeftRadius]};
        });
        assert.ok(shape.width < 400);
        assert.equal(new Set(shape.radii).size, 1);
        const id = await sent.getAttribute('data-message-id');
        const receipt = sent.locator('[data-chat-receipt]');
        assert.match(await receipt.getAttribute('aria-label'), /Отправлено/);
        assert.equal(await sent.locator('time').count(), 0);

        const reader = await login('work_member', 390);
        await reader.goto(group);
        await reader.locator('[data-chat-messages]').getByText(text, {exact: true}).waitFor();
        await reader.getByRole('link', {name: 'Назад к списку чатов'}).click();
        await assertToolbar(reader, 390);
        await reader.setViewportSize({width: 320, height: 840});
        await assertToolbar(reader, 320);
        await reader.setViewportSize({width: 390, height: 840});
        await reader.goto(group);
        await reader.locator('[data-chat-messages]').getByText(text, {exact: true}).waitFor();
        await sent.locator('[data-chat-receipt].is-read').waitFor();
        await receipt.hover();
        await sender.locator('.u-chat-receipt-hover li').first().waitFor();
        await receipt.click();
        const info = sender.getByRole('dialog', {name: 'Сведения о сообщении'});
        await info.locator('li').first().waitFor();
        assert.match(await info.locator('li').first().textContent(), /\d{1,2}\.\d{1,2}\.\d{4} \d{2}:\d{2}/);
        await info.getByRole('button', {name: 'Закрыть'}).click();
        const unauthorized = await reader.evaluate(async ({id, chat}) => {
            const root = document.querySelector('[data-chat-root]');
            const response = await fetch(root.dataset.api, {method: 'POST', body: new URLSearchParams({
                action: 'receipt', messageid: id, conversationid: chat, sesskey: root.dataset.sesskey,
            })});
            return response.status;
        }, {id, chat: fixture.chat});
        assert.equal(unauthorized, 403);
        assert.equal(await reader.locator('.u-chat-compose-line').evaluate(line => {
            const area = line.querySelector('textarea').getBoundingClientRect();
            return [...line.children].every(el => Math.abs(el.getBoundingClientRect().bottom - area.bottom) <= 2);
        }), true);
        assert.equal(await reader.evaluate(() => document.documentElement.scrollWidth > innerWidth + 2), false);

        const draft = 'Черновик ' + stamp;
        await composer.fill(draft);
        await sender.getByRole('button', {name: 'Закрепить чат в списке'}).click();
        const firstRow = sender.locator('.u-conversation-row').first();
        await firstRow.and(sender.locator('[data-conversation-id="' + fixture.chat + '"]')).locator('[aria-label="Закреплён"]').waitFor();
        assert.equal(await firstRow.getAttribute('data-conversation-id'), String(fixture.chat));
        assert.equal(await composer.inputValue(), draft);
        await composer.fill('');
        await reader.reload();
        assert.equal(await reader.locator('.u-conversation-row.is-pinned').count(), 0);
        await sender.getByRole('button', {name: 'Открепить чат'}).click();

        const image = await sender.evaluate(() => {
            const canvas = document.createElement('canvas');
            canvas.width = 384;
            canvas.height = 128;
            const context = canvas.getContext('2d');
            context.fillStyle = '#ff0000';
            context.fillRect(0, 0, 128, 128);
            context.fillStyle = '#00ff00';
            context.fillRect(128, 0, 128, 128);
            context.fillStyle = '#0000ff';
            context.fillRect(256, 0, 128, 128);
            context.fillStyle = '#' + Date.now().toString(16).slice(-6);
            context.fillRect(380, 0, 4, 4);
            return canvas.toDataURL().split(',')[1];
        });
        const file = {name: 'test-photo.png', mimeType: 'image/png', buffer: Buffer.from(image, 'base64')};
        await sender.locator('input[name="attachments[]"]').setInputFiles(file);
        await composer.press('Enter');
        const attachment = sender.locator('[data-chat-media][data-photo]').last();
        await attachment.waitFor();
        assert.equal(await attachment.textContent().then(value => value.trim()), '');
        await sender.locator('[data-chat-compose] button[type=submit]:enabled').waitFor();
        await attachment.click();
        const viewer = sender.getByRole('dialog', {name: 'Просмотр вложения'});
        await viewer.getByRole('heading', {name: file.name}).waitFor();
        await viewer.locator('img').waitFor();
        assert.equal(await viewer.getByRole('link', {name: 'Скачать'}).count(), 1);
        assert.equal(sender.context().pages().length, 1);
        await sender.keyboard.press('Escape');
        await viewer.waitFor({state: 'hidden'});

        await sender.locator('summary[aria-label="Участники"]').click();
        await sender.locator('input[name=avatar]').setInputFiles(file);
        const crop = sender.locator('[data-avatar-crop]');
        await crop.waitFor();
        await crop.locator('[data-avatar-x]').evaluate(input => {
            input.value = '100';
            input.dispatchEvent(new Event('input', {bubbles: true}));
        });
        const previousAvatar = await sender.evaluate(() => document.querySelector('.u-chat-thread-avatar img')?.getAttribute('src') || null);
        await sender.getByRole('button', {name: 'Сохранить аватар'}).click();
        await sender.waitForFunction(previous => {
            const img = document.querySelector('.u-chat-thread-avatar img');
            return img && img.getAttribute('src') !== previous;
        }, previousAvatar);
        const avatar = sender.locator('.u-chat-thread-avatar img');
        await avatar.waitFor();
        const color = await avatar.evaluate(async img => {
            await img.decode();
            const canvas = document.createElement('canvas');
            const context = canvas.getContext('2d');
            context.drawImage(img, 0, 0);
            return [img.naturalWidth, img.naturalHeight, ...context.getImageData(64, 64, 1, 1).data];
        });
        assert.deepEqual(color, [128, 128, 0, 0, 255, 255]);
        // Position names come from assignments and reload cleanly with personal pins.
        await searchToggle.click();
        await search.fill('Work Member');
        await sender.getByRole('button', {name: 'Work Member'}).click();
        const direct = sender.url();
        await composer.fill('Personal conversation ' + stamp);
        await composer.press('Enter');
        await sender.locator('.u-message-bubble').getByText('Personal conversation ' + stamp).waitFor();
        await sender.getByRole('button', {name: 'Закрепить чат в списке'}).click();
        await firstRow.and(sender.locator('[href="' + direct + '"]')).locator('[aria-label="Закреплён"]').waitFor();
        assert.equal(await firstRow.getAttribute('href'), direct);
        assert.match(await firstRow.locator('.u-chat-position').textContent(), /\S/);
        assert.ok((await firstRow.locator('time').boundingBox()).y > (await firstRow.locator('.u-chat-position').boundingBox()).y);

        await sender.context().grantPermissions(['clipboard-read', 'clipboard-write'], {origin});
        await sender.evaluate(async base64 => {
            const bytes = Uint8Array.from(atob(base64), char => char.charCodeAt(0));
            const png = new Blob([bytes], {type: 'image/png'});
            await navigator.clipboard.write([new ClipboardItem({'image/png': png})]);
        }, image);
        await composer.press('Control+v');
        await composer.press('Control+v');
        const previews = sender.locator('[data-chat-uploads] img');
        await previews.nth(1).waitFor();
        assert.equal(await composer.inputValue(), '');
        const previousMessage = await sender.locator('[data-message-id]').last().getAttribute('data-message-id');
        await composer.press('Enter');
        const gallery = sender.locator('.u-chat-media-only').and(sender.locator('[data-message-id]').last());
        await sender.waitForFunction(previous => document.querySelector('[data-chat-items]')?.lastElementChild
            ?.getAttribute('data-message-id') !== previous, previousMessage);
        await gallery.locator('img').nth(1).waitFor();
        assert.equal(await gallery.locator('[data-message-text]').count(), 0);
        assert.equal(await gallery.locator('[data-chat-media]').count(), 2);
        assert.equal(await gallery.locator('[data-chat-media]').first().getAttribute('data-name'), 'Из буфера.png');
        assert.equal(await gallery.locator('[data-chat-media]').last().getAttribute('data-name'), 'Из буфера (2).png');
        assert.equal(await gallery.evaluate(bubble => {
            const attachments = bubble.querySelector('.u-chat-attachments');
            return bubble.clientWidth - attachments.clientWidth <= 10
                && [...attachments.querySelectorAll('img')].every(img =>
                    Math.abs(img.getBoundingClientRect().width - img.parentElement.getBoundingClientRect().width) <= 1);
        }), true);

        await sender.locator('[data-chat-compose] button[type=submit]:enabled').waitFor();
        const documentName = 'Смета-' + stamp + '.txt';
        await sender.locator('input[name="attachments[]"]').setInputFiles({
            name: documentName, mimeType: 'text/plain', buffer: Buffer.from('Fixture document'),
        });
        await composer.press('Enter');
        await sender.locator('[data-chat-items] [data-chat-media]').filter({hasText: documentName}).waitFor();
        const api = '**/messages_api.php';
        await sender.route(api, route => route.abort());
        await sender.locator('.u-chat-connection').waitFor();
        await sender.unroute(api);
        await sender.evaluate(() => window.dispatchEvent(new Event('online')));
        await sender.locator('.u-chat-connection').waitFor({state: 'hidden'});
        const task = url + '?taskchats=1&taskid=' + fixture.task;
        await sender.goto(task);
        await composer.fill('Pinned discussion ' + stamp);
        await composer.press('Enter');
        await sender.locator('.u-message-bubble').getByText('Pinned discussion ' + stamp).waitFor();
        await sender.getByRole('button', {name: 'Закрепить чат в списке'}).click();
        await firstRow.and(sender.locator('[data-chat-task-id="' + fixture.task + '"]')).locator('[aria-label="Закреплён"]').waitFor();
        assert.equal(await firstRow.getAttribute('data-chat-task-id'), String(fixture.task));
        assert.deepEqual(errors, []);
        console.log('MESSENGER_POLISH_BROWSER=OK');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
