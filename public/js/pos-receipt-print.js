/* Receipt PDF is generated locally from authorized committed data, not HTML.
 * Never submit another sale or invoke browser page printing. */
(function (root) {
    'use strict';
    function mount(panel) {
        const get = selector => panel.querySelector(selector);
        const open = get('[data-receipt-open]'), download = get('[data-receipt-download]');
        const paper = get('[data-receipt-paper]'), status = get('[data-receipt-status]'), retry = get('[data-receipt-retry]');
        if (!open || !download || !status || !retry) return;
        let model, activeUrl = null, generation = 0;
        let autoPending = panel.dataset.auto === '1';
        try { model = JSON.parse(get('[data-receipt-model]').textContent); }
        catch (_) { status.textContent = panel.dataset.error; return; }

        const clear = () => {
            if (activeUrl) root.URL.revokeObjectURL(activeUrl);
            activeUrl = null;
            for (const action of [open, download]) {
                action.removeAttribute('href');
                action.setAttribute('aria-disabled','true');
            }
        };
        async function prepare() {
            const attempt = ++generation;
            clear();
            status.textContent = panel.dataset.preparing;
            retry.hidden = true;
            try {
                if (!root.posPrintCore || !root.jspdf?.jsPDF || !root.posGetPrintFont || !root.bidi_js) throw new Error('Missing print assets');
                const fonts = await root.posGetPrintFont(model.printFont);
                if (attempt !== generation) return;
                const data = {...model, paper: paper ? paper.value : model.paper, paperHeight: null};
                const doc = root.posPrintCore.create(root.jspdf.jsPDF, data, fonts, root.bidi_js);
                const blob = doc.output('blob');
                if (attempt !== generation) return;
                activeUrl = root.URL.createObjectURL(blob);
                for (const action of [open, download]) {
                    action.href = activeUrl;
                    action.removeAttribute('aria-disabled');
                }
                status.textContent = panel.dataset.ready;
                if (autoPending) {
                    // Browser policies may block automatic downloads. Always
                    // keep the original receipt visible and both manual actions ready.
                    autoPending = false;
                    download.click();
                    status.textContent = panel.dataset.autoReady;
                }
            } catch (_) {
                if (attempt !== generation) return;
                clear();
                status.textContent = panel.dataset.error;
                retry.hidden = false;
            }
        }
        for (const action of [open, download]) action.addEventListener('click', event => {
            if (!activeUrl) event.preventDefault();
        });
        paper?.addEventListener('change', () => { autoPending = false; prepare(); });
        retry.addEventListener('click', prepare);
        root.addEventListener('pagehide', () => { generation++; clear(); });
        root.addEventListener('pageshow', event => { if (event.persisted) prepare(); });
        prepare();
    }
    document.querySelectorAll('[data-pos-native-receipt]').forEach(mount);
    // Keep numeric values on a single line in the preview as in the PDF;
    // only shrink their own text if it exceeds the allocated table cell.
    document.querySelectorAll('[data-receipt-preview]').forEach(preview=>{
        const fit=()=>{
            preview.querySelectorAll('.thermal-number').forEach(value=>{
                value.style.fontSize='';
                const available=value.parentElement.clientWidth-2;
                const actual=value.getBoundingClientRect().width;
                if(available>0 && actual>available){
                    const size=parseFloat(getComputedStyle(value).fontSize);
                    value.style.fontSize=Math.max(7.3,size*(available-.5)/actual)+'px';
                }
            });
        };
        fit();
        document.fonts?.ready.then(fit);
        if(root.ResizeObserver) new ResizeObserver(fit).observe(preview);
    });
})(window);
