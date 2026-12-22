/* Build a real A4 PDF from authorized report data, never from the browser DOM.
 * Uses the selected local print font, shared Arabic text adapter and AutoTable. */
(function (root) {
    'use strict';
    const dark = [16, 61, 49], brand = [18, 102, 76], ink = [20, 47, 39];
    const muted = [69, 96, 86], line = [211, 225, 218], pale = [232, 243, 237];

    function build(doc, data, fonts, bidiFactory) {
        const bidi = bidiFactory();
        for (const [style, content] of Object.entries(fonts)) {
            const file = 'POS-Statement-' + style + '.ttf';
            doc.addFileToVFS(file, content);
            doc.addFont(file, 'POSStatement', style);
        }
        doc.setFont('POSStatement', 'normal');
        root.posInstallPdfText(doc, bidi, data.rtl);
        doc.setProperties({title: data.title, subject: data.scopeLabel, author: data.storeName});
        const w = doc.internal.pageSize.getWidth(), h = doc.internal.pageSize.getHeight();
        const margin = 13, content = w - margin * 2, end = h - 18, top = 27;
        const startX = data.rtl ? w - margin : margin;
        const align = data.rtl ? 'right' : 'left';
        let y = 10;

        function wrap(value, width, size = 10, bold = false) {
            doc.setFont('POSStatement', bold ? 'bold' : 'normal').setFontSize(size);
            return doc.splitTextToSize(String(value ?? '').replace(/\r/g, ''), width);
        }
        function block(value, x, baseline, width, size = 10, bold = false, color = ink, justification = align) {
            const lines = wrap(value, width, size, bold);
            doc.setTextColor(...color);
            doc.text(lines, x, baseline, {align: justification, lineHeightFactor: 1.24});
            return lines.length * size * 0.438;
        }
        function rule(at) {
            doc.setDrawColor(...line).setLineWidth(0.35).line(margin, at, w - margin, at);
        }
        function ensure(space) {
            if (y + space > end) {
                doc.addPage();
                y = top;
            }
        }
        function heading(value, space = 25) {
            ensure(space);
            doc.setFillColor(...brand).rect(data.rtl ? w - margin - 2 : margin, y, 2, 7, 'F');
            y += block(value, startX + (data.rtl ? -5 : 5), y + 5, content - 6, 12, true, dark) + 4;
        }
        function addTable(columns, rows, widths, header = true, size = 10, padding = 2) {
            // The first data field remains first in logical data and appears on the right in Arabic.
            const ordered = values => data.rtl ? [...values].reverse() : values;
            const colStyles = {};
            ordered(widths).forEach((width, index) => { colStyles[index] = {cellWidth: width}; });
            doc.autoTable({
                head: header ? [ordered(columns)] : [], body: rows.map(ordered), startY: y,
                margin: {top, bottom: 18, left: margin, right: margin},
                tableWidth: content, showHead: 'everyPage', rowPageBreak: 'avoid',
                theme: 'grid',
                styles: {font: 'POSStatement', fontSize: size, textColor: ink, lineColor: line,
                    lineWidth: 0.14, cellPadding: padding, halign: align, valign: 'middle', overflow: 'linebreak'},
                headStyles: {fillColor: brand, textColor: 255, fontStyle: 'bold', lineColor: brand},
                alternateRowStyles: {fillColor: [246, 249, 247]},
                columnStyles: colStyles,
            });
            y = doc.lastAutoTable.finalY + 5;
        }
        function cardHeight(group) {
            const cw = (content - 2.5 * (group.length - 1)) / group.length;
            return Math.max(17, ...group.map(([label, amount]) =>
                6 + wrap(label, cw - 6, 8, false).length * 3.5 + wrap(amount, cw - 6, 11, true).length * 4.82));
        }
        function cards(values, emphasizeLast = false) {
            const gap = 2.5;
            for (let offset = 0; offset < values.length; offset += 3) {
                const group = values.slice(offset, offset + 3);
                const cw = (content - gap * (group.length - 1)) / group.length;
                const height = cardHeight(group);
                ensure(height + 3);
                group.forEach(([label, amount], index) => {
                    const x = margin + (data.rtl ? group.length - 1 - index : index) * (cw + gap);
                    const emphasis = emphasizeLast && offset + index === values.length - 1;
                    doc.setFillColor(...(emphasis ? pale : [249, 251, 250]));
                    doc.setDrawColor(...(emphasis ? brand : line));
                    doc.roundedRect(x, y, cw, height, 2, 2, 'FD');
                    const tx = data.rtl ? x + cw - 3 : x + 3;
                    const labelH = block(label, tx, y + 5, cw - 6, 8, false, muted);
                    block(amount, tx, y + 6 + labelH, cw - 6, 11, true, emphasis ? brand : ink);
                });
                y += height + 3;
            }
        }

        // Branded cover header. All branding is embedded; no links or external resources.
        doc.setFillColor(...dark).rect(0, 0, w, 4, 'F');
        const logoX = data.rtl ? w - margin - 23 : margin;
        if (data.logo) {
            try {
                const image = doc.getImageProperties(data.logo);
                const scale = Math.min(23 / image.width, 23 / image.height);
                const iw = image.width * scale, ih = image.height * scale;
                doc.addImage(data.logo, image.fileType, logoX + (23 - iw) / 2, 9 + (23 - ih) / 2, iw, ih);
            } catch (_) {
                // A malformed custom logo must not prevent printing financial data.
                doc.setDrawColor(...brand).roundedRect(logoX, 9, 23, 23, 3, 3, 'S');
            }
        }
        const headerX = startX + (data.rtl ? -29 : 29);
        y += block(data.storeName, headerX, y + 5, content - 29, 17, true, dark) + 4;
        if (data.address) y += block(data.address, headerX, y + 3, content - 29, 9, false, muted);
        if (data.phone) y += block(data.phone, headerX, y + 3, content - 29, 9, false, muted);
        y = Math.max(y + 4, 36);
        rule(y); y += 6;
        y += block(data.title, startX, y + 3, content, 16, true, dark) + 3;
        y += block(data.customerName, startX, y + 3, content, 13, true, ink) + 3;
        y += block(data.scopeLabel, startX, y + 2, content, 10, true, brand) + 2;
        y += block(data.period + (data.currency ? '  (' + data.currency + ')' : ''), startX, y + 2, content, 9, false, muted) + 5;
        const flat = data.details && Array.isArray(data.details.rows);
        if (!flat && !data.report) cards(data.summary, true);
        y += 2;

        if (data.ledger) {
            heading(data.ledger.title);
            if (data.ledger.rows.length) {
                addTable(data.ledger.columns, data.ledger.rows, [.21,.2,.23,.18,.18].map(part => part * content));
            } else {
                y += block(data.ledger.empty, startX, y + 3, content, 9, false, muted) + 5;
            }
        }
        function documentHeaderHeight(item) {
            return wrap(item.title + ' · ' + item.reference, content - 6, 11, true).length * 4.82
                + wrap(item.occurredAt + (item.original ? ' · ' + item.original : ''), content - 6, 8.5).length * 3.73 + 10;
        }
        const detailWidths = [content - 109, 21, 30, 21, 37];
        function documentSpace(item) {
            const rowHeight = (values, bold) => Math.max(...values.map((value, index) =>
                wrap(value, detailWidths[index] - 4, 10, bold).length * 4.4 + 4));
            // Keep a normal small purchase together; allow long invoices to span pages.
            let required = documentHeaderHeight(item) + 2 + rowHeight(data.details.columns, true) + 5;
            for (const row of item.rows) required += rowHeight(row, false);
            for (let i = 0; i < item.totals.length; i += 3) required += cardHeight(item.totals.slice(i, i + 3)) + 3;
            return required <= 100 ? required + 5 : documentHeaderHeight(item) + 27;
        }
        if (data.report) {
            heading(data.report.title, 24);
            y += block(data.report.note, startX, y + 2, content, 9, false, muted) + 5;
            if (data.summary.length) cards(data.summary);
            if (data.report.fields.length && data.report.rows.length) {
                const weights = data.report.fields.map(key => ({id:.75, occurred_at:1.5, reference:1.4, reference_code:1.4, original_reference:1.2, original_sale_id:.8}[key] || 1));
                const sum = weights.reduce((a,b) => a+b,0);
                addTable(data.report.columns, data.report.rows, weights.map(x=>x*content/sum), true, 9, 1.3);
            } else if (data.report.fields.length) {
                y += block(data.report.empty, startX, y+3, content, 9, false, muted) + 5;
            }
        } else if (flat) {
            heading(data.details.title, 24);
            y += block(data.details.note, startX, y + 2, content, 8, false, muted) + 4;
            if (data.details.filterNote) y += block(data.details.filterNote, startX, y + 2, content, 8, false, muted) + 4;
            if (data.details.rows.length) {
                // Scale widths for the current column selection, with extra space for names.
                const weights = {product: 2.05, quantity: .9, price: 1, discount: .8, tax: .85, total: 1, date: 1.2, payment: 1.05, paid: 1.1, due: 1.1};
                const proportions = data.details.fields.map(key => weights[key] || 1);
                const sum = proportions.reduce((a,b) => a+b, 0);
                addTable(data.details.columns, data.details.rows, proportions.map(x => x * content / sum), true, 9, 1.15);
            } else {
                y += block(data.details.empty, startX, y + 3, content, 9, false, muted) + 5;
            }
            const collections = data.details.collections;
            heading(collections.title, 25);
            if (collections.rows.length) addTable(collections.columns, collections.rows, [content*.30, content*.20, content*.25, content*.25], true, 9, 1.15);
            else y += block(collections.empty, startX, y + 3, content, 9, false, muted) + 4;
            heading(data.details.summaryTitle, 24);
            // Two label/amount pairs per row; much smaller than one panel per invoice.
            const pairs = [];
            for (let i=0; i<data.summary.length-1; i+=2) {
                const a=data.summary[i], b=data.summary[i+1];
                pairs.push(i+1 < data.summary.length-1 ? [...a,...b] : [...a,'','']);
            }
            if (pairs.length) addTable([], pairs, [content*.33,content*.17,content*.33,content*.17], false, 9, 1.2);
            ensure(12);
            doc.setFillColor(...pale).roundedRect(margin, y, content, 10, 1.5, 1.5, 'F');
            block(data.summary.at(-1).join('   ·   '), startX + (data.rtl ? -3 : 3), y + 6.5, content-6, 11, true, dark);
            y += 12;
        } else if (data.details) {
            // Do not strand the section heading/note at the bottom of a ledger page.
            const first = data.details.documents[0];
            const noteHeight = wrap(data.details.note, content, 9, false).length * 3.94;
            const headingHeight = wrap(data.details.title, content - 6, 12, true).length * 5.25;
            ensure(headingHeight + noteHeight + 12 + (first ? documentSpace(first) : 10));
            heading(data.details.title, 20);
            y += block(data.details.note, startX, y + 3, content, 9, false, muted) + 6;
            if (!data.details.documents.length) {
                y += block(data.details.empty, startX, y + 3, content, 9, false, muted) + 4;
            }
            for (const item of data.details.documents) {
                const name = item.title + ' · ' + item.reference;
                const headerHeight = documentHeaderHeight(item);
                ensure(documentSpace(item));
                doc.setFillColor(...pale).roundedRect(margin, y, content, headerHeight, 2, 2, 'F');
                const tx = startX + (data.rtl ? -3 : 3);
                const titleHeight = block(name, tx, y + 5, content - 6, 11, true, dark);
                block(item.occurredAt + (item.original ? ' · ' + item.original : ''), tx, y + 6 + titleHeight, content - 6, 8.5, false, muted);
                y += headerHeight + 2;
                if (item.rows.length) addTable(data.details.columns, item.rows, detailWidths);
                cards(item.totals);
                y += 5;
            }
        }
        // Report-owned pagination only; never the browser's URL/date or application chrome.
        const pages = doc.getNumberOfPages();
        for (let page = 1; page <= pages; page++) {
            doc.setPage(page);
            if (page > 1) {
                doc.setFillColor(...dark).rect(0, 0, w, 3, 'F');
                const singleLine = (value, size, bold) => {
                    const lines = wrap(value, content - 5, size, bold);
                    return lines.length > 1 ? lines[0] + '…' : lines[0];
                };
                block(singleLine(data.storeName + ' · ' + data.title, 10, true), startX, 10, content, 10, true, dark);
                block(singleLine(data.customerName, 9, false), startX, 17, content, 9, false, muted);
                rule(21);
            }
            rule(h - 13);
            doc.setFont('POSStatement', 'normal').setFontSize(8).setTextColor(...muted);
            doc.text(data.page + ' ' + page + ' / ' + pages, w / 2, h - 7, {align: 'center'});
        }
        return doc;
    }

    // Reuse the exact renderer in Node acceptance tests without a browser.
    if (typeof module === 'object' && module.exports) {
        module.exports = build;
        return;
    }
    const dialog = document.getElementById('statement-pdf-dialog');
    const launch = document.getElementById('print-statement');
    if (!dialog || !launch) return;
    const form = document.getElementById('statement-pdf-form');
    const status = document.getElementById('statement-pdf-status');
    const generate = document.getElementById('statement-pdf-generate');
    const result = document.getElementById('statement-pdf-result');
    const open = document.getElementById('statement-pdf-open');
    const download = document.getElementById('statement-pdf-download');
    let activeUrl = null, request = null;
    function clearResult() {
        if (activeUrl) URL.revokeObjectURL(activeUrl);
        activeUrl = null;
        result.hidden = true;
        open.removeAttribute('href');
        download.removeAttribute('href');
    }
    launch.addEventListener('click', () => {
        status.textContent = '';
        clearResult();
        dialog.showModal();
    });
    document.getElementById('statement-pdf-close').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => request?.abort());
    form.addEventListener('change', () => { clearResult(); status.textContent = ''; });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (generate.disabled) return;
        const scope = new FormData(form).get('scope');
        if (!['ledger', 'details', 'all', 'report'].includes(scope)) return;
        clearResult();
        generate.disabled = true;
        form.querySelector('fieldset').disabled = true;
        status.textContent = dialog.dataset.preparing;
        const abort = new AbortController();
        request = abort;
        try {
            const url = new URL(dialog.dataset.url, location.href);
            url.searchParams.set('scope', scope);
            const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', signal: abort.signal, headers: {Accept: 'application/json'}});
            const data = await response.json();
            if (!response.ok || data.error) {
                status.textContent = typeof data.error === 'string' ? data.error : dialog.dataset.error;
                return;
            }
            if (abort.signal.aborted || !dialog.open) return;
            if (!root.jspdf?.jsPDF || typeof root.posGetPrintFont !== 'function' || typeof root.bidi_js !== 'function') throw new Error(dialog.dataset.error);
            const fonts = await root.posGetPrintFont(data.printFont);
            if (abort.signal.aborted || !dialog.open) return;
            const doc = build(new root.jspdf.jsPDF({format: 'a4', orientation: data.orientation || 'portrait', unit: 'mm', compress: true}), data, fonts, root.bidi_js);
            activeUrl = URL.createObjectURL(doc.output('blob'));
            open.href = activeUrl;
            download.href = activeUrl;
            result.hidden = false;
            status.textContent = dialog.dataset.ready;
            open.focus();
        } catch (error) {
            if (!abort.signal.aborted) status.textContent = dialog.dataset.error;
        } finally {
            request = null;
            generate.disabled = false;
            form.querySelector('fieldset').disabled = false;
        }
    });
    window.addEventListener('pagehide', clearResult);
})(typeof window !== 'undefined' ? window : globalThis);
