(() => {
    const element = (tag, text) => {
        const node = document.createElement(tag);
        node.textContent = text || '';
        return node;
    };
    document.querySelectorAll('table[data-report]').forEach(table => {
        const headers = Array.from(table.tHead.rows[0].cells, cell => cell.textContent.trim());
        const rows = Array.from(table.tBodies[0].rows, row => Array.from(row.cells, cell => cell.textContent.trim()));
        if (!rows.length || rows[0].length !== headers.length) return;
        const controls = element('div');
        controls.className = 'uw-actions';
        controls.style.cssText = 'display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-block:12px';
        table.parentElement.style.overflowX = 'auto';
        const chart = element('div');
        chart.setAttribute('aria-live', 'polite');
        const view = element('select');
        view.setAttribute('aria-label', 'Вид отчёта');
        ['Таблица', 'Полосы', 'Точечная диаграмма'].forEach(label => view.add(new Option(label)));
        const metric = element('select');
        metric.setAttribute('aria-label', 'Показатель');
        headers.forEach((name, i) => {
            if (i && rows.every(row => Number.isFinite(Number(row[i])))) metric.add(new Option(name, String(i)));
        });
        if (!metric.length) return;
        for (const select of [view,metric]) {
            select.className = 'form-control';
            select.style.cssText = 'width:auto;max-width:100%;min-height:44px';
        }
        const draw = () => {
            chart.replaceChildren();
            metric.hidden = !view.selectedIndex;
            table.hidden = !!view.selectedIndex;
            table.style.display = table.hidden ? 'none' : '';
            if (!table.hidden) return;
            const i = Number(metric.value);
            const max = headers[i].includes('%') ? 100 : Math.max(1, ...rows.map(row => Number(row[i])));
            chart.append(element('h4', headers[i] + ' · 0–' + max));
            [...rows].sort((a,b) => b[i]-a[i]).forEach(row => {
                const label = element('div', row[0] + ' · ' + row[i]);
                const track = element('div');
                track.style.cssText = 'background:#8882;border-radius:8px;margin:6px 6px 16px;height:12px';
                const mark = element('div');
                mark.style.cssText = 'height:12px;border-radius:8px;background:var(--u-brand,#ad3654)';
                const width = (100 * Number(row[i]) / max) + '%';
                if (view.selectedIndex === 1) mark.style.width = width;
                else Object.assign(mark.style,{width:'12px',marginLeft:width,transform:'translateX(-50%)'});
                track.append(mark);
                chart.append(label,track);
            });
        };
        view.onchange = metric.onchange = draw;
        const save = element('button',table.dataset.report.startsWith('brief-') ? 'Сводка · CSV' : 'Скачать CSV');
        save.className = 'u-btn';
        save.type = 'button';
        save.onclick = () => {
            const quote = value => '"' + (/^[\s\u0000-\u001f]*[=+@-]/.test(value) ? "'" : '') + value.replaceAll('"','""') + '"';
            const csv = [headers,...rows].map(row => row.map(quote).join(';')).join('\r\n');
            const a = element('a');
            a.download = table.dataset.report + '.csv';
            a.href = URL.createObjectURL(new Blob(['\uFEFF',csv],{type:'text/csv;charset=utf-8'}));
            a.click();
            setTimeout(() => URL.revokeObjectURL(a.href),1000);
        };
        controls.append(view,metric,save);
        table.before(controls,chart);
        draw();
    });
})();
