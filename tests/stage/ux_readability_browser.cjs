const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');

const root = path.resolve(__dirname, '../..');
const read = filename => fs.readFileSync(path.join(root, filename), 'utf8');
const theme = 'moodle/theme/ustar/';
const local = 'moodle/local/ustar/';
const shell = read(theme + 'templates/shell.mustache');
const palette = shell.match(/<div class="u-preset-panel"[\s\S]+?(?=\n\s*{{#viewasactive}})/)[0];
const trigger = shell.match(/<button[^>]+id="u-preset-trigger"[\s\S]+?<\/button>/)[0];
const css = Array.from(read(theme + 'lib.php').matchAll(/'\/(scss\/[^']+\.scss)'/g), match => read(theme + match[1]))
    .concat(['styles/feed.css', 'styles/library.css', 'styles/task_workspace.css',
        'styles/workchat.css', 'styles/workplace_attention.css'].map(filename => read(local + filename)))
    .join('\n');
const presets = Array.from(palette.matchAll(/data-u-preset="([^"]+)"/g), match => match[1]);

// The site-wide Forest colors are distinct from the user-selected accent. Keep both layers in the fixture.
const sitePalette = {
    light: {surface: '#FCFEFC', muted: '#E3EAE3', text: '#1D2C23', secondary: '#53645A'},
    dark: {surface: '#1D2A22', muted: '#1D2A22', text: '#F1F6F2', secondary: '#C1CEC5'},
};
const siteCss = Object.entries(sitePalette).map(([name, colors]) => (
    'html[data-ustar-theme="' + name + '"] {'
    + '--u-surface-raised:' + colors.surface + ';--u-surface-muted:' + colors.muted + ';'
    + '--u-text-primary:' + colors.text + ';--u-text-secondary:' + colors.secondary + ';}'
)).join('\n');
const selectors = [
    '.u-feed__external-content p', '.u-feed__external-content blockquote', '.u-feed__external-content a',
    '.u-feed__external-origin', '.u-feed__file-action', '.u-feed__filters a.is-active',
    '.u-feed__additional-media summary', '.uw-overdue-link', '.u-library__manage', '.uw-badge',
    '.u-feed__status-link', '.u-feed__status--error',
    '.u-attention-count', '.u-attention-card strong', '.u-attention-card p',
    '.u-channel-dialog input', '.u-channel-bulk [data-readability=channel-bulk]', '.u-channel-dialog .u-btn--primary',
];

function ratios() {
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', {willReadFrequently: true});
    function luminance(rgb) {
        const [r, g, b] = Array.from(rgb, v => {
            const value = v / 255;
            return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    }
    function fill(color) {
        context.fillStyle = color;
        context.fillRect(0, 0, 1, 1);
    }
    return Object.fromEntries([...document.querySelectorAll(window.readabilitySelectors)].map(element => {
        context.clearRect(0, 0, 1, 1);
        const layers = [];
        for (let node = element; node; node = node.parentElement) {
            layers.unshift(getComputedStyle(node).backgroundColor);
        }
        fill('#fff');
        layers.forEach(fill);
        const bg = luminance(context.getImageData(0, 0, 1, 1).data.slice(0, 3));
        fill(getComputedStyle(element).color);
        const fg = luminance(context.getImageData(0, 0, 1, 1).data.slice(0, 3));
        return [element.dataset.readability || element.className || element.tagName, (Math.max(fg, bg) + 0.05) / (Math.min(fg, bg) + 0.05)];
    }));
}

(async () => {
    const browser = await chromium.launch({executablePath: process.env.USTAR_TEST_CHROMIUM || undefined});
    try {
        const page = await browser.newPage({viewport: {width: 1440, height: 900}});
        await page.route('http://ustar-ux.test/', route => route.fulfill({
            contentType: 'text/html; charset=UTF-8',
            body: '<!doctype html><html lang="ru" data-ustar-theme="light" data-ustar-preset="yellow"><head>'
                + '<meta name="viewport" content="width=device-width, initial-scale=1">'
                + '<style>a { color:#0f6cbf; } a:hover {color:#0a58ca;}' + css + siteCss + '</style></head>'
                + '<body><nav>' + trigger + '<a href="#main">Следующий раздел</a></nav>'
                + palette.replace('{{prefurl}}', '/prefs')
                + '<main id="main"><section class="u-feed"><nav class="u-feed__filters">'
                + '<a href="#main" class="is-active" aria-current="page">Все доступные</a></nav>'
                + '<article class="u-feed__post"><h3><a href="#post-1" data-feed-external-toggle="external-1"'
                + ' data-feed-external-content-url="/fulltext" aria-controls="external-1" aria-expanded="false">'
                + 'Заголовок тестовой публикации</a></h3>'
                + '<a href="#post-1" data-feed-external-toggle="external-1" data-feed-external-content-url="/fulltext"'
                + ' data-feed-external-label aria-controls="external-1" aria-expanded="false">Читать далее</a>'
                + '<div id="external-1" class="u-feed__external-detail"><div data-feed-external-body>'
                + '<div class="u-feed__external-content">'
                + '<p>Раскрытый текст тестовой публикации</p><blockquote>Фрагмент цитаты</blockquote>'
                + '<a href="#main">Ссылка внутри публикации</a></div></div>'
                + '<a class="u-feed__external-origin" href="#main">Оригинал</a></div>'
                + '<figure class="u-feed__file"><a href="#main" class="u-feed__file-action">Скачать</a></figure>'
                + '<details class="u-feed__additional-media"><summary>Ещё фото</summary></details>'
                + '<p class="u-feed__status">Публикация отправлена. '
                + '<a href="#main" class="u-feed__status-link">Открыть диалог</a></p>'
                + '<p class="u-feed__status u-feed__status--error">Проверьте заполнение формы.</p></article></section>'
                + '<div class="u-workspace"><div class="uw-stats"><div><a class="uw-overdue-link" href="#main">'
                + 'Все просроченные</a></div></div></div>'
                + '<div class="u-library"><a href="#main" class="u-library__manage">Управлять материалами</a></div>'
                + '<span class="uw-badge">Вы организатор</span>'
                + '<section id="attention-contrast"><span class="u-attention-count">3</span>'
                + '<article class="u-attention-card"><a href="#main"><strong>Имя отправителя</strong>'
                + '<p data-readability="attention-preview">Превью сообщения</p></a></article>'
                + '<dialog class="u-channel-dialog" open><form class="u-channel-form u-channel-bulk">'
                + '<label>Название<input value="Тестовый канал"></label>'
                + '<button class="u-btn u-btn--primary">Добавить выбранных</button>'
                + '<button class="u-btn" data-readability="channel-bulk">Добавить сотрудников</button>'
                + '</form></dialog></section></main></body></html>'
        }));
        let refusal = true;
        await page.route('http://ustar-ux.test/prefs', route => {
            const preset = new URLSearchParams(route.request().postData()).get('preset');
            return route.fulfill(refusal ? {status: 503, json: {ok: false}} : {json: {ok: true, preset}});
        });
        await page.goto('http://ustar-ux.test/');
        await page.evaluate(value => { window.readabilitySelectors = value; }, selectors.join(','));

        assert.equal(presets.length, 12);
        let minimum = Infinity;
        for (const width of [320, 390, 768, 1440]) {
            await page.setViewportSize({width, height: 900});
            for (const theme of ['light', 'dark']) {
                for (const preset of presets) {
                    await page.locator('html').evaluate((element, value) => {
                        element.dataset.ustarTheme = value.theme;
                        element.dataset.ustarPreset = value.preset;
                    }, {theme, preset});
                    const contrast = await page.evaluate(ratios);
                    assert.equal(Object.keys(contrast).length, selectors.length);
                    for (const [component, ratio] of Object.entries(contrast)) {
                        minimum = Math.min(minimum, ratio);
                        assert.ok(ratio >= 4.5, width + ' ' + theme + ' ' + preset + ' ' + component + ' ' + ratio.toFixed(2));
                    }
                }
            }
        }

        await page.locator('#attention-contrast').evaluate(section => section.remove());
        await page.addScriptTag({content: 'window.define = (_deps, init) => init().init();'});
        await page.addScriptTag({path: path.join(root, theme + 'amd/build/shell.min.js')});
        const panel = page.locator('#u-preset-panel');
        const button = page.locator('#u-preset-trigger');
        const options = panel.locator('[data-u-preset]');
        const openingIcon = button.locator('.u-preset-navicon');
        await openingIcon.click();
        await panel.waitFor({state: 'visible'});
        assert.equal(await button.getAttribute('aria-expanded'), 'true');
        assert.equal(await options.first().evaluate(element => element === document.activeElement), true);
        const swatches = await options.evaluateAll(elements =>
            elements.map(element => getComputedStyle(element, '::before').backgroundColor));
        assert.equal(new Set(swatches).size, presets.length);
        await page.keyboard.press('Tab');
        assert.equal(await options.nth(1).evaluate(element => element === document.activeElement), true);
        await page.keyboard.press('Escape');
        await panel.waitFor({state: 'hidden'});
        assert.equal(await button.getAttribute('aria-expanded'), 'false');
        assert.equal(await button.evaluate(element => element === document.activeElement), true);

        await button.locator('.u-navitem__label').click();
        await panel.waitFor({state: 'visible'});
        const before = await page.locator('html').getAttribute('data-ustar-preset');
        assert.equal(await panel.locator('[aria-pressed=true]').getAttribute('data-u-preset'), before);
        const rose = options.filter({hasText: 'Роза'});
        await rose.click();
        await panel.getByRole('status').getByText(/Не удалось сохранить/).waitFor();
        assert.equal(await page.locator('html').getAttribute('data-ustar-preset'), before);
        refusal = false;
        await rose.click();
        await panel.waitFor({state: 'hidden'});
        assert.equal(await page.locator('html').getAttribute('data-ustar-preset'), 'rose');
        assert.equal(await rose.getAttribute('aria-pressed'), 'true');
        assert.equal(await button.evaluate(element => element === document.activeElement), true);
        const more = page.getByText('Читать далее', {exact: true});
        const external = page.locator('#external-1');
        const title = page.getByText('Заголовок тестовой публикации', {exact: true});
        let fullTextRequests = 0;
        await page.route('http://ustar-ux.test/fulltext', route => {
            fullTextRequests++;
            return route.fulfill({json: {ok: true, html: '<p>Загруженный полный материал</p>'}});
        });
        await external.evaluate(element => { element.hidden = true; });
        await page.addScriptTag({path: path.join(root, local + 'js/feed.js')});
        await more.click();
        await external.getByText('Загруженный полный материал').waitFor();
        assert.equal(await title.getAttribute('aria-expanded'), 'true');
        assert.equal(await page.getByText('Свернуть материал', {exact: true}).getAttribute('aria-expanded'), 'true');
        await title.press('Enter');
        await external.waitFor({state: 'hidden'});
        assert.equal(await more.getAttribute('aria-expanded'), 'false');
        assert.equal(fullTextRequests, 1);
        assert.equal(page.url(), 'http://ustar-ux.test/');
        console.log('UX_READABILITY_OK themes=2 presets=12 widths=4 minimum=' + minimum.toFixed(2)
            + ' palette=mouse,keyboard,save,retry expanded-feed=mouse,keyboard');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
