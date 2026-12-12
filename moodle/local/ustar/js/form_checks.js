// Browser feedback only. Submission and permission checks stay on the server.
(() => {
    'use strict';
    function validate(form, check) {
        let invalid;
        function clear() {
            if (invalid) invalid.setCustomValidity('');
            invalid = null;
        }
        form.addEventListener('input', clear);
        form.addEventListener('submit', event => {
            const problem = check();
            if (!problem) return;
            event.preventDefault();
            invalid = problem[0];
            invalid.setCustomValidity(problem[1]);
            invalid.reportValidity();
        });
    }

    function init() {
        const recipient = document.querySelector('.u-ux-tools input[name="recipients[]"]');
        if (recipient?.form) validate(recipient.form, () => {
            if (!recipient.form.querySelector('input[name="recipients[]"]:checked')) {
                return [recipient, 'Выберите хотя бы одного получателя.'];
            }
        });
        const person = document.getElementById('u-fr-user');
        if (person) {
            const panels = document.querySelectorAll('.u-forced-retraining-page .u-fr-panel ~ .u-fr-panel');
            const original = person.querySelector('option[selected]')?.value || '';
            const sync = () => panels.forEach(panel => { panel.hidden = person.value !== original; });
            person.addEventListener('change', sync);
            window.addEventListener('pageshow', sync);
            sync();
            const assignment = document.querySelector('.u-fr-form');
            const topics = assignment?.querySelectorAll('input[name="policyids[]"]');
            if (topics?.length) validate(assignment, () => {
                if (![...topics].some(item => item.checked)) return [topics[0], 'Выберите хотя бы одну тему.'];
                if (!assignment.elements.reason.value.trim()) return [assignment.elements.reason, 'Укажите причину.'];
            });
        }
        const form = document.querySelector('.u-library input[value="savecheck"]')?.form;
        if (!form) return;
        const groups = [...form.querySelectorAll('.u-library__questionedit')];
        const counter = document.createElement('p');
        counter.className = 'u-muted';
        if (groups.length) groups[0].before(counter);
        const updateProgress = () => {
            const filled = groups.filter(group => group.querySelector('textarea').value.trim()).length;
            counter.textContent = 'Введено вопросов — ' + filled + ' из ' + groups.length;
        };
        groups.forEach((group, index) => {
            const block = document.createElement('details');
            const summary = document.createElement('summary');
            summary.className = 'u-question-summary';
            block.open = index === 0;
            group.before(block);
            block.append(summary, group);
            const title = group.querySelector('textarea');
            const sync = () => {
                const value = title.value.trim();
                summary.textContent = 'Вопрос ' + (index + 1) + (value ? ' · ' + value.slice(0, 70) : '');
            };
            sync();
            title.addEventListener('input', () => { sync(); updateProgress(); });
            group.addEventListener('invalid', () => { block.open = true; }, true);
        });
        updateProgress();
        const {targetref, topic, questioncount} = form.elements;
        const toggle = () => {
            topic.required = targetref.value === 'topic';
            topic.disabled = !topic.required;
            topic.closest('label').hidden = topic.disabled;
        };
        targetref.addEventListener('change', toggle);
        toggle();
        validate(form, () => {
            let count = 0;
            for (const group of form.querySelectorAll('.u-library__questionedit')) {
                const text = group.querySelector('textarea');
                const fields = [...group.querySelectorAll('input[maxlength]')];
                const values = fields.map(field => field.value.trim());
                if (!text.value.trim()) {
                    if (values.some(Boolean)) return [text, 'Укажите текст вопроса или удалите ответы.'];
                    continue;
                }
                count++;
                const correct = group.querySelector('input[type=radio]:checked');
                const used = new Set();
                for (const [i, value] of values.entries()) {
                    if (!value && (i < 2 || values.slice(i + 1).some(Boolean))) {
                        return [fields[i], 'Заполните минимум два варианта подряд без пропусков.'];
                    }
                    if (!value) break;
                    if (used.has(value)) return [fields[i], 'Варианты ответа должны различаться.'];
                    used.add(value);
                }
                if (!correct || !values[correct.value]) {
                    return [correct || group.querySelector('input[type=radio]'), 'Отметьте заполненный ответ.'];
                }
            }
            if (Number(questioncount.value) > count) {
                return [questioncount, 'Заполнено вопросов — ' + count + '. Уменьшите число или добавьте вопросы.'];
            }
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
