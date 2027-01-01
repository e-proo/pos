(() => {
    'use strict';
    const root = document.getElementById('reportWorkspace');
    if (!root) return;
    const byId = id => document.getElementById('rw-' + id);
    const sidebar = byId('sidebar'), menu = byId('menu'), overlay = byId('overlay');
    const toggle = open => {
        sidebar.classList.toggle('open', open);
        menu.setAttribute('aria-expanded', String(open));
        overlay.hidden = !open;
        if (open) sidebar.querySelector('a')?.focus();
        else menu.focus();
    };
    menu.addEventListener('click', () => toggle(menu.getAttribute('aria-expanded') !== 'true'));
    overlay.addEventListener('click', () => toggle(false));
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && menu.getAttribute('aria-expanded') === 'true') toggle(false);
    });

    const search = byId('search');
    if (search) {
        const groups = byId('groups'), results = byId('search-results');
        const cards = Array.from(results.querySelectorAll('[data-report-search]'));
        search.addEventListener('input', () => {
            const term = search.value.trim().toLocaleLowerCase();
            if (groups) {
                groups.hidden = !!term;
                results.hidden = !term;
            }
            let matches = 0;
            cards.forEach(card => {
                const found = card.dataset.reportSearch.toLocaleLowerCase().includes(term);
                card.hidden = !found;
                if (found) matches++;
            });
            byId('no-results').hidden = !term || matches > 0;
        });
    }

    const form = byId('filter');
    if (form) {
        const kind = form.dataset.kind, mode = form.dataset.mode;
        const time = form.dataset.time === '1';
        const start = byId('start'), end = byId('end'), discount = byId('discount'), discountType = byId('discount-type');
        const read = () => Object.fromEntries(new FormData(form));
        const applied = read();
        const date = value => time ? value.replace('T', ' ') + (value.length === 16 ? ':00' : '') : value;
        const href = (values, nextMode) => {
            const base = nextMode === 'chart' ? form.dataset.chartRoute : form.dataset.route;
            let params;
            if (kind === 'inventory') params = [values.location || 'all', values.count || 'all'];
            else {
                params = [date(values.start), date(values.end)];
                switch (kind) {
                    case 'customer': params.push(values.entity, values.sale, values.payment || 'all'); break;
                    case 'employee':
                    case 'supplier': params.push(values.entity, values.sale); break;
                    case 'discountSpecific': params.push(values.discount, values.sale, values['discount-type']); break;
                    case 'payment': params.push(values.sale || 'complete', values.location || 'all'); break;
                    case 'expense': params.push('complete'); break;
                    case 'receive': params.push(values.receive || 'all', values.location || 'all'); break;
                    default: params.push(values.sale || 'complete', values.location || 'all');
                        if (kind === 'discountSummary' || kind === 'itemSale') params.push(values['discount-type'] || '0');
                }
            }
            return base + '/' + params.map(v => encodeURIComponent(v)).join('/');
        };
        const markPeriod = button => form.querySelectorAll('.rw-periods button').forEach(b => b.classList.toggle('active', b === button));
        form.querySelectorAll('[data-start]').forEach(button => button.addEventListener('click', () => {
            start.value = button.dataset.start + (time ? 'T00:00:00' : '');
            end.value = button.dataset.end + (time ? 'T23:59:59' : '');
            markPeriod(button);
        }));
        const custom = form.querySelector('[data-custom]');
        custom?.addEventListener('click', () => { markPeriod(custom); start?.focus(); });
        [start, end].forEach(input => input?.addEventListener('change', () => markPeriod(custom)));
        const validate = () => {
            if (start && end) {
                end.setCustomValidity(start.value > end.value ? (document.documentElement.lang.startsWith('ar') ? 'تاريخ النهاية يسبق البداية.' : 'End date precedes start date.') : '');
            }
            if (discount && discountType) {
                if (discountType.value === '0') discount.max = 100;
                else discount.removeAttribute('max');
            }
            return form.reportValidity();
        };
        [start, end].forEach(input => input?.addEventListener('input', () => end.setCustomValidity('')));
        discountType?.addEventListener('change', validate);
        form.addEventListener('submit', e => {
            e.preventDefault();
            if (validate()) location.assign(href(read(), mode));
        });
        byId('reset')?.addEventListener('click', () => {
            form.reset();
            const buttons = form.querySelectorAll('[data-start]');
            if (buttons.length >= 3) buttons[2].click();
            const defaults = {sale:kind === 'itemSale' ? 'sales' : 'complete', location:'all', count:'all', receive:'all', payment:'all', 'discount-type':kind === 'itemSale' ? 'all' : '0'};
            Object.entries(defaults).forEach(([key, value]) => { if (byId(key)) byId(key).value = value; });
            if (byId('entity')) byId('entity').value = '';
            if (discount) discount.value = '10';
            if (end) end.setCustomValidity('');
        });
        document.querySelectorAll('[data-rw-mode]').forEach(link => {
            if (!applied.start || !applied.end) return;
            link.href = href(applied, link.dataset.rwMode);
        });
    }
    // Preserve actual Bootstrap Table and signed-in print/export handlers.
    const detailDialog = byId('detail-dialog');
    [byId('detail-close'), byId('detail-done')].forEach(button => button?.addEventListener('click', () => detailDialog.close()));
    const actions = byId('top-actions');
    const pdf = root.querySelector('#financial-tabular-print-launch, #graphical-print-launch');
    if (pdf && actions) actions.append(pdf);
    const graphicExcel = document.getElementById('graphical-excel');
    if (graphicExcel && actions) {
        graphicExcel.classList.add('rw-excel');
        actions.append(graphicExcel);
    }
    const toggleButton = document.getElementById('toggleCostProfitButton');
    const costSummaryKeys = ['cost','profit','total_inventory_value','inventory_currency_breakdown'];
    const updateSummary = hide => {
        root.querySelectorAll('[data-rw-summary], [data-summary-key]').forEach(node => {
            const key = node.dataset.rwSummary || node.dataset.summaryKey;
            if (costSummaryKeys.includes(key)) node.hidden = hide;
        });
        root.classList.toggle('rw-cost-hidden', hide);
        if (toggleButton) {
            toggleButton.textContent = document.documentElement.lang.startsWith('ar')
                ? (hide ? 'إظهار التكلفة والربح' : 'إخفاء التكلفة والربح')
                : (hide ? 'Show cost and profit' : 'Hide cost and profit');
            toggleButton.setAttribute('aria-pressed', String(hide));
        }
    };
    if (window.jQuery && document.getElementById('table')) {
        const $ = window.jQuery, table = $('#table');
        const compact = matchMedia('(max-width:640px)');
        const costKeys = ['cost','profit','cost_price'];
        if (form?.dataset.kind === 'inventory') costKeys.push('subtotal');
        const resize = () => {
            const options = table.bootstrapTable('getOptions');
            if (options && Boolean(options.cardView) !== compact.matches) table.bootstrapTable('toggleView');
        };
        compact.addEventListener('change', resize);
        const sync = () => {
            const cols = table.bootstrapTable('getVisibleColumns') || [];
            const all = table.bootstrapTable('getOptions').columns?.flat() || [];
            const relevant = all.some(c => costKeys.includes(c.field));
            if (toggleButton) toggleButton.hidden = !relevant;
            if (relevant) updateSummary(!cols.some(c => costKeys.includes(c.field)));
            const count = table.bootstrapTable('getData')?.length;
            if (byId('result-count') && typeof count === 'number') {
                byId('result-count').textContent = '· ' + count + (document.documentElement.lang.startsWith('ar') ? ' سجل' : ' records');
            }
        };
        table.on('post-body.bs.table column-switch.bs.table', sync);
        toggleButton?.addEventListener('click', () => {
            const cols = table.bootstrapTable('getVisibleColumns') || [];
            const all = table.bootstrapTable('getOptions').columns?.flat() || [];
            const keys = all.map(c => c.field).filter(key => costKeys.includes(key));
            const hide = cols.some(c => keys.includes(c.field));
            keys.forEach(key => table.bootstrapTable(hide ? 'hideColumn' : 'showColumn', key));
            sync();
        });
        if (actions) {
            const excel = document.createElement('button');
            excel.type = 'button'; excel.className = 'rw-excel'; excel.textContent = 'Excel';
            excel.addEventListener('click', () => {
                const link = root.querySelector('.fixed-table-toolbar .export [data-type="xlsx"]')
                    || root.querySelector('.fixed-table-toolbar .export [data-type="excel"]');
                if (link) link.click();
            });
            actions.append(excel);
        }
        $(function () {
            sync();
            const columns = root.querySelector('.fixed-table-toolbar .columns .keep-open > button');
            if (columns) columns.append(document.createTextNode(document.documentElement.lang.startsWith('ar') ? ' الأعمدة' : ' Columns'));
        });
    } else if (toggleButton) {
        const hasCost = Array.from(root.querySelectorAll('[data-rw-summary], [data-summary-key]')).some(node => costSummaryKeys.includes(node.dataset.rwSummary || node.dataset.summaryKey));
        toggleButton.hidden = !hasCost;
        toggleButton.addEventListener('click', () => updateSummary(!root.classList.contains('rw-cost-hidden')));
        updateSummary(false);
    }
})();
