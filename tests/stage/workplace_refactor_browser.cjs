const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('playwright');

const fixture = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const baseURL = 'http://127.0.0.1:8087';
const tasksURL = '/local/ustar/tasks.php';
const id = Date.now().toString(36);
const projectTitle = 'Workspace project ' + id;
const taskTitle = 'Workspace task ' + id;

(async () => {
    const browser = await chromium.launch({
        executablePath: process.env.USTAR_TEST_CHROMIUM || undefined,
        args: ['--no-sandbox'],
    });
    const errors = [];
    try {
        async function login(username, viewport) {
            const page = await browser.newPage({ baseURL, viewport, hasTouch: viewport.width < 500 });
            await page.context().addCookies([{name:'ustarclassic',value:'1',url:baseURL}]);
            page.setDefaultTimeout(7000);
            page.on('pageerror', error => errors.push(error.message));
            await page.goto('/login/index.php');
            await page.locator('#username').fill(username);
            await page.locator('.toggle-sensitive-wrapper #password').fill('Fixture-Only-Password1!');
            await page.locator('#loginbtn').click();
            await page.waitForURL(url => !url.pathname.endsWith('/login/index.php'));
            return page;
        }

        const admin = await login('admin', { width: 1536, height: 950 });
        await admin.goto(tasksURL);
        await admin.getByRole('link', { name: 'Моя работа', exact: true }).waitFor();
        const bounds = await admin.locator('.u-workspace').evaluate(el => ({
            width: el.getBoundingClientRect().width,
            height: el.getBoundingClientRect().height,
            available: document.querySelector('.u-main').clientWidth,
        }));
        assert.ok(bounds.available - bounds.width < 62, JSON.stringify(bounds));
        assert.ok(bounds.height > 820, JSON.stringify(bounds));
        await admin.locator('select[name=period]').selectOption('month');
        await admin.locator('input[name=focusdate]').fill(fixture.date);
        await admin.locator('select[name=layout]').selectOption('cards');
        await admin.getByRole('button', { name: 'Показать', exact: true }).click();
        await admin.waitForURL(/period=month/);
        await admin.locator('.uw-mini-day').first().waitFor();
        assert.ok(await admin.locator('.uw-mini-day').count() >= 28);

        await admin.getByRole('link', { name: 'Проекты', exact: true }).click();
        await admin.getByRole('link', { name: 'Создать проект', exact: true }).click();
        await admin.locator('input[name="projecttitle"]').fill(projectTitle);
        await admin.locator('summary').filter({ hasText: 'Участники' }).click();
        await admin.locator(`input[name="projectmembers[]"][value="${fixture.member}"]`).check();
        await admin.locator(`input[name="projectmembers[]"][value="${fixture.colleague}"]`).check();
        await admin.getByRole('button', { name: 'Сохранить проект' }).click();
        await admin.getByRole('heading', { name: projectTitle, exact: true }).waitFor();
        const projectURL = admin.url();

        await admin.getByRole('link', { name: 'Календарь проекта' }).click();
        await admin.goto(admin.url() + '&month=' + fixture.date.slice(0, 7));
        assert.equal(await admin.locator('.uw-calendar').evaluate(el => getComputedStyle(el).display), 'grid');
        const day = admin.locator('.uw-day').filter({ has: admin.locator(`time[datetime="${fixture.date}"]`) });
        await day.locator('summary').click();
        await day.getByRole('link', { name: 'Создать задачу', exact: true }).click();
        await admin.locator('[data-assignment-picker] select[name="assigneeid"]').selectOption(String(fixture.member));
        const editor = admin.locator('#uw-editor');
        assert.equal(await editor.locator('input[name="duedate"]').inputValue(), fixture.date);
        await editor.locator('input[name="title"]').fill(taskTitle);
        await editor.locator('input[name="important"]').check();
        await editor.getByText('Чек-лист задачи', { exact: true }).click();
        await editor.getByRole('button', {name: 'Добавить пункт'}).click();
        await editor.locator('input[name="inline_item[]"]').fill('Первый шаг');
        await editor.getByRole('button', {name: 'Подпункт', exact: true}).click();
        await editor.locator('input[name="inline_item[]"]').last().fill('Второй шаг');
        await editor.getByText('Соисполнители', { exact: false }).first().click();
        await editor.locator(`input[name="coworkers[]"][value="${fixture.colleague}"]`).check();
        await editor.getByRole('button', { name: 'Назначить задачу', exact: true }).click();
        await admin.locator('#uw-detail h2').filter({ hasText: taskTitle }).waitFor();
        const taskId = new URL(admin.url()).searchParams.get('taskid');
        assert.ok(taskId);

        const staff = await login('work_colleague', { width: 390, height: 844 });
        await staff.goto(tasksURL + '?taskid=' + taskId);
        await staff.getByText(/Первый шаг · обязательно/).waitFor();
        assert.equal(await staff.locator('.uw-priority').last().isVisible(), true);
        const overflow = await staff.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2);
        assert.equal(overflow, false);
        await staff.locator('input[name="answer_field_1"]').check();
        await staff.locator('input[name="answer_field_2"]').check();
        const submit = staff.getByRole('button', {name: 'Отправить на проверку', exact: true});
        await submit.evaluate(button => button.scrollIntoView({block: 'end', behavior: 'instant'}));
        assert.ok(await submit.evaluate(button => button.getBoundingClientRect().bottom + 4
            <= document.querySelector('.u-bottomnav').getBoundingClientRect().top));
        await submit.click();
        await staff.locator('#uw-detail').getByText('На проверке', { exact: true }).waitFor();

        await staff.goto(tasksURL + '?view=calendar&month=' + fixture.date.slice(0, 7));
        const calendarStylesheet = staff.locator('link[rel=stylesheet][href*="/styles/task_workspace.css?v="]');
        assert.match(await calendarStylesheet.getAttribute('href'), /[?&]v=\d{10}-workplace/);
        const mobileCalendar = staff.locator('.uw-calendar');
        assert.equal(await mobileCalendar.evaluate(el => getComputedStyle(el).display), 'block');
        assert.equal(await staff.locator('.uw-calendar-scroll').evaluate(el => el.scrollWidth > el.clientWidth + 2), false);
        const mobileDay = mobileCalendar.locator('.uw-day').filter({
            has: staff.locator(`time[datetime="${fixture.date}"]`),
        });
        assert.equal(await mobileDay.locator('.uw-mobile-date').isVisible(), true);
        await mobileDay.getByRole('link', { name: new RegExp(taskTitle) }).waitFor();
        await staff.goto(tasksURL + '?view=calendar&calview=day&focusdate=' + fixture.date);
        await staff.locator('.uw-hour-line time').first().waitFor();
        assert.ok(await staff.locator('.uw-hour-line').count() >= 23);
        await staff.locator('.uw-hour-event.is-deadline').getByRole('link', {name: new RegExp(taskTitle)}).waitFor();

        const outsider = await login('work_outsider', { width: 1024, height: 800 });
        await outsider.goto(projectURL);
        await outsider.getByText('Проект недоступен.', { exact: false }).waitFor();
        await outsider.goto(tasksURL + '?view=calendar&month=' + fixture.date.slice(0, 7));
        await outsider.locator('.uw-event-room').filter({ hasText: 'Fixture small room' }).first().waitFor();
        assert.equal(await outsider.getByText('Private appointment name', { exact: false }).count(), 0);

        await admin.goto(tasksURL + '?taskid=' + taskId);
        await admin.getByText('Удалить задачу', { exact: true }).click();
        await admin.getByRole('button', { name: 'Перенести в архив' }).click();
        await admin.goto(tasksURL + '?view=archive&scope=outgoing&taskid=' + taskId);
        await admin.getByText('Восстановить задачу', { exact: true }).click();
        await admin.getByRole('button', { name: 'Восстановить', exact: true }).click();
        await admin.goto(projectURL);
        await admin.getByRole('link', { name: new RegExp(taskTitle) }).waitFor();

        await admin.goto(tasksURL + '?view=meetings&meetingsection=edit&meetingdate=' + fixture.date);
        const meetingForm = admin.locator('form').filter({ has: admin.locator('input[name="meetingtitle"]') });
        await meetingForm.locator('[data-booking-add]').click();
        assert.equal(await meetingForm.locator('.uw-booking-slot').count(), 1);
        await meetingForm.locator('[data-booking-remove]').click();
        assert.equal(await meetingForm.locator('.uw-booking-slot').count(), 0);
        const dateFromFixture = offset => new Date(Date.parse(fixture.date + 'T00:00:00Z') + offset * 86400000)
            .toISOString().slice(0, 10);
        const second = dateFromFixture(Number.parseInt(id.slice(-2), 36) % 200 + 3);
        const rooms = tasksURL + '?view=meetings&meetingsection=edit&meetingdate=' + fixture.date;
        const fillBooking = async (title, firstHour) => {
            await meetingForm.locator('input[name="meetingtitle"]').fill(title);
            await meetingForm.locator('select[name="roomid"]').selectOption(String(fixture.room));
            await meetingForm.locator('input[name="starttime"]').fill((firstHour === '11' ? fixture.date : second) + 'T' + firstHour + ':10');
            await meetingForm.locator('input[name="endtime"]').fill((firstHour === '11' ? fixture.date : second) + 'T' + firstHour + ':40');
            await meetingForm.locator('[data-booking-add]').click();
            await meetingForm.locator('input[name="slot_begin[]"]').fill(second + 'T19:00');
            await meetingForm.locator('input[name="slot_finish[]"]').fill(second + 'T20:00');
            await meetingForm.getByRole('button', { name: 'Создать встречу', exact: true }).click();
        };
        const meetingTitle = 'Workplace meeting ' + id;
        await fillBooking(meetingTitle, '11');
        await admin.getByText('Переговорная занята в выбранное время.', { exact: false }).waitFor();
        await admin.goto(rooms);
        await fillBooking(meetingTitle, '18');
        await admin.getByText('Назначено встреч: 2', { exact: false }).waitFor();
        assert.deepEqual(errors, []);
        console.log('WORKPLACE_REFACTOR_BROWSER=OK');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
