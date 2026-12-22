/* Local Arabic/Latin print-font registry, shared by PDF and browser documents. */
(function (root) {
    'use strict';
    const keys = ['tajawal', 'ibm-plex', 'noto-sans', 'cairo'];
    const catalog = new Map(), pending = new Map();
    const selected = document.documentElement.dataset.posPrintFont || 'tajawal';
    const source = new URL('./print-fonts/', document.currentScript.src);
    root.posPrintFontKey = keys.includes(selected) ? selected : 'tajawal';
    root.posRegisterPrintFont = (key, fonts) => {
        if (!keys.includes(key) || catalog.has(key)) return;
        catalog.set(key, Object.freeze(fonts));
        if (key === root.posPrintFontKey) {
            root.posPrintFonts = catalog.get(key);
            // Retain compatibility with already-built legacy table export bundles.
            root.posExportFonts = root.posPrintFonts;
        }
        if (!root.FontFace || !document.fonts) return;
        const loads = Object.entries(fonts).map(([style, content]) => {
            const bytes = Uint8Array.from(atob(content), char => char.charCodeAt(0));
            const font = new FontFace('POSPrint-' + key, bytes, {weight: style === 'bold' ? '700' : '400', style: 'normal'});
            document.fonts.add(font);
            return font.load();
        });
        const ready = Promise.allSettled(loads);
        if (key === root.posPrintFontKey) root.posPrintFontReady = ready;
    };
    root.posGetPrintFont = key => {
        if (!keys.includes(key)) return Promise.reject(new Error('Unknown print font'));
        if (catalog.has(key)) return Promise.resolve(catalog.get(key));
        if (!pending.has(key)) {
            const load = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = new URL(key + '.js', source).href;
                script.onload = () => catalog.has(key) ? resolve(catalog.get(key)) : reject(new Error('Font registration failed'));
                script.onerror = () => reject(new Error('Font loading failed'));
                document.head.appendChild(script);
            }).finally(() => pending.delete(key));
            pending.set(key, load);
        }
        return pending.get(key);
    };
})(window);
