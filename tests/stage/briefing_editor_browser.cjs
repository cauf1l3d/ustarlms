const assert = require('node:assert/strict');
const {chromium} = require('playwright');

const origin = 'http://127.0.0.1:8087';
const settings = origin + '/local/ustar/tasks.php?view=briefing&briefsection=settings&briefdept=retail';
const longQuestion = 'Какие операции отдела повлияли на итог недели и какие действия запланированы для снижения потерь и улучшения качества работы?';

(async () => {
    const executablePath = process.env.USTAR_TEST_CHROMIUM || undefined;
    const browser = await chromium.launch({executablePath, args: ['--no-sandbox']});
    const page = await browser.newPage({viewport: {width: 1920, height: 900}});
    try {
        await page.goto(origin + '/login/index.php');
        await page.locator('#username').fill('admin');
        await page.locator('.toggle-sensitive-wrapper #password').fill('Fixture-Only-Password1!');
        await page.locator('#loginbtn').click();
        await page.waitForURL(url => !url.pathname.endsWith('/login/index.php'));
        await page.goto(settings);
        const rows = page.locator('[data-brief-fields] > .uw-brief-field');
        const first = rows.first();
        await first.waitFor();
        await page.getByRole('button', {name: 'Сохранить расписание', exact: true}).waitFor();

        for (const width of [1920, 1280, 768, 390, 320]) {
            await page.setViewportSize({width, height: 900});
            const layout = await first.evaluate(row => {
                const bounds = node => node.getBoundingClientRect();
                const question = bounds(row.querySelector('[name="brief_label[]"]'));
                const type = bounds(row.querySelector('[name="brief_type[]"]'));
                const required = bounds(row.querySelector('[name="brief_required[]"]'));
                const rule = bounds(row.querySelector('.uw-brief-rule'));
                return {
                    row: row.clientWidth,
                    question: question.width,
                    type: type.width,
                    required: required.width,
                    lowerRule: rule.top >= Math.max(question.bottom, type.bottom, required.bottom),
                    overflow: row.scrollWidth > row.clientWidth + 1,
                };
            });
            assert.ok(layout.question >= layout.row * (width < 900 ? 0.8 : 0.27), JSON.stringify({width, layout}));
            assert.ok(layout.type >= 145 && layout.required >= 145, JSON.stringify({width, layout}));
            assert.ok(layout.lowerRule && !layout.overflow, JSON.stringify({width, layout}));
        }

        await page.setViewportSize({width: 390, height: 860});
        const count = await rows.count();
        const add = page.getByRole('button', {name: 'Добавить вопрос', exact: true});
        await add.click();
        const added = rows.last();
        const question = added.getByRole('textbox', {name: 'Вопрос', exact: true});
        assert.equal(await question.evaluate(node => node === document.activeElement), true);
        await question.fill(longQuestion);
        assert.ok(await question.evaluate(node => node.scrollHeight <= node.clientHeight + 1));
        await added.locator('[name="brief_type[]"]').selectOption('number');
        await added.locator('[name="brief_required[]"]').selectOption('1');
        const rule = added.locator('.uw-brief-rule');
        await rule.locator('summary').click();
        await rule.locator('[name="brief_display[]"]').selectOption('keywords');
        assert.ok(await rule.locator('[data-brief-rule="keywords"]').isVisible());
        assert.match(await rule.locator('summary').innerText(), /По ключевым словам/);
        await rule.locator('[name="brief_display[]"]').selectOption('number');
        assert.ok(await rule.locator('[data-brief-rule="number"]').isVisible());
        assert.ok(!await rule.locator('[data-brief-rule="keywords"]').isVisible());
        await rule.locator('[name="brief_tone_increase[]"]').selectOption('amber');
        await added.getByRole('button', {name: 'Переместить вопрос выше'}).click();
        assert.equal(await rows.nth(count - 1).getByRole('textbox', {name: 'Вопрос', exact: true}).inputValue(), longQuestion);
        await add.click();
        await rows.last().getByRole('button', {name: 'Удалить вопрос', exact: true}).click();
        assert.equal(await rows.count(), count + 1);
        await Promise.all([
            page.waitForURL(url => url.searchParams.get('saved') === '1'),
            page.getByRole('button', {name: 'Сохранить форму', exact: true}).click(),
        ]);
        const saved = rows.nth(count - 1);
        assert.equal(await saved.getByRole('textbox', {name: 'Вопрос', exact: true}).inputValue(), longQuestion);
        assert.equal(await saved.locator('[name="brief_type[]"]').inputValue(), 'number');
        assert.equal(await saved.locator('[name="brief_required[]"]').inputValue(), '1');
        assert.equal(await saved.locator('[name="brief_display[]"]').inputValue(), 'number');
        assert.equal(await saved.locator('[name="brief_tone_increase[]"]').inputValue(), 'amber');
        console.log('BRIEFING_EDITOR_LAYOUT_AND_SAVE=OK');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
