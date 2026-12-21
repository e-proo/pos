(() => {
    if (window.posCustomerNavigation) return;
    const storageKey = 'pos.customer-list-return';
    const config = document.querySelector('[data-customer-list]');
    const home = document.querySelector('[data-customer-origin]');
    const listPaths = {
        directory: home?.dataset.directory || config?.dataset.directory,
        receivables: home?.dataset.receivables || config?.dataset.receivables,
        queue: home?.dataset.queue || config?.dataset.queue
    };
    const keyNames = {
        directory: ['q', 'page', 'size', 'sort', 'order', 'row'],
        receivables: ['q', 'filter', 'page', 'sort'],
        queue: ['q', 'filter', 'page', 'outcome']
    };
    const build = (name, params) => {
        const url = new URL(listPaths[name], location.href);
        for (const key of keyNames[name]) {
            const value = params.get(key);
            if (value) url.searchParams.set(key, value.slice(0, 120));
        }
        return url;
    };
    const read = () => {
        try { return JSON.parse(sessionStorage.getItem(storageKey)); }
        catch { return null; }
    };
    const getOptions = () => {
        const p = new URL(location.href).searchParams;
        const number = (k, max) => /^\d{1,5}$/.test(p.get(k) || '') ? Math.min(max, Math.max(1, Number(p.get(k)))) : undefined;
        return {
            searchText: (p.get('q') || '').slice(0, 100),
            pageNumber: number('page', 50000) || 1,
            pageSize: number('size', 100),
            sortName: /^[a-zA-Z0-9_.]+$/.test(p.get('sort') || '') ? p.get('sort') : undefined,
            sortOrder: p.get('order') === 'desc' ? 'desc' : 'asc'
        };
    };
    window.posCustomerNavigation = { getOptions };
    if (home) {
        const previous = read();
        if (previous && previous.customer === home.dataset.customerOrigin && Object.hasOwn(keyNames, previous.name) && listPaths[previous.name]) {
            const url = build(previous.name, new URLSearchParams(previous.query));
            for (const link of document.querySelectorAll('[data-customer-origin]')) link.href = url.href;
        }
    }
    if (!config || !Object.hasOwn(keyNames, config.dataset.customerList)) return;
    const name = config.dataset.customerList;
    document.addEventListener('click', event => {
        const link = event.target.closest('a[href]');
        if (!link || !config.contains(link)) return;
        const target = new URL(link.href, location.href);
        const directoryPath = new URL(listPaths.directory, location.href).pathname.replace(/\/$/, '');
        if (target.origin !== location.origin || !target.pathname.startsWith(directoryPath + '/')
            || !/\/(profile|statement|collectionFollowup)\/\d+$/.test(target.pathname)) return;
        const query = new URLSearchParams(location.search);
        if (name === 'directory') {
            const table = window.jQuery?.('#table').bootstrapTable('getOptions');
            if (table) {
                const fields = {q: config.querySelector('.fixed-table-toolbar .search input')?.value ?? table.searchText, page: table.pageNumber, size: table.pageSize,
                    sort: table.sortName, order: table.sortOrder, row: target.pathname.split('/').at(-1)};
                for (const [key, value] of Object.entries(fields)) {
                    if (value) query.set(key, value); else query.delete(key);
                }
            }
        }
        const customer = target.pathname.split('/').at(-1);
        const origin = build(name, query);
        if (name === 'directory') history.replaceState(history.state, '', origin);
        try { sessionStorage.setItem(storageKey, JSON.stringify({name, customer, query: origin.search})); }
        catch { /* Links still work if storage is unavailable. */ }
    }, true);
})();
