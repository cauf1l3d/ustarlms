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
        console.log('rail',(await admin.locator('.u-rail__group .u-navitem__label').allTextContents()).slice(0,5));
        await phone.goto(base+'messages.php?conversationid='+fixture.chat);
        assert.equal(await phone.locator('.u-bottomnav').isVisible(),false);
        await phone.locator('.u-thread-more summary').first().click();
        await phone.locator('[data-chat-mute] button').waitFor();
        await phone.keyboard.press('Escape');
        await phone.locator('.u-chat-back').click();
        await phone.locator('.u-bottomnav').waitFor();
        console.log('CHAT_PASS');
        await admin.goto(base+'tasks.php?view=meetings&meetingsection=edit&meetingdate='+fixture.date);
        const picker=admin.locator('.uw-invite').first();
        await picker.locator('summary').click();
        const option=picker.locator('[data-meeting-person]').filter({has:admin.locator('[value="'+fixture.member+'"]')});
        const name=(await option.innerText()).trim();
        await picker.locator('input[type=search]').fill(name.split(' ').reverse().join(' '));
        await option.locator('input').check();
        await admin.keyboard.press('Escape');
        assert.ok((await picker.locator('summary').innerText()).includes(name));
        console.log('PEOPLE_PASS');
        assert.deepEqual(errors,[]);
    } finally {await browser.close();}
})().catch(err=>{console.error(err);process.exitCode=1;});
