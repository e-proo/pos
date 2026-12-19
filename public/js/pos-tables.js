(() => {
    const config = document.getElementById('pos-table-config');
    if (!config) return;

    const labels = config.dataset;
    const collator = new Intl.Collator(document.documentElement.lang || 'en', {numeric: true, sensitivity: 'base'});
    const digits = '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹';
    const normalize = value => value.normalize('NFKD').replace(/[\u061c\u200e\u200f\u0640\p{M}]/gu, '')
        .replace(/[٠-٩۰-۹]/g, char => String(digits.indexOf(char) % 10)).trim().toLocaleLowerCase();
    const el = (tag, css, text) => {
        const node = document.createElement(tag);
        if (css) node.className = css;
        if (text != null) node.textContent = text;
        return node;
    };
    const button = (text, css = 'btn btn-default btn-sm') => {
        const node = el('button', css, text);
        node.type = 'button';
        return node;
    };
    const content = cell => {
        const marked = cell.querySelector('[data-amount], .pos-stock-cell-value, .pos-table-value');
        if (marked) return marked.textContent.trim();
        return Array.from(cell.childNodes).filter(node => node.nodeType !== 1 ||
            !node.matches('[aria-hidden="true"], details, form, input, select')).map(node => node.textContent).join(' ').trim();
    };

    document.querySelectorAll('table[data-pos-grid]:not(.pos-grid-active)').forEach((table, index) => {
        const mode = table.dataset.posGrid;
        const header = table.tHead?.rows;
        if (mode === 'style' || header?.length !== 1 || table.tBodies.length !== 1) return;
        const columns = Array.from(header[0].cells);
        const body = table.tBodies[0];
        const rows = Array.from(body.rows);
        if (!columns.length || !rows.length || rows.some(row =>
            row.cells.length !== columns.length || Array.from(row.cells).some(cell => cell.colSpan !== 1 || cell.rowSpan !== 1))) return;

        if (!table.id) table.id = `pos-grid-${index + 1}`;
        table.classList.add('pos-grid-active');
        const wrapper = el('div', 'pos-table-shell');
        let viewport = table.parentElement;
        if (viewport.matches('.table-responsive, .report-overflow, .table-wrap') && viewport.children.length === 1) {
            viewport.before(wrapper);
            wrapper.append(viewport);
        } else {
            viewport = el('div');
            table.before(wrapper);
            wrapper.append(viewport);
            viewport.append(table);
        }
        viewport.classList.add('pos-table-viewport');
        viewport.setAttribute('tabindex', '0');
        viewport.setAttribute('role', 'region');
        if (table.hasAttribute('aria-labelledby')) {
            viewport.setAttribute('aria-labelledby', table.getAttribute('aria-labelledby'));
        } else {
            viewport.setAttribute('aria-label', table.getAttribute('aria-label') || labels.table);
        }

        const toolbar = el('div', 'pos-table-toolbar print_hide');
        const local = mode !== 'server';
        const pageSize = el('select', 'form-control input-sm');
        let limit = 15;
        const search = el('input', 'form-control input-sm');
        search.type = 'search';
        search.placeholder = mode === 'page' ? labels.pageSearch : labels.search;
        search.setAttribute('aria-label', search.placeholder);
        search.setAttribute('aria-controls', table.id);
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter') event.preventDefault();
        });
        if (local) toolbar.append(search);

        const chooser = el('details', 'pos-table-columns');
        const summary = el('summary', 'btn btn-default btn-sm', labels.columns);
        const menu = el('div', 'pos-table-column-list');
        chooser.append(summary, menu);
        toolbar.append(chooser);
        chooser.addEventListener('keydown', event => {
            if (event.key === 'Escape' && chooser.open) {
                chooser.open = false;
                summary.focus();
            }
        });

        const footer = el('div', 'pos-table-pagination print_hide');
        const status = el('span', 'pos-table-status');
        status.setAttribute('role', 'status');
        const prev = button(labels.previous);
        const next = button(labels.next);
        prev.setAttribute('aria-controls', table.id);
        next.setAttribute('aria-controls', table.id);
        const nav = el('div', 'pos-table-steps');
        nav.append(prev, next);
        footer.append(status, nav);
        nav.hidden = mode !== 'local';
        const empty = el('p', 'pos-table-empty print_hide', labels.empty);
        empty.hidden = true;

        const names = columns.map(column => column.textContent.trim());
        const data = rows.map((row, order) => ({
            row,
            order,
            text: normalize(Array.from(row.cells).map(cell => content(cell)).join(' ')),
            keys: Array.from(row.cells).map(cell => normalize(cell.dataset.sortValue ?? content(cell)))
        }));
        let page = 0;
        let sortIndex = -1;
        let sign = 1;
        const refresh = () => {
            const query = normalize(search.value).split(/\s+/).filter(Boolean);
            const matches = data.filter(({text}) => {
                return query.every(word => text.includes(word));
            });
            if (local && sortIndex >= 0) {
                matches.sort((a, b) => {
                    const left = a.keys[sortIndex]; const right = b.keys[sortIndex];
                    const pattern = /^[+-]?\d+(?:\.\d+)?$/;
                    const order = pattern.test(left) && pattern.test(right)
                        ? Number(left) - Number(right) : collator.compare(left, right);
                    return sign * order || a.order - b.order;
                });
            }
            if (local && sortIndex >= 0) {
                const ordered = document.createDocumentFragment();
                matches.forEach(record => ordered.append(record.row));
                body.append(ordered);
            }
            const size = mode === 'local' ? limit : Math.max(1, matches.length);
            page = Math.min(page, Math.max(0, Math.ceil(matches.length / size) - 1));
            const start = page * size;
            const shown = new Set(matches.slice(start, start + size).map(record => record.row));
            rows.forEach(row => row.classList.toggle('pos-grid-hidden', !shown.has(row)));
            Array.from(shown).forEach((row, i) => row.classList.toggle('pos-grid-stripe', i % 2 === 0));
            status.textContent = labels.showing.replace('{0}', matches.length ? start + 1 : 0)
                .replace('{1}', start + shown.size).replace('{2}', matches.length);
            empty.hidden = shown.size > 0;
            nav.hidden = mode !== 'local' || matches.length <= size;
            prev.disabled = page === 0;
            next.disabled = start + size >= matches.length;
        };

        columns.forEach((column, i) => {
            if (!names[i]) return;
            if (local && !column.hasAttribute('data-pos-nosort') && !column.querySelector('a, button, input, select')) {
                const sort = button(null, 'pos-table-sort');
                sort.append(...Array.from(column.childNodes), el('span', 'pos-table-sort-mark'));
                sort.lastChild.setAttribute('aria-hidden', 'true');
                column.append(sort);
                column.setAttribute('aria-sort', 'none');
                sort.addEventListener('click', () => {
                    sign = sortIndex === i ? -sign : 1;
                    sortIndex = i;
                    columns.filter(head => head.hasAttribute('aria-sort')).forEach(head =>
                        head.setAttribute('aria-sort', head === column ? (sign > 0 ? 'ascending' : 'descending') : 'none'));
                    page = 0;
                    refresh();
                });
            }
            if (i === 0 || column.hasAttribute('data-pos-essential') ||
                rows.some(row => row.cells[i].querySelector('a, button, input, select, textarea, details'))) return;
            const label = el('label');
            const check = el('input');
            check.type = 'checkbox';
            check.checked = true;
            label.append(check, el('span', '', names[i]));
            menu.append(label);
            check.addEventListener('change', () => {
                [column, ...rows.map(row => row.cells[i])].forEach(cell =>
                    cell.classList.toggle('pos-grid-hidden', !check.checked));
            });
        });
        chooser.hidden = menu.children.length === 0;
        if (mode === 'local' && rows.length > limit) {
            [15, 25, 50].forEach(size => {
                const option = el('option', '', labels.rows.replace('{0}', size));
                option.value = size;
                pageSize.append(option);
            });
            pageSize.setAttribute('aria-label', labels.rows.replace('{0}', '').trim());
            pageSize.setAttribute('aria-controls', table.id);
            toolbar.append(pageSize);
            pageSize.addEventListener('change', () => {
                limit = Number(pageSize.value);
                page = 0;
                refresh();
            });
        }
        if (local || !chooser.hidden) wrapper.prepend(toolbar);
        if (local) wrapper.append(empty, footer);
        search.addEventListener('input', () => { page = 0; refresh(); });
        prev.addEventListener('click', () => { page -= 1; refresh(); });
        next.addEventListener('click', () => { page += 1; refresh(); });
        refresh();
    });
})();
