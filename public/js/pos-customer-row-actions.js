(() => {
    const table = document.getElementById('table');
    if (!table || typeof HTMLElement.prototype.showPopover !== 'function') return;

    const reposition = (panel) => {
        const button = panel.previousElementSibling;
        const rect = button.getBoundingClientRect();
        const { clientWidth: width, clientHeight: height } = document.documentElement;
        const viewport = table.closest('.fixed-table-body')?.getBoundingClientRect();
        if (!rect.width || rect.bottom <= Math.max(0, viewport?.top ?? 0) ||
            rect.top >= Math.min(height, viewport?.bottom ?? height) ||
            rect.right <= Math.max(0, viewport?.left ?? 0) ||
            rect.left >= Math.min(width, viewport?.right ?? width)) {
            panel.hidePopover();
            return;
        }
        const edge = 8;
        const below = height - rect.bottom - edge * 2;
        const above = rect.top - edge * 2;
        const opensUp = below < panel.scrollHeight + panel.offsetHeight - panel.clientHeight && above > below;
        panel.style.maxHeight = Math.max(0, opensUp ? above : below) + 'px';
        const menuWidth = panel.offsetWidth;
        const left = getComputedStyle(button).direction === 'rtl' ? rect.right - menuWidth : rect.left;
        panel.style.left = Math.max(edge, Math.min(left, width - menuWidth - edge)) + 'px';
        panel.style.top = (opensUp ? rect.top - edge - panel.offsetHeight : rect.bottom + edge) + 'px';
    };

    table.addEventListener('beforetoggle', (event) => {
        const panel = event.target;
        if (event.newState !== 'open' || !panel.matches('.people-row-menu')) return;
        panel.style.visibility = 'hidden';
        requestAnimationFrame(() => {
            if (!panel.matches(':popover-open')) return;
            reposition(panel);
            panel.style.visibility = '';
            if (panel.matches(':popover-open')) panel.querySelector('a')?.focus({ preventScroll: true });
        });
    }, true);

    // Close before Bootstrap opens the edit dialog. Do not replace or proxy its link.
    table.addEventListener('click', (event) => {
        const panel = event.target.closest('.people-row-menu:popover-open');
        if (panel && event.target.closest('a')) panel.hidePopover();
    }, true);
    const update = (event) => {
        const panel = table.querySelector('.people-row-menu:popover-open');
        if (panel && (!(event.target instanceof Node) || !panel.contains(event.target))) reposition(panel);
    };
    window.addEventListener('scroll', update, true);
    window.addEventListener('resize', update);
})();
