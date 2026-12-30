(() => {
    const box = document.querySelector('#questions');
    if (!box) return;
    const add = document.querySelector('#addquestion');
    const refresh = () => {
        add.disabled = box.children.length >= 30;
        [...box.children].forEach((row,i) => {
            row.querySelector('legend').textContent = 'Вопрос ' + (i+1);
            row.querySelectorAll('[name]').forEach(el => {
                el.name = el.name.replace(/^questions\[\d+\]/, 'questions['+i+']');
            });
            row.querySelector('textarea').parentElement.style.display =
                ['choice','many'].includes(row.querySelector('select').value) ? 'block' : 'none';
            row.querySelector('[data-remove]').disabled = box.children.length === 1;
        });
    };
    add.onclick = () => {
        const row = box.firstElementChild.cloneNode(true);
        row.querySelector('input').value = '';
        row.querySelector('textarea').value = '';
        row.querySelector('select').selectedIndex = 0;
        row.querySelector('[type=checkbox]').checked = true;
        box.append(row);
        refresh();
        row.querySelector('input').focus();
    };
    box.onclick = e => {
        if (e.target.matches('[data-remove]')) {
            e.target.closest('fieldset').remove();
            refresh();
        }
    };
    box.onchange = refresh;
    refresh();
    const search = document.querySelector('#findperson');
    if (!search) return;
    const publish = search.form.querySelector('button[value=publish]');
    const dirty = () => {
        publish.disabled = true;
        publish.textContent = 'Сначала сохраните изменения';
    };
    ['input','change'].forEach(event => box.closest('form').addEventListener(event,dirty));
    box.addEventListener('click',e => { if (e.target.matches('[data-remove]')) dirty(); });
    add.addEventListener('click',dirty);
    search.oninput = () => document.querySelectorAll('#people label').forEach(label => {
        label.classList.toggle('d-block',label.textContent.toLowerCase().includes(search.value.trim().toLowerCase()));
        label.hidden = !label.classList.contains('d-block');
    });
})();
