/* Statement-specific adapter over the shared print document core. */
(function (root) {
    'use strict';

    function build(doc, data, fonts, bidiFactory) {
        const l = root.posPrintCore.layout(doc, data, fonts, bidiFactory);
        const {content, startX, margin, wrap, block, ensure, heading, addTable, cardHeight, cards} = l;
        const {pale, dark, muted} = l.colors;
        l.cover();
        const flat = data.details && Array.isArray(data.details.rows);
        if (!flat && !data.report) cards(data.summary, true);
        l.y += 2;

        if (data.ledger) {
            heading(data.ledger.title);
            if (data.ledger.rows.length) {
                addTable(data.ledger.columns, data.ledger.rows, [.21,.2,.23,.18,.18].map(part => part * content));
            } else {
                l.y += block(data.ledger.empty, startX, l.y + 3, content, 9, false, muted) + 5;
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
            l.y += block(data.report.note, startX, l.y + 2, content, 9, false, muted) + 5;
            if (data.summary.length) cards(data.summary);
            if (data.report.fields.length && data.report.rows.length) {
                const weights = data.report.fields.map(key => ({id:.75, occurred_at:1.5, reference:1.4, reference_code:1.4, original_reference:1.2, original_sale_id:.8}[key] || 1));
                const sum = weights.reduce((a,b) => a+b,0);
                addTable(data.report.columns, data.report.rows, weights.map(x=>x*content/sum), true, 9, 1.3);
            } else if (data.report.fields.length) {
                l.y += block(data.report.empty, startX, l.y+3, content, 9, false, muted) + 5;
            }
        } else if (flat) {
            heading(data.details.title, 24);
            l.y += block(data.details.note, startX, l.y + 2, content, 8, false, muted) + 4;
            if (data.details.filterNote) l.y += block(data.details.filterNote, startX, l.y + 2, content, 8, false, muted) + 4;
            if (data.details.rows.length) {
                // Scale widths for the current column selection, with extra space for names.
                const weights = {product: 2.05, quantity: .9, price: 1, discount: .8, tax: .85, total: 1, date: 1.2, payment: 1.05, paid: 1.1, due: 1.1};
                const proportions = data.details.fields.map(key => weights[key] || 1);
                const sum = proportions.reduce((a,b) => a+b, 0);
                addTable(data.details.columns, data.details.rows, proportions.map(x => x * content / sum), true, 9, 1.15);
            } else {
                l.y += block(data.details.empty, startX, l.y + 3, content, 9, false, muted) + 5;
            }
            const collections = data.details.collections;
            heading(collections.title, 25);
            if (collections.rows.length) addTable(collections.columns, collections.rows, [content*.30, content*.20, content*.25, content*.25], true, 9, 1.15);
            else l.y += block(collections.empty, startX, l.y + 3, content, 9, false, muted) + 4;
            heading(data.details.summaryTitle, 24);
            // Two label/amount pairs per row; much smaller than one panel per invoice.
            const pairs = [];
            for (let i=0; i<data.summary.length-1; i+=2) {
                const a=data.summary[i], b=data.summary[i+1];
                pairs.push(i+1 < data.summary.length-1 ? [...a,...b] : [...a,'','']);
            }
            if (pairs.length) addTable([], pairs, [content*.33,content*.17,content*.33,content*.17], false, 9, 1.2);
            ensure(12);
            doc.setFillColor(...pale).roundedRect(margin, l.y, content, 10, 1.5, 1.5, 'F');
            block(data.summary.at(-1).join('   ·   '), startX + (data.rtl ? -3 : 3), l.y + 6.5, content-6, 11, true, dark);
            l.y += 12;
        } else if (data.details) {
            // Do not strand the section heading/note at the bottom of a ledger page.
            const first = data.details.documents[0];
            const noteHeight = wrap(data.details.note, content, 9, false).length * 3.94;
            const headingHeight = wrap(data.details.title, content - 6, 12, true).length * 5.25;
            ensure(headingHeight + noteHeight + 12 + (first ? documentSpace(first) : 10));
            heading(data.details.title, 20);
            l.y += block(data.details.note, startX, l.y + 3, content, 9, false, muted) + 6;
            if (!data.details.documents.length) {
                l.y += block(data.details.empty, startX, l.y + 3, content, 9, false, muted) + 4;
            }
            for (const item of data.details.documents) {
                const name = item.title + ' · ' + item.reference;
                const headerHeight = documentHeaderHeight(item);
                ensure(documentSpace(item));
                doc.setFillColor(...pale).roundedRect(margin, l.y, content, headerHeight, 2, 2, 'F');
                const tx = startX + (data.rtl ? -3 : 3);
                const titleHeight = block(name, tx, l.y + 5, content - 6, 11, true, dark);
                block(item.occurredAt + (item.original ? ' · ' + item.original : ''), tx, l.y + 6 + titleHeight, content - 6, 8.5, false, muted);
                l.y += headerHeight + 2;
                if (item.rows.length) addTable(data.details.columns, item.rows, detailWidths);
                cards(item.totals);
                l.y += 5;
            }
        }
        return l.finish();
    }

    // Reuse the exact renderer in Node acceptance tests without a browser.
    if (typeof module === 'object' && module.exports) {
        module.exports = build;
        return;
    }
    root.posPrintCore.mountDialog(document.getElementById('statement-pdf-dialog'), build);
})(typeof window !== 'undefined' ? window : globalThis);
