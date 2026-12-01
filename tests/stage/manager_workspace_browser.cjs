const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const origin = 'http://127.0.0.1:8087';
(async () => {
    const browser = await chromium.launch({executablePath: process.env.USTAR_TEST_CHROMIUM, args: ['--no-sandbox']});
    async function login(name) {
        const page = await browser.newPage({viewport:{width:1380,height:940}});
        await page.goto(origin + '/login/index.php');
        await page.locator('#username').fill(name);
        await page.locator('#password').fill('Fixture-Only-Password1!');
        await page.locator('#loginbtn').click();
        await page.waitForURL(u => !u.pathname.endsWith('/login/index.php'));
        return page;
    }
    try {
        for (const [name, dept] of [['manager_ready','retail'], ['manager_promoted','opt']]) {
            const page = await login(name);
            await page.goto(origin + '/local/ustar/team.php');
            const nav = page.locator('.u-rail');
            const home = nav.locator('a[title="Главная"]');
            assert.equal(await home.count(), 1);
            assert.equal(new URL(await home.getAttribute('href')).pathname, '/local/ustar/home.php');
            assert.equal(await nav.locator('a[title="Моя команда"]').count(), 1);
            for (const action of ['Заявки на персонал', 'Назначить повторный курс', 'Согласовать переход по грейду']) {
                await page.getByRole('link',{name:action,exact:true}).waitFor();
            }
            await home.click();
            assert.equal(new URL(page.url()).pathname, '/local/ustar/home.php');
            if (name === 'manager_promoted') {
                const team = page.locator('.u-rail a[title="Моя команда"]');
                assert.equal(await team.count(), 1);
            }
            await page.goto(origin + '/local/ustar/tasks.php?view=briefing&briefsection=report');
            const section = page.locator('.uw-brief-section');
            await section.getByText('Fixture report ' + dept, {exact:true}).waitFor();
            assert.equal(await section.getByText('Fixture report ' + (dept==='retail'?'opt':'retail'), {exact:true}).count(), 0);
            await section.locator('textarea[name="briefanswer_summary"]').fill('Fixture only');
            await section.getByRole('button',{name:'Сохранить черновик'}).click();
            await section.getByText('Черновик',{exact:true}).waitFor();
        }
        const employee = await login('retail_worker');
        await employee.goto(origin + '/local/ustar/team.php');
        assert.equal(await employee.locator('.u-rail a[title="Главная"]').count(), 1);
        assert.equal(await employee.getByRole('link',{name:'Заявки на персонал',exact:true}).count(), 0);
        await employee.goto(origin + '/local/ustar/tasks.php?view=briefing&briefsection=report');
        assert.equal(await employee.getByRole('button',{name:'Отправить отчёт'}).count(), 0);
        console.log('MANAGER_HOME_BRIEFING_TEAM_BROWSER=OK');
    } finally { await browser.close(); }
})().catch(err => {console.error(err); process.exitCode = 1;});
