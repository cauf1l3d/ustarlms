'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium, expect} = require('playwright/test');

const base = 'http://127.0.0.1:8087';
const feedPath = '/local/ustar/feed.php';
const filteredFeed = base + feedPath + '?filter=academy';
const feedFixture = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const workplace = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));

async function login(page, username) {
    await page.goto(base + '/login/index.php');
    await page.locator('#username').fill(username);
    await page.locator('.toggle-sensitive-wrapper #password').fill('Fixture-Only-Password1!');
    await Promise.all([
        page.waitForURL(url => !url.pathname.endsWith('/login/index.php')),
        page.locator('#loginbtn').click(),
    ]);
}

async function checkInlineActions(page) {
    await page.goto(filteredFeed);
    const root = page.locator('[data-feed-url]');
    const cards = root.locator('.u-feed__post');
    const card = root.locator('#post-' + feedFixture.post);
    const errors = [];
    let navigations = 0;
    page.on('pageerror', error => errors.push(error.message));
    page.on('framenavigated', frame => {
        if (frame === page.mainFrame()) { navigations++; }
    });
    await expect(cards).toHaveCount(20);

    const commentsLink = card.getByRole('link', {name: /Комментарии/});
    const cardRequest = url => url.pathname === feedPath && url.searchParams.get('feedfragment') === 'card';
    await page.route(cardRequest, route => route.fulfill({status: 503}));
    await commentsLink.click();
    await expect(card.locator('.u-feed__toolbar [role="status"]')).toContainText('Не удалось открыть');
    await page.unroute(cardRequest);

    await commentsLink.focus();
    await commentsLink.press('Enter');
    const discussion = card.locator('.u-feed__discussion');
    const comment = discussion.locator('.u-feed__comment-form');
    await expect(discussion).toBeFocused();
    await expect(commentsLink).toHaveAttribute('aria-expanded', 'true');
    await comment.getByRole('textbox').fill('Черновик обсуждения');
    await card.getByRole('link', {name: /Поделиться/}).click();
    const repost = card.locator('[data-feed-action="repost"]');
    await expect(repost).toBeVisible();
    await expect(comment.getByRole('textbox')).toHaveValue('Черновик обсуждения');

    const shareLink = card.getByRole('link', {name: 'Отправить в диалог', exact: true});
    await shareLink.click();
    const share = card.locator('[data-feed-action="sharechat"]');
    await share.getByLabel('Диалог').selectOption(String(workplace.chat));
    await share.getByLabel('Комментарий').fill('Публикация из тестовой Ленты');
    const originalKey = await share.locator('[name="requestkey"]').inputValue();
    await share.getByRole('button', {name: 'Отправить', exact: true}).click();
    const chat = share.getByRole('link', {name: 'Открыть диалог'});
    await expect(chat).toHaveAttribute('href', new RegExp('/messages.php\\?conversationid=' + workplace.chat + '$'));
    await expect(share.locator('[name="requestkey"]')).not.toHaveValue(originalKey);
    await expect(discussion).toBeVisible();
    await expect(comment.getByRole('textbox')).toHaveValue('Черновик обсуждения');

    const pagePath = url => url.pathname === feedPath && !url.search;
    const repostButton = repost.getByRole('button', {name: 'Поделиться от моего имени'});
    const reposts = [];
    await page.route(pagePath, async route => {
        if (route.request().method() !== 'POST') {
            await route.continue();
            return;
        }
        const response = await route.fetch();
        assert.equal(response.status(), 200);
        reposts.push(await response.json());
        if (reposts.length === 1) {
            // The write succeeded, but the browser did not receive its confirmation.
            await route.abort();
        } else {
            await route.fulfill({response});
        }
    });
    await repost.getByRole('textbox').fill('Подпись к тестовому репосту');
    await repostButton.click();
    await expect(repost.getByRole('status')).toContainText('Следующее нажатие повторит предыдущую отправку');
    await repost.getByRole('textbox').fill('Текст второго репоста');
    await repostButton.click();
    await expect(repost.getByRole('link', {name: 'Открыть репост'})).toHaveAttribute('href', /feed\.php\?postid=\d+$/);
    await expect(repost.getByRole('textbox')).toHaveValue('Текст второго репоста');
    assert.equal(reposts.length, 2);
    assert.equal(reposts[0].url, reposts[1].url, 'The retry created a second repost');
    await page.unroute(pagePath);

    await card.getByRole('link', {name: /Пожаловаться/}).click();
    const report = card.locator('[data-feed-action="report"]');
    await report.getByRole('textbox').fill('   ');
    await report.getByRole('button').click();
    await expect(report.locator('.u-feed__status--error')).toContainText('Текст должен содержать');
    await expect(report.getByRole('textbox')).toHaveValue('   ');
    await report.getByRole('textbox').fill('Причина в тестовом окружении');
    await report.getByRole('button').click();
    await expect(report.getByRole('status')).toHaveText('Жалоба отправлена.');

    let releaseSubmission;
    let submissionRequests = 0;
    const submissionHeld = new Promise(resolve => { releaseSubmission = resolve; });
    await page.route(pagePath, async route => {
        if (route.request().method() === 'POST') {
            submissionRequests++;
            await submissionHeld;
        }
        await route.continue();
    });
    await comment.evaluate(form => {
        form.requestSubmit();
        form.requestSubmit();
    });
    await comment.getByRole('textbox').fill('Новый черновик во время отправки');
    releaseSubmission();
    const commentList = discussion.locator('[data-feed-comments]');
    await expect(commentList.locator('.u-feed__comment > p').filter({hasText: /^Черновик обсуждения$/})).toHaveCount(1);
    await expect(commentsLink).toHaveText(/Комментарии 1$/);
    await expect(comment.getByRole('textbox')).toHaveValue('Новый черновик во время отправки');
    await page.unroute(pagePath);
    assert.equal(submissionRequests, 1, 'The same form was submitted twice');

    const firstComment = commentList.locator('.u-feed__comment').first();
    await firstComment.getByText('Ответить', {exact: true}).first().click();
    await firstComment.getByRole('textbox', {name: 'Ответить'}).fill('Тестовый ответ');
    const commentUpdate = url => cardRequest(url) && url.searchParams.has('feedcommentid');
    await page.route(commentUpdate, route => route.fulfill({status: 503}));
    await firstComment.getByRole('button', {name: 'Ответить'}).click();
    const refresh = firstComment.getByRole('button', {name: 'Обновить список'});
    await expect(refresh).toBeVisible();
    await expect(comment.getByRole('textbox')).toHaveValue('Новый черновик во время отправки');
    await page.unroute(commentUpdate);
    await refresh.click();
    await expect(commentList.locator('.u-feed__comment > p').filter({hasText: /^Тестовый ответ$/})).toBeVisible();
    await expect(commentsLink).toHaveText(/Комментарии 2$/);
    await comment.getByRole('textbox').fill('Текст перед подгрузкой');

    const more = root.locator('[data-feed-more]');
    await more.evaluate(link => {
        link.addEventListener('click', () => { link.dataset.testViewportTop = String(window.scrollY); }, {once: true});
    });
    await more.click();
    await expect(cards).toHaveCount(40);
    const top = Number(await more.getAttribute('data-test-viewport-top'));
    const after = await page.evaluate(() => window.scrollY);
    assert.ok(Math.abs(after - top) <= 12, 'Pagination moved the viewport from ' + top + ' to ' + after);
    await expect(comment.getByRole('textbox')).toHaveValue('Текст перед подгрузкой');
    await more.click();
    await expect(more).toBeHidden();
    const ids = await cards.evaluateAll(posts => posts.map(post => post.id));
    assert.equal(ids.length, 42);
    assert.equal(new Set(ids).size, ids.length);
    const badges = await cards.locator('.u-feed__badge').allTextContents();
    assert.ok(badges.every(badge => badge === 'Академия'), 'Pagination lost the Academy filter');

    const appended = cards.last();
    const like = appended.locator('[data-feed-like] button');
    await like.click();
    await expect(like).toHaveAttribute('aria-pressed', 'true');
    await appended.getByRole('link', {name: /Комментарии/}).click();
    await expect(appended.locator('.u-feed__discussion')).toBeVisible();
    await expect(root.locator('[aria-current="page"]')).toHaveText('Академия');
    assert.equal(navigations, 0, 'An inline action navigated the document');
    assert.equal(page.url(), filteredFeed);
    assert.deepEqual(errors, []);
}

(async () => {
    const browser = await chromium.launch({executablePath: process.env.USTAR_TEST_CHROMIUM || undefined});
    try {
        const mobile = await browser.newPage({viewport: {width: 390, height: 844}, isMobile: true, hasTouch: true});
        await login(mobile, 'admin');
        await checkInlineActions(mobile);

        const storageState = await mobile.context().storageState();
        const fallback = await browser.newPage({storageState, javaScriptEnabled: false});
        await fallback.goto(filteredFeed);
        const card = fallback.locator('#post-' + feedFixture.post);
        await card.getByRole('link', {name: /Комментарии/}).click();
        await expect(fallback).toHaveURL(new RegExp('postid=' + feedFixture.post + '#discussion-' + feedFixture.post));
        await expect(card.locator('.u-feed__comment > p').filter({hasText: /^Тестовый ответ$/})).toBeVisible();

        const viewer = await browser.newPage();
        await login(viewer, 'work_outsider');
        const denied = await viewer.request.get(base + feedPath + '?feedfragment=card&postid=' + feedFixture.private);
        assert.doesNotMatch(await denied.text(), /data-feed-fragment="card"|Feed audience fixture/);
        console.log('FEED_INLINE_NO_NAVIGATION_PAGINATION_AND_ACL=OK');
    } finally {
        await browser.close();
    }
})().catch(error => {
    process.exitCode = 1;
    console.error(error);
});
