/* Physical-size barcode label sheets. Vector bars and quiet zones never inherit RTL text direction. */
(function (root) {
    'use strict';
    const px = n => n * 25.4 / 96;
    function render(doc, data, fonts, bidiFactory) {
        const sheet = data.sheet;
        if (!sheet || data.incompleteSelection || sheet.errors.length || !sheet.labels.length || sheet.labels.length > 1000 ||
            ![sheet.widthPx,sheet.heightPx,sheet.fontPx,sheet.columns,sheet.pageWidth,sheet.gapPx].every(Number.isInteger) ||
            sheet.widthPx <= 0 || sheet.heightPx <= 0 || sheet.fontPx <= 0 || sheet.fontPx > 100 ||
            sheet.columns <= 0 || sheet.columns > 20 || sheet.pageWidth <= 0 || sheet.pageWidth > 100 || sheet.gapPx < 0) {
            throw new Error('Invalid label configuration');
        }
        const l = root.posPrintCore.layout(doc,data,fonts,bidiFactory);
        const width = px(sheet.widthPx), height = px(sheet.heightPx), gap = px(sheet.gapPx);
        const size = sheet.fontPx * .75, lineHeight = size * .44;
        const margin = 5, pageWidth = doc.internal.pageSize.getWidth(), pageHeight = doc.internal.pageSize.getHeight();
        const usable = (pageWidth - 2 * margin) * sheet.pageWidth / 100;
        const cell = (usable - (sheet.columns - 1) * gap) / sheet.columns;
        const left = data.rtl ? pageWidth - margin - usable : margin;
        // Use at least ten narrow modules of white space each side (conservative
        // across supported linear codes), independent of neighboring labels.
        const rows = sheet.labels.map(label => {
            if (!(label.modules > 0 && label.height > 0 && label.bars.length)) throw new Error('Missing barcode');
            const module = width / label.modules, quiet = Math.max(2, module * 10);
            if (module < .19 || cell < width + quiet * 2) throw new Error('Barcode too dense or narrow for configured sheet');
            const wrap = value => value ? l.wrap(value,cell - 2,size,false) : [];
            const lines = label.rows.map(wrap);
            const rowHeight = height + (lines.reduce((n, row) => n + row.length,0) * lineHeight) + 4;
            if (rowHeight > pageHeight - margin * 2) throw new Error('Label too tall');
            return {label, lines, rowHeight};
        });
        let y = margin;
        for (let offset=0;offset<rows.length;offset+=sheet.columns) {
            const group = rows.slice(offset,offset+sheet.columns);
            const rowHeight = Math.max(...group.map(row=>row.rowHeight));
            if (y + rowHeight > pageHeight - margin) { doc.addPage(); y = margin; }
            group.forEach(({label,lines},index) => {
                const column = data.rtl ? sheet.columns - 1 - index : index;
                const center = left + column*(cell + gap) + cell / 2;
                let at = y + 1;
                doc.setFont('POSPrint','normal').setFontSize(size).setTextColor(0);
                const text = row => {
                    for (const line of row) {
                        at += lineHeight;
                        doc.text(line,center,at,{align:'center'});
                    }
                };
                text(lines[0]);
                at += 1;
                doc.setFillColor(0);
                const x = center - width/2;
                for (const [bx,by,bw,bh] of label.bars) {
                    doc.rect(x+bx*width/label.modules,at+by*height/label.height,
                         bw*width/label.modules,bh*height/label.height,'F');
                }
                at += height + 1;
                text(lines[1]); text(lines[2]);
            });
            y += rowHeight + gap;
        }
        return doc;
    }

    function mount(panel) {
        const status = panel.querySelector('[data-status]');
        const preview = panel.querySelector('[data-preview]');
        const actions = [...panel.querySelectorAll('[data-open], [data-download]')];
        let url = null;
        let generation = 0;
        const clear = () => {
            generation++;
            if (url) URL.revokeObjectURL(url);
            url = null;
            if (preview) preview.hidden = true;
            for (const action of actions) {
                action.removeAttribute('href');
                action.setAttribute('aria-disabled','true');
                action.tabIndex = -1;
            }
        };
        async function prepare() {
            clear();
            const current = generation;
            try {
                const data = JSON.parse(panel.querySelector('#barcode-model').textContent);
                const fonts = await root.posGetPrintFont(data.printFont);
                if (current !== generation) return;
                const doc = root.posPrintCore.create(root.jspdf.jsPDF,data,fonts,root.bidi_js,render);
                url = URL.createObjectURL(doc.output('blob'));
                for (const action of actions) {
                    action.href = url;
                    action.removeAttribute('aria-disabled');
                    action.removeAttribute('tabindex');
                }
                status.classList.remove('is-error');
                status.textContent = panel.dataset.ready;
                if (preview) preview.hidden = false;
            } catch (_) {
                if (current !== generation) return;
                status.classList.add('is-error');
                status.textContent = panel.dataset.error;
            }
        }
        for (const action of actions) action.addEventListener('click', event=>{ if (!url) event.preventDefault(); });
        prepare();
        return {clear, prepare};
    }

    function bindModal(modal) {
        const trigger = document.getElementById('generate_barcodes');
        const body = modal.querySelector('[data-barcode-body]');
        if (!trigger || !body || !root.jQuery) return;
        let request = null;
        let mounted = null;
        function clear() {
            request?.abort();
            request = null;
            mounted?.clear();
            mounted = null;
            body.replaceChildren();
        }
        function message(text, error = false) {
            const status = document.createElement('p');
            status.setAttribute('role', 'status');
            if (error) status.className = 'alert alert-warning';
            status.textContent = text;
            body.replaceChildren(status);
        }
        root.jQuery(modal).on('hidden.bs.modal', () => {
            clear();
            trigger.focus();
        });
        trigger.addEventListener('click', async () => {
            const ids = root.table_support.selected_ids();
            if (!ids?.length || request || mounted) return;
            message(modal.dataset.loading);
            const controller = new AbortController();
            request = controller;
            root.jQuery(modal).modal('show');
            try {
                const url = trigger.dataset.href + '/' + ids.map(id => encodeURIComponent(id)).join(':');
                const response = await fetch(url, {credentials:'same-origin', cache:'no-store', signal:controller.signal});
                if (!response.ok || response.redirected) throw new Error('Unable to load labels');
                const html = new DOMParser().parseFromString(await response.text(), 'text/html');
                const panel = html.querySelector('#barcode-sheet');
                if (!panel || !panel.querySelector('#barcode-model')) throw new Error('Invalid labels response');
                if (request !== controller) return;
                const imported = document.importNode(panel, true);
                body.replaceChildren(imported);
                mounted = mount(imported);
            } catch (_) {
                if (request === controller) message(modal.dataset.loadError, true);
            } finally {
                if (request === controller) request = null;
            }
        });
    }

    if (typeof module === 'object' && module.exports) module.exports = render;
    else {
        const panel = document.getElementById('barcode-sheet');
        if (panel) {
            const mounted = mount(panel);
            root.addEventListener('pagehide', mounted.clear);
            root.addEventListener('pageshow', event => { if(event.persisted) mounted.prepare(); });
        }
        const dialog = document.getElementById('pos-barcode-modal');
        if (dialog) bindModal(dialog);
    }
})(typeof window === 'undefined' ? globalThis : window);
