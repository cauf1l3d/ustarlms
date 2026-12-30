/* Progressive enhancement only: permissions, versions and persistence stay server-side. */
(function () {
    'use strict';
    // Keep the original cards and their action forms in place when switching layout.
    function enableBoardLayout(board) {
        const columns = [...board.querySelectorAll(':scope > [data-board-column]')];
        if (columns.length < 2) return;
        const controls = document.createElement('div');
        controls.className = 'uw-actions uw-board-layout';
        const toggle = document.createElement('button');
        toggle.className = 'uw-btn';
        toggle.type = 'button';
        const select = document.createElement('select');
        select.className = 'uw-select';
        select.setAttribute('aria-label', 'Колонка');
        select.add(new Option('Все колонки', ''));
        for (const column of columns) {
            const heading = column.querySelector('h3')?.textContent || column.getAttribute('aria-label');
            const total = column.querySelector('.uw-badge')?.textContent;
            select.add(new Option(heading + (total ? ' · ' + total : ''), column.dataset.boardColumn));
        }
        const mobile = window.matchMedia('(max-width: 767px)');
        let stacked = mobile.matches;
        function update() {
            board.classList.toggle('is-stacked', stacked);
            select.hidden = !stacked;
            toggle.textContent = stacked ? 'Показать доску' : 'Показать списком';
            columns.forEach(column => {
                column.hidden = stacked && select.value !== '' && select.value !== column.dataset.boardColumn;
            });
        }
        toggle.addEventListener('click', () => { stacked = !stacked; update(); });
        select.addEventListener('change', update);
        controls.append(toggle, select);
        board.before(controls);
        update();
    }
    function enableBoard(board) {
        let card = null;
        const active = () => board.querySelector('.is-drop-target');
        const clear = () => {
            active()?.classList.remove('is-drop-target');
            card?.classList.remove('is-dragging');
            card = null;
        };
        const moveAction = column => {
            if (!column || !card) { return null; }
            const target = column.dataset.boardColumn;
            const select = card.querySelector('select[name="column"], select[name="projectstage"]');
            if (select && target !== card.closest('[data-board-column]').dataset.boardColumn) {
                return {button: select.form.querySelector('button[type="submit"]'), select, target};
            }
            const button = Array.from(card.querySelectorAll('button[name="target"]')).find(item => item.value === target);
            return button ? {button} : null;
        };
        board.addEventListener('dragstart', event => {
            const target = event.target.closest('.uw-board-card[draggable="true"]');
            if (!target) { return; }
            card = target;
            card.classList.add('is-dragging');
            event.dataTransfer.setData('text/plain', 'ustar-task');
            event.dataTransfer.effectAllowed = 'move';
        });
        board.addEventListener('dragover', event => {
            const column = event.target.closest('[data-board-column]');
            active()?.classList.remove('is-drop-target');
            if (moveAction(column)) {
                event.preventDefault();
                event.dataTransfer.dropEffect = 'move';
                column.classList.add('is-drop-target');
            }
        });
        board.addEventListener('drop', event => {
            const move = moveAction(event.target.closest('[data-board-column]'));
            if (move) {
                event.preventDefault();
                clear();
                if (move.select) { move.select.value = move.target; }
                move.button.form.requestSubmit(move.button);
            }
        });
        board.addEventListener('dragend', clear);
    }
    function enableAvailability(panel) {
        const form = panel.closest('form');
        const button = panel.querySelector('button');
        const status = panel.querySelector('[role="status"]');
        let pending = null;
        button.hidden = false;
        form.addEventListener('input', event => {
            if (!['starttime', 'endtime', 'roomid', 'participants[]'].includes(event.target.name)
                && !event.target.name?.startsWith('meeting')) return;
            if (pending) pending.abort();
            status.textContent = '';
        });
        button.addEventListener('click', async () => {
            for (const name of ['starttime', 'endtime']) {
                if (!form.elements[name].reportValidity()) return;
            }
            const body = new URLSearchParams({
                sesskey: form.elements.sesskey.value, meetingid: panel.dataset.meetingId,
                starttime: form.elements.starttime.value, endtime: form.elements.endtime.value, roomid: form.elements.roomid.value,
            });
            const options = new FormData(form);
            for (const [name, value] of options) {
                if (/^meeting(?:zone|allday|busy|freq|every|ends|count|until|days\[\])$/.test(name) || name === 'participants[]') {
                    body.append(name, value);
                }
            }
            const controller = new AbortController();
            pending = controller;
            button.disabled = true;
            status.textContent = 'Проверяем расписание…';
            const timeout = setTimeout(() => controller.abort('timeout'), 10000);
            try {
                const response = await fetch(panel.dataset.meetingCheck, {method: 'POST', credentials: 'same-origin',
                    signal: controller.signal, headers: {Accept: 'application/json'}, body});
                const value = await response.json();
                if (controller.signal.aborted) return;
                if (!response.ok || !value.ok) {
                    status.textContent = value.error || 'Не удалось проверить расписание.';
                    return;
                }
                const conflicts = [];
                if (!value.organizerfree && form.elements.meetingbusy.value !== '0') conflicts.push('У вас уже есть встреча в это время.');
                if (!value.roomfree) conflicts.push('Переговорная занята.');
                if (!value.capacityok) conflicts.push('В переговорной не хватит мест.');
                if (value.busy.length) conflicts.push('Заняты ' + value.busy.join(', ') + '.');
                status.textContent = conflicts.length ? conflicts.join(' ') : 'Пересечений по выбранному времени нет.';
                if (Array.isArray(value.dates) && value.dates.length) {
                    const list = document.createElement('ul');
                    for (const date of value.dates) {
                        const row = document.createElement('li');
                        row.textContent = `${date.date} · ${date.free ? 'слот доступен' : 'слот недоступен'}`
                            + (date.busy ? ` · занятых участников: ${date.busy}` : '');
                        list.appendChild(row);
                    }
                    const title = document.createElement('p');
                    title.textContent = 'Первые даты серии';
                    status.append(title, list);
                }
            } catch (error) {
                if (!controller.signal.aborted || controller.signal.reason === 'timeout') {
                    status.textContent = 'Не удалось проверить расписание. Повторите попытку.';
                }
            } finally {
                clearTimeout(timeout);
                pending = null;
                button.disabled = false;
            }
        });
    }
    function enableAssignment(editor) {
        const catalog = JSON.parse(editor.dataset.catalog);
        const limit = Number(editor.dataset.limit);
        const picker = editor.querySelector('[data-assignment-picker]');
        const body = editor.querySelector('[data-assignment-body]');
        const form = body.querySelector('form');
        const {targetmode, departmentid, positionid, assigneeid} = picker.elements;
        const summary = editor.querySelector('[data-assignment-summary]');
        const list = editor.querySelector('[data-assignment-list]');
        const personName = editor.querySelector('[data-assignment-person-name]');
        const search = editor.querySelector('[data-assignment-search]');
        const send = form.querySelector('[data-assignment-send]');
        const topics = form.elements.policyid;
        let currentTopicUser = topics?.options.length > 1 ? form.elements.assigneeid.value : '';
        let pending = null;

        function options(select, entries, placeholder) {
            const selected = select.value;
            select.replaceChildren(new Option(placeholder, ''), ...entries.map(([id, label]) => new Option(label, id)));
            if (entries.some(([id]) => id === selected)) {
                select.value = selected;
            }
        }

        function updateTopics() {
            if (!topics || form.elements.kind.value !== 'retraining' || !form.elements.assignmenttoken.value) {
                pending?.abort();
                pending = null;
                return;
            }
            const user = assigneeid.value;
            if (currentTopicUser === user || pending?.user === user) {
                send.disabled = pending?.user === user || !topics.value || topics.value === '0';
                return;
            }
            pending?.abort();
            const controller = new AbortController();
            const request = {user, abort: () => controller.abort()};
            pending = request;
            currentTopicUser = '';
            options(topics, [], 'Загружаем материалы…');
            const status = editor.querySelector('[data-assignment-topics-status]');
            status.textContent = 'Проверяем, какие материалы уже пройдены.';
            send.disabled = true;
            const params = new URLSearchParams({
                action: 'assignment_topics', sesskey: form.elements.sesskey.value, assigneeid: user,
            });
            fetch(form.getAttribute('action') || location.href, {method: 'POST', body: params, signal: controller.signal, credentials: 'same-origin'})
                .then(response => {
                    if (!response.ok) { throw new Error('Topics request failed'); }
                    return response.json();
                }).then(data => {
                    if (pending !== request) { return; }
                    const entries = Object.entries(data.topics);
                    options(topics, entries, 'Выберите тему');
                    status.textContent = entries.length ? 'Выберите подтверждённое прохождение.'
                        : 'Нет доступных ранее пройденных материалов.';
                    currentTopicUser = user;
                }).catch(() => {
                    if (pending !== request) { return; }
                    status.textContent = 'Материалы не загрузились. Выберите «Поручение» и вернитесь к повторному обучению.';
                    options(topics, [], 'Материалы недоступны');
                }).finally(() => {
                    if (pending === request) { pending = null; }
                });
        }

        function update() {
            const mode = targetmode.value;
            const dept = departmentid.value;
            const matchDept = row => !dept || row.department === dept;
            options(positionid, Object.entries(catalog.positions).filter(([, row]) => matchDept(row))
                .map(([id, row]) => [id, row.name]), mode === 'position' ? 'Выберите должность' : 'Все доступные должности');
            const position = positionid.value;
            const query = search.querySelector('input').value.toLocaleLowerCase('ru').trim();
            options(assigneeid, Object.entries(catalog.people).filter(([id, row]) =>
                matchDept(row) && (!position || row.position === position)
                && (id === assigneeid.value || row.name.toLocaleLowerCase('ru').includes(query)))
                .map(([id, row]) => [id, row.name]), 'Выберите сотрудника');
            const departmentMode = mode === 'department' || mode === 'departmentall';
            editor.querySelector('[data-assignment-position]').hidden = departmentMode;
            editor.querySelector('[data-assignment-person]').hidden = mode !== 'person';
            const selected = departmentMode ? catalog.departments[dept]
                : mode === 'position' ? catalog.positions[position] : catalog.people[assigneeid.value];
            const batchMode = mode === 'position' || mode === 'departmentall';
            const ids = batchMode ? (selected?.members ?? [])
                : selected?.token ? [mode === 'department' ? selected.head : assigneeid.value] : [];
            const token = mode === 'departmentall' ? selected?.memberstoken : selected?.token;
            const count = ids.length;
            const valid = count > 0 && count <= limit;
            list.hidden = !valid || count < 2;
            list.querySelector('ul').replaceChildren(...(valid && count > 1 ? ids.map(id => {
                const item = document.createElement('li');
                item.textContent = catalog.people[id].name;
                return item;
            }) : []));
            summary.textContent = count > limit ? 'За один раз можно назначить задачу не более чем ' + limit + ' сотрудникам.'
                : mode === 'department' ? (valid ? 'Получатель — руководитель отдела'
                    : dept ? 'У отдела нет однозначного руководителя в ваших полномочиях.' : 'Выберите отдел.')
                : mode === 'departmentall' ? (valid ? 'Доступных сотрудников отдела: ' + count + '. Каждый получит отдельную задачу.'
                    : dept ? 'Нет сотрудников отдела, которым вы можете назначить задачу.' : 'Выберите отдел.')
                : mode === 'position' ? (valid ? 'Получателей: ' + count + '. Каждый получит отдельную задачу.'
                    : 'Выберите должность.')
                : valid ? 'Получатель' : 'Выберите сотрудника. Отдел и должность можно использовать как фильтры.';
            personName.textContent = valid && count === 1 ? catalog.people[ids[0]].name : '';
            personName.hidden = !personName.textContent;
            body.hidden = false;
            summary.closest('.uw-assignment-preview').hidden = mode === 'person' && valid;
            if (mode !== 'person') filters.open = true;
            form.elements.targetmode.value = mode;
            form.elements.departmentid.value = dept;
            form.elements.positionid.value = departmentMode ? '' : position;
            form.elements.assigneeid.value = mode === 'person' ? assigneeid.value : '0';
            form.elements.assignmenttoken.value = valid && token ? token : '';
            send.textContent = batchMode && valid ? 'Назначить сотрудникам (' + count + ')' : 'Назначить задачу';
            send.disabled = !valid || !token;
            const peerOnly = valid && mode === 'person' && !selected.managed;
            const note = form.querySelector('[data-peer-assignment-note]');
            if (note) note.hidden = !peerOnly;
            const optionsByKind = form.querySelectorAll('select[name="kind"] option:not([value="task"])');
            let resetKind = false;
            optionsByKind.forEach(option => {
                option.disabled = peerOnly || (option.value === 'retraining' && mode !== 'person');
                if (option.disabled && option.selected) resetKind = true;
            });
            if (resetKind) {
                form.elements.kind.value = 'task';
                form.elements.kind.dispatchEvent(new Event('change'));
            }
            const repeat = form.querySelector('[data-repeat-section]');
            if (repeat) {
                const allowed = valid && !peerOnly && form.elements.kind.value !== 'retraining'
                    && !Number(form.elements.parentid?.value || 0);
                repeat.hidden = !allowed;
                if (!allowed) {
                    repeat.open = false;
                    if (form.elements.repeat) form.elements.repeat.checked = false;
                }
                const fields = repeat.querySelector('fieldset');
                if (fields) fields.disabled = !allowed;
                repeat.querySelectorAll('input,textarea,select').forEach(input => { input.disabled = !allowed; });
            }
            updateTopics();
        }

        picker.querySelector('[data-assignment-apply]').hidden = true;
        search.hidden = false;
        picker.addEventListener('submit', event => { event.preventDefault(); update(); });
        const field = search.querySelector('input');
        const person = search.parentElement;
        const filters = document.createElement('details');
        const caption = document.createElement('summary');
        caption.textContent = 'Отдел и должность';
        filters.append(caption, departmentid.closest('label'), picker.querySelector('[data-assignment-position]'));
        filters.open = !!(departmentid.value || positionid.value);
        person.after(filters);
        picker.classList.add('uw-quick');
        assigneeid.tabIndex = -1;
        const results = document.createElement('div');
        results.className = 'uw-matches';
        results.hidden = true;
        search.after(results);
        const sync = () => {
            field.value = catalog.people[assigneeid.value]?.name || '';
            results.hidden = true;
        };
        function show() {
            results.replaceChildren();
            const rows = Array.from(assigneeid.options).slice(1, 21);
            for (const row of rows) {
                const button = document.createElement('button');
                button.type = 'button';
                const employee = catalog.people[row.value];
                button.textContent = [row.text, catalog.departments[employee.department]?.name,
                    catalog.positions[employee.position]?.name].filter(Boolean).join(' · ');
                button.onclick = () => {
                    assigneeid.value = row.value;
                    sync();
                    update();
                    field.focus();
                    results.hidden = true;
                };
                results.append(button);
            }
            if (!rows.length) results.textContent = 'Сотрудник не найден. Проверьте фильтры.';
            results.hidden = false;
        }
        field.addEventListener('focus', () => { field.select(); show(); });
        field.addEventListener('click', show);
        person.addEventListener('focusout', () => setTimeout(() => {
            if (!person.contains(document.activeElement)) results.hidden = true;
        }, 120));
        person.addEventListener('keydown', e => {
            if (e.key === 'Escape' && !results.hidden) {
                e.preventDefault();
                field.focus();
                results.hidden = true;
            } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (results.hidden) show();
                const down = e.key === 'ArrowDown';
                const next = e.target === field ? results.firstElementChild
                    : down ? e.target.nextElementSibling : e.target.previousElementSibling;
                (next || field).focus();
            } else if (e.key === 'Enter' && e.target === field && !results.hidden) {
                e.preventDefault();
                results.firstElementChild?.click();
            }
        });
        picker.addEventListener('change', e => {
            if (e.target === field) return;
            if (e.target === targetmode) assigneeid.value = '';
            if (e.target !== assigneeid) field.value = '';
            update();
            sync();
        });
        search.addEventListener('input', () => {
            assigneeid.value = '';
            update();
            show();
        });
        sync();
        form.elements.kind.addEventListener('change', update);
        topics?.addEventListener('change', updateTopics);
        let submitting = false;
        form.addEventListener('submit', event => {
            if (submitting || send.disabled || !form.elements.assignmenttoken.value) {
                event.preventDefault();
                return;
            }
            submitting = true;
            send.disabled = true;
        });
        window.addEventListener('pageshow', event => {
            if (event.persisted) { submitting = false; update(); }
        });
        update();
    }

    function updateMeetingForm(form) {
        const frequency = form.elements.meetingfreq?.value || 'none';
        const ending = form.elements.meetingends?.value;
        const allDay = form.elements.meetingallday?.checked;
        function show(element, visible) {
            if (!element) { return; }
            element.hidden = !visible;
            element.querySelectorAll('input,select').forEach(control => { control.disabled = !visible; });
        }
        form.querySelectorAll('[data-repeat-control]').forEach(element => show(element, frequency !== 'none'));
        show(form.querySelector('[data-repeat-days]'), frequency === 'week');
        form.querySelectorAll('[data-repeat-end]').forEach(element => {
            show(element, frequency !== 'none' && ending === element.dataset.repeatEnd);
        });
        show(form.querySelector('[data-booking-slots]'), frequency === 'none');
        for (const control of form.querySelectorAll('[name="endtime"], [name="slot_finish[]"]')) {
            show(control.closest('label'), !allDay && (control.name === 'endtime' || frequency === 'none'));
            control.required = !control.disabled;
        }
    }
    function enableInlineChecklist(editor) {
        const list = editor.querySelector('[data-checklist-items]');
        const template = editor.querySelector('template');
        const status = editor.querySelector('[data-checklist-status]');
        const add = editor.querySelector('[data-checklist-add]');
        function update() {
            let item = 0;
            let child = 0;
            const full = list.children.length >= 40;
            for (const [index, row] of Array.from(list.children).entries()) {
                const subitem = row.dataset.depth === '1';
                if (subitem) {
                    child++;
                } else {
                    item++;
                    child = 0;
                }
                const number = subitem ? `${item}.${child}` : String(item);
                row.querySelector('[data-checklist-number]').textContent = number;
                row.querySelector('input[name="inline_item[]"]').setAttribute('aria-label', `Пункт ${number}`);
                const picker = row.querySelector('[data-checklist-files]');
                picker.name = `inline_files_${index}[]`;
                row.querySelector('input[name="inline_file_count[]"]').value = picker.files.length;
                row.querySelector('[data-checklist-remove]').setAttribute('aria-label', `Удалить пункт ${number}`);
                const addChild = row.querySelector('[data-checklist-child]');
                addChild.hidden = subitem;
                addChild.disabled = full;
            }
            add.disabled = full;
            status.textContent = full ? 'Добавлено 40 пунктов и подпунктов.' : '';
        }
        list.addEventListener('change', event => {
            if (event.target.matches('[data-checklist-files]')) {
                const row = event.target.closest('[data-checklist-item]');
                row.querySelector('input[name="inline_file_count[]"]').value = event.target.files.length;
            }
        });
        editor.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button) { return; }
            const row = button.closest('[data-checklist-item]');
            if (button.hasAttribute('data-checklist-remove') && row) {
                let next = row.nextElementSibling;
                const number = row.querySelector('[data-checklist-number]').textContent;
                const children = row.dataset.depth === '0' && next?.dataset.depth === '1';
                const populated = Array.from(row.querySelectorAll('input:not([type=hidden]), select'))
                    .some(control => control.value && control.value !== '0');
                if ((children || populated) && !window.confirm(children
                    ? `Удалить пункт ${number} со всеми подпунктами и выбранными файлами?`
                    : `Удалить пункт ${number} и его настройки?`)) return;
                if (row.dataset.depth === '0') {
                    while (next?.dataset.depth === '1') {
                        const sibling = next.nextElementSibling;
                        next.remove();
                        next = sibling;
                    }
                }
                row.remove();
                update();
                (next?.querySelector('input[name="inline_item[]"]') || add).focus();
                return;
            }
            const isChild = row && button.hasAttribute('data-checklist-child');
            if ((!isChild && button !== add) || list.children.length >= 40) { return; }
            const item = template.content.firstElementChild.cloneNode(true);
            item.dataset.depth = isChild ? '1' : '0';
            item.querySelector('input[name="inline_depth[]"]').value = item.dataset.depth;
            let before = isChild ? row.nextElementSibling : null;
            while (before?.dataset.depth === '1') {
                before = before.nextElementSibling;
            }
            list.insertBefore(item, before);
            update();
            item.querySelector('input[name="inline_item[]"]').focus();
        });
        update();
    }
    function enableChecklistProgress(section) {
        const card = section.closest('#uw-detail');
        let pending = false;
        section.addEventListener('submit', async event => {
            const form = event.target;
            if (form.elements.namedItem('action')?.value !== 'checklist_progress') return;
            event.preventDefault();
            const status = form.querySelector('[data-checklist-progress-status]');
            status.hidden = false;
            if (pending) {
                status.textContent = 'Дождитесь сохранения предыдущей отметки.';
                return;
            }
            const button = form.querySelector('button[type="submit"]');
            const fields = form.elements;
            const oldVersion = fields.version.value;
            const body = new URLSearchParams(new FormData(form));
            body.set('fragment', '1');
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 15000);
            pending = true;
            button.disabled = true;
            status.textContent = 'Сохраняем отметку…';
            try {
                const response = await fetch(form.getAttribute('action'), {method: 'POST', credentials: 'same-origin',
                    headers: {Accept: 'application/json'}, signal: controller.signal, body});
                const data = await response.json();
                if (!response.ok || !data.ok) {
                    status.textContent = data.error || 'Не удалось сохранить отметку. Проверьте доступ к задаче.';
                    return;
                }
                // Advance only forms for this task based on the same revision. Keep their unsaved input.
                for (const other of card.querySelectorAll('form')) {
                    const version = other.elements.namedItem('version');
                    if (other.elements.namedItem('taskid')?.value === fields.taskid.value && version?.value === oldVersion) {
                        version.value = String(data.version);
                    }
                }
                fields.checked.value = data.checked ? '0' : '1';
                button.textContent = data.checked ? 'Снять отметку' : 'Отметить выполненным';
                const item = form.closest('.uw-task-checklist-entry');
                item.querySelector('[data-checklist-complete]').hidden = !data.checked;
                const deadline = item.querySelector('[data-checklist-deadline]');
                if (deadline) {
                    deadline.classList.toggle('uw-danger', data.late);
                    deadline.firstElementChild.textContent = data.late ? 'Просрочен срок: ' : 'Срок: ';
                }
                section.querySelector('[data-checklist-progress]').textContent = `${data.completed} из ${data.total} выполнено`;
                status.textContent = data.checked ? 'Пункт отмечен выполненным.' : 'Отметка снята.';
            } catch {
                status.textContent = 'Ответ сервера не получен. Проверьте состояние пункта перед повтором.';
            } finally {
                clearTimeout(timeout);
                pending = false;
                button.disabled = false;
            }
        });
    }
    function updateBriefRule(row) {
        const mode = row.querySelector('select[name="brief_display[]"]');
        const name = row.querySelector('[data-brief-mode-name]');
        if (name) { name.textContent = mode.selectedOptions[0].textContent; }
        row.querySelectorAll('[data-brief-rule]').forEach(part => { part.hidden = part.dataset.briefRule !== mode.value; });
    }
    function enableReassignment(panel) {
        const picker = panel.querySelector('[data-recipient-filter]');
        const confirm = panel.querySelector('[data-reassign-confirm]');
        const form = confirm.querySelector('form');
        const {departmentid: department, positionid: position, assigneeid: person} = picker.elements;
        const {positions, people, peers} = JSON.parse(panel.dataset.reassign);
        function populate(field, rows) {
            const previous = field.value;
            field.replaceChildren(field.options[0]);
            rows.forEach(([id, label]) => field.add(new Option(label, id, false, id === previous)));
        }
        function sync(event) {
            populate(position, Object.entries(positions)
                .filter(([, [dept]]) => !department.value || dept === department.value)
                .map(([id, [, label]]) => [id, label]));
            populate(person, Object.entries(people)
                .filter(([, [dept, role]]) => (peers && !department.value || dept === department.value)
                    && (peers && !position.value || role === position.value))
                .map(([id, [, , label]]) => [id, label]));
            confirm.hidden = !person.value || person.value === '0';
            form.querySelector('button').disabled = confirm.hidden;
            for (const field of [department, position, person]) form.elements[field.name].value = field.value;
            if (event) {
                const url = new URL(location.href);
                for (const [key, value] of new FormData(picker)) url.searchParams.set(key, value);
                history.replaceState(history.state, '', url);
            }
        }
        sync();
        picker.querySelector('button').hidden = true;
        picker.addEventListener('change', sync);
        picker.addEventListener('submit', event => { event.preventDefault(); sync(event); });
    }
    function init() {
        const root = document.querySelector('.u-workspace');
        if (!root) { return; }
        // Calendar and section menus are native details. Escape is a workspace
        // behavior, not a feature of a selected theme preset.
        root.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || event.defaultPrevented || !(event.target instanceof Element)
                    || event.target.closest('dialog[open]')) { return; }
            const item = event.target.closest('details.uw-day-tools[open], details.uw-section-menu[open], details.hc-add[open]');
            if (!item) { return; }
            const summary = item.querySelector(':scope > summary');
            if (!summary) { return; }
            event.preventDefault();
            item.open = false;
            summary.focus({preventScroll: true});
        });
        root.querySelectorAll('[data-task-board]').forEach(board => {
            enableBoard(board);
            enableBoardLayout(board);
        });
        root.querySelectorAll('[data-inline-checklist]').forEach(enableInlineChecklist);
        root.querySelectorAll('.uw-task-checklist').forEach(enableChecklistProgress);
        root.querySelectorAll('.uw-brief-field').forEach(updateBriefRule);
        root.addEventListener('change', event => {
            if (event.target.name === 'brief_display[]') {
                updateBriefRule(event.target.closest('.uw-brief-field'));
            }
        });
        root.querySelectorAll('[data-meeting-check]').forEach(panel => {
            const form = panel.closest('form');
            enableAvailability(panel);
            form.addEventListener('change', event => {
                if (['meetingfreq', 'meetingends', 'meetingallday'].includes(event.target.name)) { updateMeetingForm(form); }
            });
            updateMeetingForm(form);
        });
        root.querySelectorAll('[data-people-picker]').forEach(picker => {
            const options = [...picker.querySelectorAll('[data-person-option]')];
            const search = picker.querySelector('[data-people-search]');
            const count = picker.querySelector('[data-people-count]');
            search.addEventListener('input', () => {
                const query = search.value.trim().toLocaleLowerCase('ru');
                options.forEach(option => { option.hidden = !option.textContent.toLocaleLowerCase('ru').includes(query); });
            });
            picker.addEventListener('change', () => {
                count.textContent = picker.querySelectorAll('input:checked').length;
            });
        });
        root.querySelectorAll('[data-booking-slots]').forEach(section => {
            const list = section.querySelector('[data-booking-list]');
            const add = section.querySelector('[data-booking-add]');
            const template = section.querySelector('template');
            add.hidden = false;
            add.disabled = list.children.length >= 11;
            add.addEventListener('click', () => {
                if (list.children.length >= 11) { return; }
                list.appendChild(template.content.cloneNode(true));
                updateMeetingForm(section.closest('form'));
                list.lastElementChild.querySelector('input').focus();
                add.disabled = list.children.length >= 11;
            });
            list.addEventListener('click', event => {
                const remove = event.target.closest('[data-booking-remove]');
                if (!remove) { return; }
                remove.closest('.uw-booking-slot').remove();
                add.disabled = false;
                add.focus();
            });
        });
        root.querySelectorAll('[data-meeting-person-filter]').forEach(people => {
            const field = people.closest('fieldset');
            const list = field.querySelector('.uw-meeting-people');
            const picker = document.createElement('details');
            picker.className = 'uw-invite';
            picker.innerHTML = '<summary></summary><div><small>Все сотрудники</small></div>';
            field.append(picker);
            const summary = picker.firstChild;
            const box = picker.lastChild;
            box.append(people.closest('label'), list);
            people.placeholder = 'Имя или фамилия';
            const rows = [...list.querySelectorAll('[data-meeting-person]')];
            const empty = document.createElement('p');
            empty.textContent = 'Сотрудники не найдены';
            box.append(empty);
            function refresh() {
                const terms = people.value.toLowerCase().trim().split(/\s+/);
                const names = [];
                rows.forEach(row => {
                    const name = row.textContent.trim();
                    row.hidden = !terms.every(term => name.toLowerCase().includes(term));
                    if (row.querySelector('input').checked) names.push(name);
                });
                summary.textContent = names.length ? names.slice(0, 2).join(', ') +
                    (names.length > 2 ? '  +' + (names.length - 2) : '') : 'Выберите сотрудников';
                summary.title = names.join(', ');
                empty.hidden = rows.some(row => !row.hidden);
            }
            people.addEventListener('input', refresh);
            list.addEventListener('change', refresh);
            people.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
            picker.addEventListener('keydown', e => {
                if (e.key === 'Escape' && picker.open) {
                    e.preventDefault();
                    e.stopPropagation();
                    picker.open = false;
                    summary.focus();
                }
            });
            picker.addEventListener('toggle', () => {
                if (picker.open) people.focus();
                else { people.value = ''; refresh(); }
            });
            document.addEventListener('click', e => { if (!picker.contains(e.target)) picker.open = false; });
            refresh();
        });
        root.querySelectorAll('[data-reassign]').forEach(enableReassignment);
        const type = root.querySelector('select[name="kind"]');
        function updateKind() {
            root.querySelectorAll('[data-kind]').forEach(el => {
                el.hidden = el.dataset.kind !== type.value;
                el.querySelectorAll('input,select,textarea').forEach(input => { input.disabled = el.hidden; });
            });
            const repeat = root.querySelector('[data-repeat-section]');
            if (repeat) {
                repeat.hidden = type.value === 'retraining';
                repeat.querySelectorAll('input,textarea').forEach(input => { input.disabled = repeat.hidden; });
            }
        }
        if (type) { type.addEventListener('change', updateKind); updateKind(); }
        root.querySelectorAll('[data-task-assignment]').forEach(enableAssignment);
        root.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button) { return; }
            if (button.hasAttribute('data-add-brief-field')) {
                const container = root.querySelector('[data-brief-fields]');
                if (container.children.length < 24) {
                    const template = root.querySelector('[data-brief-field]');
                    container.appendChild(template.content.cloneNode(true));
                    updateBriefRule(container.lastElementChild);
                    container.lastElementChild.querySelector('[name="brief_label[]"]').focus();
                }
            }
            if (button.hasAttribute('data-remove-brief-field')) {
                const row = button.closest('.uw-brief-field');
                if (row.parentElement.children.length > 1) { row.remove(); }
            }
            if (button.hasAttribute('data-add-field') || button.hasAttribute('data-add-level')) {
                const isField = button.hasAttribute('data-add-field');
                const container = root.querySelector(isField ? '[data-builder]' : '[data-rule-levels]');
                const maximum = isField ? 40 : 5;
                if (container.children.length >= maximum) { return; }
                const template = root.querySelector(isField ? '[data-field-template]' : '[data-level-template]');
                const fragment = template.content.cloneNode(true);
                const key = fragment.querySelector('input[name="fieldkey[]"]');
                if (key) { key.value = 'f_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10); }
                container.appendChild(fragment);
                container.lastElementChild.querySelector('input:not([type="hidden"]),select').focus();
            }
            if (button.hasAttribute('data-remove-row')) {
                const row = button.closest('.uw-builder-row');
                if (row.parentElement.hasAttribute('data-builder') && row.parentElement.children.length <= 1) { return; }
                row.remove();
            }
            if (button.hasAttribute('data-move-up')) {
                const row = button.closest('.uw-builder-row');
                if (row.previousElementSibling) { row.parentElement.insertBefore(row, row.previousElementSibling); }
            }
        });
        root.querySelectorAll('input[type="file"][accept]').forEach(input => {
            const preview = input.closest('form').querySelector('[data-photo-preview]');
            if (!preview) { return; }
            let urls = [];
            input.addEventListener('change', () => {
                urls.forEach(url => URL.revokeObjectURL(url)); urls = []; preview.replaceChildren();
                Array.from(input.files).slice(0, 5).forEach(file => {
                    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) { return; }
                    const img = document.createElement('img');
                    const url = URL.createObjectURL(file); urls.push(url); img.src = url; img.alt = file.name;
                    preview.appendChild(img);
                });
            });
            window.addEventListener('pagehide', () => urls.forEach(url => URL.revokeObjectURL(url)), {once: true});
        });
        const panel = root.querySelector('#uw-editor') || root.querySelector('#uw-detail');
        const error = document.querySelector('[data-workspace-error]');
        if (error) {
            error.focus();
        } else if (panel && !location.hash) {
            panel.scrollIntoView({block: 'start', behavior: 'auto'});
        }
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
}());
