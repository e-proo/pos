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
    const read = customer => {
        try {
            const records = JSON.parse(sessionStorage.getItem(storageKey));
            if (records?.customer === customer) return records; // previous version
            return records?.[customer] ?? null;
        } catch { return null; }
    };
    const write = (customer, record) => {
        try {
            const records = JSON.parse(sessionStorage.getItem(storageKey)) || {};
            const next = records.customer ? {} : records;
            delete next[customer];
            next[customer] = record;
            const entries = Object.entries(next).slice(-32);
            sessionStorage.setItem(storageKey, JSON.stringify(Object.fromEntries(entries)));
        } catch { /* Explicit links still work without session storage. */ }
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
        const previous = read(home.dataset.customerOrigin);
        if (previous && previous.customer === home.dataset.customerOrigin && Object.hasOwn(keyNames, previous.name) && listPaths[previous.name]) {
            const url = build(previous.name, new URLSearchParams(previous.query));
            for (const link of document.querySelectorAll('[data-customer-origin]')) {
                if (link.dataset.customerOrigin !== previous.customer) continue;
                link.href = url.href;
                const label = link.dataset['return' + previous.name[0].toUpperCase() + previous.name.slice(1)];
                if (label) link.textContent = label;
            }
        }
    }
    if (!config || !Object.hasOwn(keyNames, config.dataset.customerList)) return;
    const name = config.dataset.customerList;
    document.addEventListener('click', event => {
        const link = event.target.closest('a[href]');
        if (!link || !config.contains(link)) return;
        const target = new URL(link.href, location.href);
        const directoryPath = new URL(listPaths.directory, location.href).pathname.replace(/\/$/, '');
        if (target.origin !== location.origin) return;
        const appPath = directoryPath.slice(0, -'/customers'.length);
        let customer = null;
        if (target.pathname.startsWith(directoryPath + '/') && /\/(profile|statement|collectionFollowup|statementPrint)\/\d+$/.test(target.pathname)) {
            customer = target.pathname.split('/').at(-1);
        } else if (target.pathname.startsWith(appPath + '/collections/account/') && /\/account\/\d+$/.test(target.pathname)) {
            customer = target.pathname.split('/').at(-1);
        } else if (target.pathname === appPath + '/opening-balances') {
            customer = target.searchParams.get('customer');
        }
        if (!/^\d+$/.test(customer || '')) return;
        const query = new URLSearchParams(location.search);
        if (name === 'directory') {
            const table = window.jQuery?.('#table').bootstrapTable('getOptions');
            if (table) {
                const fields = {q: config.querySelector('.fixed-table-toolbar .search input')?.value ?? table.searchText, page: table.pageNumber, size: table.pageSize,
                    sort: table.sortName, order: table.sortOrder, row: customer};
                for (const [key, value] of Object.entries(fields)) {
                    if (value) query.set(key, value); else query.delete(key);
                }
            }
        }
        const origin = build(name, query);
        if (name === 'directory') history.replaceState(history.state, '', origin);
        write(customer, {name, customer, query: origin.search});
    }, true);
})();
