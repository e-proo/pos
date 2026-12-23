/* Shared document request: capture current filters and visible data columns,
 * never export the browser DOM or the currently paginated rows. */
(function(root) {
    'use strict';
    document.querySelectorAll('[data-financial-print-source]:not([data-bound])').forEach(source => {
        source.dataset.bound = '1';
        const dialog = document.getElementById(source.dataset.dialog);
        if (!dialog) return;
        const launch = document.getElementById(dialog.dataset.launch);
        const form = dialog.querySelector('form');
        function prepare() {
            const url = new URL(source.dataset.url, location.href);
            if (source.dataset.mode === 'grid') {
                const table = root.jQuery('#table');
                const opts = table.bootstrapTable('getOptions');
                const fields = JSON.parse(source.dataset.columns);
                const visible = table.bootstrapTable('getVisibleColumns').map(col => String(col.field)).filter(field => fields.includes(field));
                url.searchParams.set('search', opts.searchText || '');
                if (opts.sortName) url.searchParams.set('sort',opts.sortName);
                if (opts.sortOrder) url.searchParams.set('order',opts.sortOrder);
                const params = opts.queryParams({search:opts.searchText||'', sort:opts.sortName, order:opts.sortOrder}) || {};
                for (const key of ['start_date','end_date','only_invoices']) if (params[key] != null) url.searchParams.set(key,params[key]);
                for (const flag of params.filters || []) url.searchParams.append('filters[]', flag);
                for (const field of visible) url.searchParams.append('columns[]',field);
                if (!visible.length) url.searchParams.append('columns[]','');
            } else if (source.dataset.mode === 'supplier') {
                const scope=new FormData(form).get('scope');
                if (scope === source.dataset.tab) {
                    const section = document.querySelector('[data-report-section="' + source.dataset.tab + '"]');
                    const table = section?.querySelector('table');
                    if (table) {
                        const search=section.querySelector('.pos-table-toolbar input[type="search"]');
                        if (search?.value) url.searchParams.set('local_search',search.value);
                        const heads=Array.from(table.querySelectorAll('th[data-print-field]'));
                        for (const head of heads.filter(x=>!x.classList.contains('pos-grid-hidden'))) url.searchParams.append('columns[]',head.dataset.printField);
                        const sorted=heads.find(x=>['ascending','descending'].includes(x.getAttribute('aria-sort')));
                        if (sorted) {
                            url.searchParams.set('local_sort',sorted.dataset.printField);
                            url.searchParams.set('local_order',sorted.getAttribute('aria-sort')==='descending'?'desc':'asc');
                        }
                    }
                }
            }
            dialog.dataset.url=url.href;
        }
        dialog.posPrepareDocument=prepare;
        launch?.addEventListener('click',prepare,true);
        form?.addEventListener('submit',prepare,true);
    });
})(window);
