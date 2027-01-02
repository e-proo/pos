// Shared bounded list context; only the destination's own same-origin directory
// can be restored. Navigation is safe and usable without session storage.
(() => {
    if (window.posDirectoryNavigation) return;
    const config = document.querySelector('[data-pos-directory]');
    const keys = ['q', 'page', 'size', 'sort', 'order'];
    const options = () => {
        const params = new URL(location.href).searchParams;
        const number = (key, max) => /^\d{1,5}$/.test(params.get(key) || '') ? Math.max(1, Math.min(max, Number(params.get(key)))) : undefined;
        return {searchText: (params.get('q') || '').slice(0, 100), pageNumber: number('page', 50000) || 1, pageSize: number('size', 100),
            sortName: /^[a-zA-Z0-9_.]+$/.test(params.get('sort') || '') ? params.get('sort') : undefined, sortOrder: params.get('order') === 'desc' ? 'desc' : 'asc'};
    };
    const stateKey = (directory, record) => 'pos.directory.' + directory + '.' + record;
    const urlFor = (base, values) => {
        const url = new URL(base, location.href);
        if (url.origin !== location.origin) return null;
        for (const key of keys) {
            const value = values[key];
            if (typeof value === 'string' && value !== '' && value.length <= 120) url.searchParams.set(key, value);
        }
        return url;
    };
    window.posDirectoryNavigation = {options};
    for (const link of document.querySelectorAll('[data-pos-directory-return]')) {
        try {
            const values = JSON.parse(sessionStorage.getItem(stateKey(link.dataset.posDirectoryReturn, link.dataset.posDirectoryRecord)));
            if (values) {
                const url = urlFor(link.href, values);
                if (url) link.href = url.href;
            }
        } catch { /* Keep the original safe link. */ }
    }
    if (!config) return;
    const directory = new URL(config.dataset.posDirectoryUrl, location.href);
    document.addEventListener('click', event => {
        const anchor = event.target.closest('a[href]');
        if (!anchor || !anchor.closest('#table')) return;
        const target = new URL(anchor.href, location.href);
        const prefix = directory.pathname.replace(/\/$/, '') + '/profile/';
        if (target.origin !== directory.origin || !target.pathname.startsWith(prefix)) return;
        const record = target.pathname.slice(prefix.length);
        if (!/^\d+$/.test(record)) return;
        const table = window.jQuery?.('#table').bootstrapTable('getOptions');
        if (!table) return;
        const values = {q: String(document.querySelector('.fixed-table-toolbar .search input')?.value ?? table.searchText ?? '').slice(0,100),
            page: String(table.pageNumber || 1), size: String(table.pageSize || 25), sort: String(table.sortName || ''), order: String(table.sortOrder || 'asc')};
        const url = urlFor(directory, values);
        if (!url) return;
        history.replaceState(history.state, '', url);
        try { sessionStorage.setItem(stateKey(config.dataset.posDirectory, record), JSON.stringify(values)); } catch { /* Browser Back still works. */ }
    }, true);
})();
