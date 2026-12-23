/* Receipt PDF is generated locally from authorized committed data, not HTML.
 * Never submit another sale or invoke browser page printing. */
(function (root) {
    'use strict';
    // Display the very same bytes that are opened and downloaded. The local,
    // pinned PDF.js worker parses only the PDF created in this receipt page.
    function exactPreview(preview, onFallback) {
        const rendered=preview?.querySelector('[data-receipt-pdf-preview]');
        const fallback=preview?.querySelector('[data-receipt-text-preview]');
        if(!rendered || !fallback) return null;
        let task=null, serial=0;
        function clear() {
            ++serial;
            if(task) { task.destroy().catch(()=>{});task=null; }
            rendered.replaceChildren();rendered.hidden=true;
            fallback.classList.remove('sr-only');
            preview.dataset.pdfReady='false';
        }
        async function show(blob) {
            const current=++serial;
            try {
                const pdfjs=await import(preview.dataset.pdfModule);
                if(current!==serial)return;
                pdfjs.GlobalWorkerOptions.workerSrc=preview.dataset.pdfWorker;
                const bytes=new Uint8Array(await blob.arrayBuffer());
                if(current!==serial)return;
                task=pdfjs.getDocument({data:bytes,isEvalSupported:false,enableXfa:false,useWasm:false,disableAutoFetch:true});
                const pdf=await task.promise;
                if(current!==serial)return;
                for(let number=1;number<=pdf.numPages;number++){
                    const page=await pdf.getPage(number);
                    if(current!==serial)return;
                    // 144 dpi for fine receipt text, scaled proportionally in CSS.
                    const viewport=page.getViewport({scale:2});
                    const canvas=document.createElement('canvas');
                    canvas.width=Math.ceil(viewport.width);canvas.height=Math.ceil(viewport.height);
                    await page.render({canvas,canvasContext:canvas.getContext('2d',{alpha:false}),viewport,
                        background:'#ffffff',annotationMode:pdfjs.AnnotationMode.DISABLE}).promise;
                    if(current!==serial)return;
                    rendered.append(canvas);
                    if(number===1){
                        rendered.hidden=false;fallback.classList.add('sr-only');
                        preview.dataset.pdfReady='true';
                    }
                    page.cleanup();
                }
                const finished=task;task=null;
                if(finished) await finished.destroy();
            }catch(error){
                if(current!==serial)return;
                clear();onFallback();
            }
        }
        return {clear,show};
    }
    function mount(panel) {
        const get = selector => panel.querySelector(selector);
        const open = get('[data-receipt-open]'), download = get('[data-receipt-download]');
        const paper = get('[data-receipt-paper]'), status = get('[data-receipt-status]'), retry = get('[data-receipt-retry]');
        if (!open || !download || !status || !retry) return;
        let model, activeUrl = null, generation = 0;
        let autoPending = panel.dataset.auto === '1';
        try { model = JSON.parse(get('[data-receipt-model]').textContent); }
        catch (_) { status.textContent = panel.dataset.error; return; }

        const preview=(model.receiptStyle || model.exactPreview) ? exactPreview(document.querySelector('[data-receipt-preview]'),()=>{
            status.textContent=panel.dataset.previewError || panel.dataset.ready;
        }) : null;
        const clear = () => {
            preview?.clear();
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
                preview?.show(blob);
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
