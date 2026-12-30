(() => {
    'use strict';
    const conflict = 'Выберите разных сотрудников для исполнения и наблюдения за пунктом.';
    function lockDuplicate(source, target) {
        for (const option of target.options) {
            if (option.dataset.ustarConflict === '1') {
                option.disabled = false;
                delete option.dataset.ustarConflict;
            }
            if (!source.disabled && !target.disabled && source.value !== '' && source.value !== '0'
                    && option.value === source.value && option.value !== target.value && !option.disabled) {
                option.disabled = true;
                option.dataset.ustarConflict = '1';
            }
        }
    }
    function syncPair(assignee, observer) {
        if (!assignee || !observer) return null;
        lockDuplicate(assignee, observer);
        lockDuplicate(observer, assignee);
        const duplicate = !assignee.disabled && !observer.disabled && assignee.value !== '' && assignee.value !== '0'
            && assignee.value === observer.value;
        if (duplicate) {
            observer.setCustomValidity(conflict);
            observer.dataset.ustarConflictValidity = '1';
        } else if (observer.dataset.ustarConflictValidity === '1') {
            observer.setCustomValidity('');
            delete observer.dataset.ustarConflictValidity;
        }
        return duplicate ? observer : null;
    }
    function validatePairs(form) {
        let invalid = null;
        for (const row of form.querySelectorAll('[data-checklist-item]')) {
            const bad = syncPair(row.querySelector('select[name="inline_assignee[]"]'), row.querySelector('select[name="inline_observer[]"]'));
            if (bad && !invalid) invalid = bad;
        }
        return syncPair(form.querySelector('select[name="itemassignee"]'), form.querySelector('select[name="itemobserver"]')) || invalid;
    }
    function showReason(form, field, message) {
        let notice = form.querySelector('[data-task-reason-error]');
        if (!notice) {
            notice = document.createElement('p');
            notice.dataset.taskReasonError = '';
            notice.className = 'uw-notice';
            notice.setAttribute('role','alert');
            field.closest('label').after(notice);
        }
        notice.textContent = message;
        notice.hidden = false;
        field.focus();
    }
    function clearReason(form) {
        const notice = form.querySelector('[data-task-reason-error]');
        if (notice) notice.hidden = true;
    }
    function ownDisabled(field, disabled) {
        if (!field) return;
        if (disabled && !field.disabled) {
            field.disabled = true;
            field.dataset.ustarCreateDisabled = '1';
        } else if (!disabled && field.dataset.ustarCreateDisabled === '1') {
            field.disabled = false;
            delete field.dataset.ustarCreateDisabled;
        }
    }
    function ownValidity(field, message) {
        if (!field) return;
        if (message) {
            field.setCustomValidity(message);
            field.dataset.ustarCreateValidity = '1';
        } else if (field.dataset.ustarCreateValidity === '1') {
            field.setCustomValidity('');
            delete field.dataset.ustarCreateValidity;
        }
    }
    function createState(form) {
        const f = name => form.elements?.[name];
        if (f('action')?.value !== 'create') return null;
        const kind = f('kind')?.value || 'task';
        const parent = Number(f('parentid')?.value || 0) > 0;
        const formurl = form.getAttribute?.('action');
        const report = Number(f('briefreport')?.value || (formurl ? new URL(formurl, location.href).searchParams.get('briefreport') : 0)) > 0;
        const mode = f('targetmode')?.value || 'person';
        const repeat = f('repeat');
        const date = f('duedate');
        const clock = f('dueclock');
        const end = f('enddate');
        const coworkers = [...form.querySelectorAll('input[name="coworkers[]"]')];
        const observers = [...form.querySelectorAll('input[name="observers[]"]')];
        ownDisabled(repeat, parent || report || kind === 'retraining');
        for (const field of [...coworkers, ...observers]) ownDisabled(field, kind === 'retraining');
        const repeating = !!(repeat?.checked && !repeat.disabled);
        const needsDate = repeating || kind === 'retraining';
        if (date) date.required = needsDate;
        if (clock) clock.required = needsDate || !!date?.value;
        if (end) {
            end.required = repeating;
            end.min = repeating && date?.value ? date.value : '';
        }
        const template = f('templateid');
        const policy = f('policyid');
        ownValidity(template, kind === 'checklist' && (!template?.value || template.value === '0') ? 'Выберите шаблон чек-листа.' : '');
        ownValidity(policy, kind === 'retraining' && (!policy?.value || policy.value === '0') ? 'Выберите материал для повторного обучения.' : '');
        const activeIds = fields => fields.filter(item => item.checked && !item.disabled).map(item => item.value);
        const co = activeIds(coworkers), obs = activeIds(observers);
        const weekdays = [...form.querySelectorAll('input[name="weekdays[]"]')];
        const days = activeIds(weekdays);
        const weekday = date?.value ? String(new Date(date.value + 'T12:00:00Z').getUTCDay() || 7) : '';
        const exclusions = (f('excludedates')?.value || '').split(/\r?\n/).map(x => x.trim());
        let error = '';
        let field = null;
        if (mode !== 'person' && (parent || report || kind === 'retraining')) {
            error = 'Для подзадачи, поручения по отчёту или повторного обучения выберите одного сотрудника.';
        } else if (needsDate && !date?.value) { error = 'Укажите дату начала или срок задачи.'; field = date; }
        else if ((needsDate || date?.value) && !clock?.value) { error = 'Укажите время исполнения.'; field = clock; }
        else if (repeating && (!end?.value || end.value < date.value)) { error = 'Дата завершения серии не может быть раньше даты начала.'; field = end; }
        else if (repeating && weekdays.length && !days.length) { error = 'Выберите хотя бы один рабочий день серии.'; }
        else if (repeating && weekdays.length && !days.includes(weekday)) { error = 'Дата начала должна приходиться на выбранный рабочий день.'; field = date; }
        else if (repeating && exclusions.includes(date.value)) { error = 'Дата начала указана в исключённых датах серии.'; field = date; }
        else if (kind === 'checklist' && (!template?.value || template.value === '0')) { error = 'Выберите шаблон чек-листа.'; field = template; }
        else if (kind === 'retraining' && (!policy?.value || policy.value === '0')) { error = 'Выберите материал для повторного обучения.'; field = policy; }
        else if (co.some(id => obs.includes(id))) { error = 'Один сотрудник не может одновременно быть соисполнителем и наблюдателем задачи.'; }
        else if (mode === 'person' && [...co, ...obs].includes(f('assigneeid')?.value)) { error = 'Основного исполнителя не нужно повторно включать в соисполнители или наблюдатели.'; }
        else if (new Set([...co,...obs]).size > 30) { error = 'Выберите до 30 соисполнителей и наблюдателей.'; }
        return {error,field};
    }
    function showCreateError(form, state) {
        let notice = form.querySelector('[data-task-create-error]');
        if (!state?.error) { if (notice) notice.hidden = true; return; }
        if (!notice) {
            notice = document.createElement('p');
            notice.dataset.taskCreateError = '';
            notice.className = 'uw-notice';
            notice.setAttribute('role','alert');
            form.prepend(notice);
        }
        notice.textContent = state.error;
        notice.hidden = false;
        if (state.field && !state.field.disabled) state.field.focus();
    }
    function init() {
        document.querySelectorAll('form.uw-form').forEach(form => {validatePairs(form);createState(form);});
        document.addEventListener('change', event => {
            const form = event.target.closest('form.uw-form');
            if (form && ['inline_assignee[]','inline_observer[]','itemassignee','itemobserver'].includes(event.target.name)) validatePairs(form);
            const editor = event.target.closest('[data-task-assignment]');
            const creation = form?.elements?.action?.value === 'create' ? form : editor?.querySelector?.('[data-assignment-body] form');
            if (creation) {
                const state = createState(creation);
                if (!state?.error) showCreateError(creation,state);
            }
        });
        document.addEventListener('input', event => {
            if (event.target.name === 'comment') {
                const form = event.target.closest('form.uw-form');
                if (form) clearReason(form);
            }
        });
        document.addEventListener('submit', event => {
            const form = event.target;
            if (!form.matches('form.uw-form')) return;
            const bad = validatePairs(form);
            if (bad) {
                event.preventDefault();
                event.stopImmediatePropagation();
                bad.reportValidity();
                return;
            }
            const state = createState(form);
            if (state) {
                showCreateError(form,state);
                if (state.error) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
                return;
            }
            if (form.querySelector('input[name="action"]')?.value !== 'transition') return;
            const action = event.submitter?.name === 'taskaction' ? event.submitter.value
                : form.querySelector('input[name="taskaction"]')?.value;
            const comment = form.querySelector('textarea[name="comment"]');
            clearReason(form);
            if (comment && (action === 'cancel' || action === 'return') && !comment.value.trim()) {
                event.preventDefault();
                event.stopImmediatePropagation();
                showReason(form, comment, action === 'cancel' ? 'Укажите причину отмены.' : 'Укажите, что нужно доработать.');
            }
        }, true);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true});
    else init();
})();
