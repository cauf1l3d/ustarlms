const assert = require('node:assert/strict');
const {chromium, devices} = require('playwright');

const origin = 'http://127.0.0.1:8087';
const workplace = origin + '/local/ustar/tasks.php';
const users = {
    creator: process.env.USTAR_CHECKLIST_CREATOR || 'admin',
    worker: process.env.USTAR_CHECKLIST_WORKER || 'work_member',
    executor: process.env.USTAR_CHECKLIST_EXECUTOR || 'work_colleague',
    outsider: process.env.USTAR_CHECKLIST_OUTSIDER || 'work_outsider',
};

async function login(browser, username, options) {
    const page = await browser.newPage(options);
    await page.goto(origin + '/login/index.php');
    await page.locator('#username').fill(username);
    await page.locator('.toggle-sensitive-wrapper #password').fill('Fixture-Only-Password1!');
    await page.locator('#loginbtn').click();
    await page.waitForURL(url => !url.pathname.endsWith('/login/index.php'));
    return page;
}

(async () => {
    const executablePath = process.env.USTAR_TEST_CHROMIUM || undefined;
    const browser = await chromium.launch({executablePath, args: ['--no-sandbox']});
    try {
        const manager = await login(browser, users.creator, {viewport: {width: 1440, height: 940}});
        await manager.goto(workplace + '?form=create');
        const editor = manager.locator('#uw-editor');
        const employees = editor.locator('[data-assignment-picker] select[name=assigneeid]');
        const employeeOption = name => employees.locator('option').filter({hasText: name}).getAttribute('value');
        // The general Workplace fixture displays its synthetic employees by surname.
        const workerId = await employeeOption(process.env.USTAR_CHECKLIST_WORKER_LABEL || 'Member');
        const executorId = await employeeOption(process.env.USTAR_CHECKLIST_EXECUTOR_LABEL || 'Colleague');
        await employees.selectOption(workerId);
        const title = 'Browser checklist items ' + Date.now();
        await editor.locator('input[name=title]').fill(title);
        const checklist = editor.locator('[data-inline-checklist]');
        await checklist.locator(':scope > summary').click();
        const rows = checklist.locator('[data-checklist-item]');

        await checklist.getByRole('button', {name: 'Добавить пункт'}).click();
        await rows.first().locator('input[name="inline_item[]"]').fill('Основной пункт');
        await rows.first().locator('.uw-checklist-settings > summary').click();
        await rows.first().locator('select[name="inline_assignee[]"]').selectOption(executorId);
        await rows.first().locator('input[name="inline_due[]"]').fill('2090-01-08T11:10');
        await rows.first().locator('[data-checklist-files]').setInputFiles({name: 'parent.txt', mimeType: 'text/plain', buffer: Buffer.from('parent only')});

        await checklist.getByRole('button', {name: 'Добавить пункт'}).click();
        await rows.last().locator('input[name="inline_item[]"]').fill('Второй пункт');
        await rows.last().locator('.uw-checklist-settings > summary').click();
        await rows.last().locator('[data-checklist-files]').setInputFiles({name: 'second.txt', mimeType: 'text/plain', buffer: Buffer.from('second only')});

        await rows.first().getByRole('button', {name: 'Подпункт', exact: true}).click();
        const childRow = rows.nth(1);
        await childRow.locator('input[name="inline_item[]"]').fill('Вложенный пункт');
        await childRow.locator('.uw-checklist-settings > summary').click();
        await childRow.locator('select[name="inline_observer[]"]').selectOption(workerId);
        const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0fgAAAAASUVORK5CYII=', 'base64');
        await childRow.locator('[data-checklist-files]').setInputFiles({name: 'child.png', mimeType: 'image/png', buffer: png});
        assert.deepEqual(await checklist.locator('[data-checklist-number]').allTextContents(), ['1', '1.1', '2']);
        const confirmation = manager.waitForEvent('dialog').then(async dialog => {
            assert.match(dialog.message(), /со всеми подпунктами/);
            await dialog.dismiss();
        });
        await Promise.all([confirmation, rows.first().getByRole('button', {name: 'Удалить пункт 1', exact: true}).click()]);
        assert.equal(await rows.count(), 3);
        await editor.getByRole('button', {name: 'Назначить задачу', exact: true}).click();
        await manager.locator('#uw-detail h2').filter({hasText: title}).waitFor();

        const parent = manager.locator('#uw-item-field_1');
        const child = manager.locator('#uw-item-field_2');
        await parent.getByText('Срок: 08.01.2090 11:10', {exact: true}).waitFor();
        await child.getByText(/Наблюдатель:/).waitFor();
        const childUrl = await child.getByRole('link', {name: 'child.png', exact: true}).getAttribute('href');
        assert.deepEqual(await (await manager.request.get(childUrl)).body(), png);
        await manager.locator('#uw-item-field_3').getByRole('link', {name: 'second.txt', exact: true}).waitFor();
        const taskUrl = manager.url();

        await parent.getByRole('link', {name: 'Настроить пункт', exact: true}).click();
        assert.equal(await parent.locator('input[name=itemdue]').inputValue(), '2090-01-08T11:10');
        await parent.locator('input[name=itemdue]').fill('2090-01-07T12:05');
        await parent.getByRole('checkbox', {name: 'Удалить parent.txt', exact: true}).check();
        await parent.locator('input[name="itemattachments[]"]').setInputFiles({name: 'instructions.txt', mimeType: 'text/plain', buffer: Buffer.from('edited')});
        await parent.getByRole('button', {name: 'Сохранить пункт', exact: true}).click();
        await parent.getByRole('link', {name: 'instructions.txt', exact: true}).waitFor();
        assert.equal(await parent.getByRole('link', {name: 'parent.txt', exact: true}).count(), 0);
        assert.equal(await child.getByRole('link', {name: 'child.png', exact: true}).count(), 1);

        const outsider = await login(browser, users.outsider);
        assert.equal((await outsider.request.get(childUrl)).status(), 404);
        const member = await login(browser, users.executor, devices['iPhone 13']);
        await member.goto(taskUrl);
        const myItem = member.locator('#uw-item-field_1');
        assert.equal(await member.getByRole('button', {name: 'Отправить на проверку', exact: true}).count(), 0);
        await myItem.getByRole('button', {name: 'Отметить выполненным', exact: true}).click();
        await myItem.getByText('Выполнено', {exact: true}).waitFor();
        assert.equal(member.url(), taskUrl);
        await myItem.getByRole('button', {name: 'Снять отметку', exact: true}).click();
        await myItem.getByText('Выполнено', {exact: true}).waitFor({state: 'hidden'});
        assert.equal(member.url(), taskUrl);
        console.log('WORKPLACE_CHECKLIST_ITEM_FILES_ROLES_AND_DEADLINES=OK');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
