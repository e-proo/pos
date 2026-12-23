/* Shared native PDF layout. Inputs are authorized plain data, never screen HTML. */
(function (root) {
    'use strict';
    const dark = [16, 61, 49], brand = [18, 102, 76], ink = [20, 47, 39];
    const muted = [69, 96, 86], line = [211, 225, 218], pale = [232, 243, 237];

    const measuredContent = new WeakMap();

    function layout(doc, data, fonts, bidiFactory) {
        const receipt = Boolean(data.receiptStyle);
        const black = [0,0,0], white = [255,255,255];
        const palette = receipt ? {dark:black,brand:black,ink:black,muted:black,line:black,pale:white} : {dark,brand,ink,muted,line,pale};
        const bidi = bidiFactory();
        for (const [style, content] of Object.entries(fonts)) {
            const file = 'POS-Print-' + style + '.ttf';
            doc.addFileToVFS(file, content);
            doc.addFont(file, 'POSPrint', style);
        }
        doc.setFont('POSPrint', 'normal');
        root.posInstallPdfText(doc, bidi, data.rtl);
        doc.setProperties({title: data.title, subject: data.scopeLabel || data.title, author: data.storeName});
        const w = doc.internal.pageSize.getWidth(), h = doc.internal.pageSize.getHeight();
        const narrow = w < 100;
        const margin = narrow ? (receipt ? 3 : 4) : 13, content = w - margin * 2;
        const bottom = narrow ? (receipt ? 6 : 10) : 18, end = h - bottom, top = narrow ? 17 : 27;
        const startX = data.rtl ? w - margin : margin;
        const align = data.rtl ? 'right' : 'left';
        let y = 10, requiredHeight = 0;
        const embeddedLogo = typeof data.logo === 'string' &&
            /^data:image\/(?:png|jpeg|gif);base64,[A-Za-z0-9+/=]+$/i.test(data.logo) &&
            data.logo.length <= 1400000 ? data.logo : '';

        function wrap(value, width, size = 10, bold = false) {
            doc.setFont('POSPrint', bold ? 'bold' : 'normal').setFontSize(size);
            return doc.splitTextToSize(String(value ?? '').replace(/\r/g, ''), width);
        }
        function block(value, x, baseline, width, size = 10, bold = false, color = ink, justification = align) {
            const lines = wrap(value, width, size, bold);
            doc.setTextColor(...color);
            doc.text(lines, x, baseline, {align: justification, lineHeightFactor: 1.24});
            return lines.length * size * 0.438;
        }
        function rule(at) {
            doc.setDrawColor(...palette.line).setLineWidth(receipt ? .19 : .35);
            if (receipt) doc.setLineDashPattern([.8,.65],0);
            doc.line(margin, at, w - margin, at);
            if (receipt) doc.setLineDashPattern([],0);
        }
        function ensure(space) {
            if (receipt) requiredHeight = Math.max(requiredHeight, y + space + bottom + 2);
            if (y + space > end) {
                doc.addPage();
                y = top;
            }
        }
        function heading(value, space = 25) {
            const size = narrow ? 10 : 12;
            const height = wrap(value, content - 6, size, true).length * size * 0.438 + 4;
            ensure(Math.max(space, height + 12));
            doc.setFillColor(...brand).rect(data.rtl ? w - margin - 2 : margin, y, 2, 7, 'F');
            y += block(value, startX + (data.rtl ? -5 : 5), y + 5, content - 6, size, true, dark) + 4;
        }
        function addTable(columns, rows, widths, header = true, size = 10, padding = 2, numeric = []) {
            // The first data field remains first in logical data and appears on the right in Arabic.
            const ordered = values => data.rtl ? [...values].reverse() : values;
            const colStyles = {};
            ordered(widths).forEach((width, index) => {
                const logical = data.rtl ? widths.length - 1 - index : index;
                colStyles[index] = {cellWidth: width};
                if (numeric.includes(logical)) colStyles[index].halign = 'right';
            });
            doc.autoTable({
                head: header ? [ordered(columns)] : [], body: rows.map(ordered), startY: y,
                margin: {top, bottom, left: margin, right: margin},
                tableWidth: content, showHead: 'everyPage', rowPageBreak: 'avoid',
                theme: 'grid',
                styles: {font: 'POSPrint', fontSize: size, textColor: ink, lineColor: line,
                    lineWidth: 0.14, cellPadding: padding, halign: align, valign: 'middle', overflow: 'linebreak'},
                headStyles: {fillColor: narrow ? [255,255,255] : brand, textColor: narrow ? 0 : 255, fontStyle: 'bold', lineColor: narrow ? ink : brand},
                alternateRowStyles: {fillColor: narrow ? 255 : [246, 249, 247]},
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
            const columnsPerRow = narrow ? 1 : 3;
            for (let offset = 0; offset < values.length; offset += columnsPerRow) {
                const group = values.slice(offset, offset + columnsPerRow);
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

        function cover() {
            if (narrow) {
                doc.setFillColor(...dark).rect(0, 0, w, 2, 'F');
                const compactReceipt = Boolean(data.receiptStyle);
                y = compactReceipt ? 4 : 5;
                if (embeddedLogo) {
                    try {
                        const image = doc.getImageProperties(embeddedLogo);
                        const logoSize = compactReceipt ? 11 : 14;
                        const scale = Math.min(logoSize / image.width, logoSize / image.height);
                        const iw = image.width * scale, ih = image.height * scale;
                        doc.addImage(embeddedLogo, image.fileType, (w - iw) / 2, y + (logoSize - ih) / 2, iw, ih);
                        y += logoSize + 2;
                    } catch (_) { /* A damaged logo cannot prevent printing. */ }
                }
                for (const [value, size, bold, color] of [
                    [data.storeName, 12, true, dark], [data.address, 8, false, muted],
                    [data.phone, 8, false, muted], [data.title, 11, true, dark],
                    [data.subtitle ?? data.customerName, 9, true, ink],
                    [data.scopeLabel, 8, false, muted],
                    [compactReceipt ? [data.period,data.currency].filter(Boolean).join(' · ') : data.period, 8, false, muted],
                    [compactReceipt ? '' : data.currency, 8, false, muted],
                ]) {
                    if (!value) continue;
                    y += block(value, w / 2, y + 3, content, size, bold, color, 'center') + (compactReceipt ? 1 : 2);
                }
                rule(y); y += 3;
                return;
            }
            // Branded cover header. All branding is embedded; no links or external resources.
            doc.setFillColor(...dark).rect(0, 0, w, 4, 'F');
            const logoX = data.rtl ? w - margin - 23 : margin;
            if (embeddedLogo) {
                try {
                    const image = doc.getImageProperties(embeddedLogo);
                    const scale = Math.min(23 / image.width, 23 / image.height);
                    const iw = image.width * scale, ih = image.height * scale;
                    doc.addImage(embeddedLogo, image.fileType, logoX + (23 - iw) / 2, 9 + (23 - ih) / 2, iw, ih);
                } catch (_) {
                    // A malformed custom logo must not prevent printing financial data.
                    doc.setDrawColor(...brand).roundedRect(logoX, 9, 23, 23, 3, 3, 'S');
                }
            }
            const logoSpace = embeddedLogo ? 29 : 0;
            const headerX = startX + (data.rtl ? -logoSpace : logoSpace);
            y += block(data.storeName, headerX, y + 5, content - logoSpace, 17, true, dark) + 4;
            if (data.address) y += block(data.address, headerX, y + 3, content - logoSpace, 9, false, muted);
            if (data.phone) y += block(data.phone, headerX, y + 3, content - logoSpace, 9, false, muted);
            y = Math.max(y + 4, 36);
            rule(y); y += 6;
            y += block(data.title, startX, y + 3, content, 16, true, dark) + 3;
            if (data.subtitle ?? data.customerName) y += block(data.subtitle ?? data.customerName, startX, y + 3, content, 13, true, ink) + 3;
            if (data.scopeLabel) y += block(data.scopeLabel, startX, y + 2, content, 10, true, brand) + 2;
            if (data.period || data.currency) y += block((data.period || '') + (data.currency ? '  (' + data.currency + ')' : ''), startX, y + 2, content, 9, false, muted) + 5;
        }
        function finish() {
            // Report-owned pagination only; never the browser's URL/date or application chrome.
            const pages = doc.getNumberOfPages();
            measuredContent.set(doc, {pages, height: Math.max(y + bottom + 2, requiredHeight)});
            if (receipt && pages === 1) return doc;
            for (let page = 1; page <= pages; page++) {
                doc.setPage(page);
                if (page > 1 && narrow) {
                    block(wrap(data.title, content, 9, true)[0], startX, 8, content, 9, true, palette.dark);
                    rule(13);
                } else if (page > 1) {
                    if (!receipt) doc.setFillColor(...dark).rect(0, 0, w, 3, 'F');
                    const singleLine = (value, size, bold) => {
                        const lines = wrap(value, content - 5, size, bold);
                        return lines.length > 1 ? lines[0] + '…' : lines[0];
                    };
                    block(singleLine(data.storeName + ' · ' + data.title, 10, true), startX, 10, content, 10, true, palette.dark);
                    block(singleLine(data.subtitle ?? data.customerName ?? '', 9, false), startX, 17, content, 9, false, palette.muted);
                    rule(21);
                }
                rule(h - (narrow ? 8 : 13));
                doc.setFont('POSPrint', 'normal').setFontSize(8).setTextColor(...palette.muted);
                doc.text((data.page || 'Page') + ' ' + page + ' / ' + pages, w / 2, h - (narrow ? 3 : 7), {align: 'center'});
            }
            doc.setPage(1);
            return doc;
        }
        return {
            doc, w, h, margin, content, startX, align, narrow, end, top,
            colors: palette,
            get y() { return y; },
            set y(value) { y = value; },
            wrap, block, rule, ensure, heading, addTable, cards, cardHeight, cover, finish,
        };
    }

    // A versioned, reusable document contract. Every value is presentation-only;
    // monetary amounts and filters remain the responsibility of the authorized backend.
    function profile(data) {
        const paper = data.paper || 'a4';
        if (!['a4', 'thermal-58', 'thermal-80'].includes(paper)) throw new Error('Unsupported print paper');
        if (paper === 'a4') return {format: 'a4', orientation: data.orientation === 'landscape' ? 'landscape' : 'portrait'};
        const height = data.paperHeight ?? 300;
        if (!Number.isFinite(height) || height < (data.receiptStyle ? 50 : 100) || height > 300) throw new Error('Invalid thermal paper height');
        return {format: [paper === 'thermal-58' ? 58 : 80, height], orientation: 'portrait'};
    }

    function validate(data) {
        if (!data || data.version !== 1 || typeof data.title !== 'string' || !data.title.trim() ||
            typeof data.rtl !== 'boolean' || !Array.isArray(data.sections) || data.sections.length > 100) {
            throw new Error('Invalid print document');
        }
        profile(data);
        const plain = value => value === null || typeof value === 'string' || Number.isFinite(value);
        const pairs = values => Array.isArray(values) && values.every(pair => Array.isArray(pair) && pair.length === 2 && pair.every(plain));
        let rowCount = 0;
        for (const section of data.sections) {
            if (!section || !['table','summary','text','barcode'].includes(section.type)) throw new Error('Invalid print section');
            if (section.type === 'table') {
                if (!Array.isArray(section.columns) || !section.columns.length || section.columns.length > 20 ||
                    !section.columns.every(plain) || !Array.isArray(section.rows) ||
                    !section.rows.every(row => Array.isArray(row) && row.length === section.columns.length && row.every(plain))) {
                    throw new Error('Invalid print table');
                }
                rowCount += section.rows.length;
                if (rowCount > 10000) throw new Error('Print row limit exceeded');
                if (section.weights !== undefined && (!Array.isArray(section.weights) ||
                    section.weights.length !== section.columns.length || !section.weights.every(x => Number.isFinite(x) && x > 0 && x <= 1000))) {
                    throw new Error('Invalid column weights');
                }
                if (section.thermalColumns !== undefined && (!Array.isArray(section.thermalColumns) ||
                    section.thermalColumns.length !== section.columns.length || !section.thermalColumns.every(plain))) {
                    throw new Error('Invalid thermal column labels');
                }
                if (section.numeric !== undefined && (!Array.isArray(section.numeric) ||
                    !section.numeric.every(i => Number.isInteger(i) && i >= 0 && i < section.columns.length))) {
                    throw new Error('Invalid numeric columns');
                }
            } else if (section.type === 'summary' && !pairs(section.values)) throw new Error('Invalid print summary');
            else if (section.type === 'text' && !plain(section.text)) throw new Error('Invalid print text');
            else if (section.type === 'barcode' && (typeof section.image !== 'string' ||
                !/^data:image\/png;base64,[A-Za-z0-9+/=]+$/.test(section.image) ||
                section.image.length > 300000 || !plain(section.text))) throw new Error('Invalid print barcode');
        }
    }

    function tableWidths(l, section, size, padding) {
        const weights = section.weights || section.columns.map(() => 1);
        const total = weights.reduce((a,b) => a+b, 0);
        const target = weights.map(x => x * l.content / total);
        // Give short headers and money room before allocating the remaining
        // width. Product names still wrap normally rather than being truncated.
        const min = section.columns.map((label, i) => {
            l.doc.setFont('POSPrint', 'bold').setFontSize(size);
            const words = String(label ?? '').split(/\s+/);
            let needed = Math.max(...words.map(word => l.doc.getTextWidth(word))) + padding * 2 + 1.8;
            if (l.narrow) needed = Math.max(needed, section.columns.length <= 3 ? 13.5 : 9);
            if (section.numeric?.includes(i)) {
                l.doc.setFont('POSPrint', 'normal').setFontSize(size);
                for (const row of section.rows) needed = Math.max(needed, l.doc.getTextWidth(String(row[i] ?? '')) + padding * 2 + 1.2);
            }
            return Math.min(needed, l.content * .45);
        });
        const deficit = min.reduce((sum, width, i) => sum + Math.max(0, width - target[i]), 0);
        const surplus = min.reduce((sum, width, i) => sum + Math.max(0, target[i] - width), 0);
        if (!deficit || surplus < deficit) return target;
        return target.map((width, i) => width < min[i] ? min[i] :
            width - deficit * (width - min[i]) / surplus);
    }

    // Thermal receipt lines: product name gets the full roll width, then the
    // numeric fields share a second compact line. This avoids splitting amounts.
    function stackedTable(l, section, rtl) {
        const count = section.columns.length - 1;
        if (count < 1) return;
        const widths = count === 3 ? [1,1,1] : (section.weights?.slice(1) || Array(count).fill(1));
        const sum = widths.reduce((a,b) => a+b,0);
        const widthsMm = widths.map(w => l.content*w/sum);
        const slot = i => rtl ? l.w-l.margin-widthsMm.slice(0,i).reduce((a,b)=>a+b,0)-widthsMm[i]/2 :
            l.margin+widthsMm.slice(0,i).reduce((a,b)=>a+b,0)+widthsMm[i]/2;
        const labels = (section.thermalColumns || section.columns).slice(1);
        const headerHeight = Math.max(...labels.map((label,i) => l.wrap(label,widthsMm[i]-2,8,true).length*3.5))+3;
        function header() {
            l.ensure(headerHeight + 10);
            labels.forEach((label,i) => l.block(label,slot(i),l.y+3,widthsMm[i]-2,8,true,l.colors.dark,'center'));
            l.y += headerHeight;
            l.rule(l.y); l.y += 2;
        }
        header();
        for (const row of section.rows) {
            const lines = l.wrap(row[0],l.content-1,9,true);
            // Preserve contiguous decimal tokens on narrow paper rather than
            // splitting an eight-place purchase unit price across two lines.
            const sizes = row.slice(1).map((value,i) => {
                l.doc.setFont('POSPrint','normal').setFontSize(9);
                const maxWord = Math.max(1,...String(value ?? '').split(/\s+/).map(word=>l.doc.getTextWidth(word)));
                return Math.max(6.8, Math.min(9, 9*(widthsMm[i]-3)/maxWord));
            });
            const numericHeight = Math.max(...row.slice(1).map((value,i)=>l.wrap(value,widthsMm[i]-2,sizes[i]).length*sizes[i]*.438))+3;
            const height = lines.length*3.95+numericHeight+4;
            if (l.y+height > l.end && height < l.end-l.top-headerHeight-3) {
                l.doc.addPage(); l.y=l.top; header();
            }
            for (let i=0;i<lines.length;i++) {
                if (l.y+6>l.end) { l.doc.addPage(); l.y=l.top; header(); }
                l.y += l.block(lines[i],l.startX,l.y+3,l.content-1,9,true) + 0.2;
            }
            if (l.y+numericHeight+2>l.end) { l.doc.addPage(); l.y=l.top; header(); }
            row.slice(1).forEach((value,i)=>l.block(value,slot(i),l.y+3,widthsMm[i]-2,sizes[i],false,l.colors.ink,'center'));
            l.y+=numericHeight;
            l.rule(l.y); l.y+=2;
        }
        l.y+=2;
    }

    function compactPairs(l, section, rtl) {
        const valueWidth = l.content * .42, labelWidth = l.content - valueWidth;
        const labelX = l.startX + (rtl ? -1 : 1);
        const valueX = l.narrow ? (rtl ? l.margin+1 : l.w-l.margin-1) : (rtl ? l.margin+valueWidth-2 : l.margin+labelWidth+2);
        for (const [index, pair] of section.values.entries()) {
            const bold = section.emphasizeLast && index === section.values.length - 1;
            const size = bold ? 10 : 9;
            // A roll's amount column must keep a decimal token together even
            // when a supplier price/rate has 8 decimal places. Keep the
            // configured typography for names or other prose.
            let valueSize = size;
            if (l.narrow) {
                l.doc.setFont('POSPrint',bold?'bold':'normal').setFontSize(size);
                const tokens = String(pair[1] ?? '').split(/\s+/).filter(token=>/^[+\-−]?[\d.,\u0660-\u0669\u06f0-\u06f9\u066b\u066c]+$/u.test(token));
                const maxWord = Math.max(1,...tokens.map(token=>l.doc.getTextWidth(token)));
                valueSize = Math.max(6.8, Math.min(size, size*(valueWidth-4.3)/maxWord));
            }
            const height = Math.max(l.wrap(pair[0],labelWidth-3,size,bold).length*size*.438,
                l.wrap(pair[1],valueWidth-3,valueSize,bold).length*valueSize*.438)+2.6;
            l.ensure(height+2);
            if (bold) {
                l.doc.setFillColor(...l.colors.pale).roundedRect(l.margin,l.y,l.content,height,1,1,'F');
            }
            l.block(pair[0],labelX,l.y+3.5,labelWidth-3,size,bold,l.colors.ink);
            l.block(pair[1],valueX,l.y+3.5,valueWidth-3,valueSize,bold,l.colors.dark,l.narrow ? (rtl?'left':'right') : (rtl?'right':'left'));
            l.y+=height;
        }
        l.y+=2;
    }

    // Customer receipts use the same plain row hierarchy as the HTML receipt.
    // Keep the product, quantity, unit price and total on the same logical row.
    // Only wrap the name/detail or numeric token where its own column requires it.
    function classicReceipt(l, data) {
        const black = [0,0,0];
        const base = Math.max(8, Math.min(13, Number(data.receiptFontSize) || 9));
        const center = l.w / 2;
        const rtl = data.rtl;
        l.y = l.narrow ? 3 : 8;
        function textLine(value, size, bold, centerText = true) {
            if (!value) return;
            const height=l.wrap(value,l.content,size,bold).length*size*.438;
            l.ensure(height+2);
            l.y += l.block(value,centerText?center:l.startX,l.y+size*.34,l.content,size,bold,black,centerText?'center':l.align)+.4;
        }
        textLine(data.title,base+2,true);
        textLine(data.storeName,base+2,true);
        textLine(data.address,base,false);
        textLine(data.phone,base,true);
        textLine(data.scopeLabel,base,true);
        textLine(data.currency,base-1,false);
        if (!data.receiptMeta) {
            textLine(data.subtitle,base,true);
            textLine(data.period,base-1,false);
        }
        l.y+=1.5;
        function fit(value,width,size,bold,whole=false) {
            l.doc.setFont('POSPrint',bold?'bold':'normal').setFontSize(size);
            const tokens = whole ? [String(value??'')] : String(value??'').split(/\s+/);
            const token = Math.max(1,...tokens.map(word=>l.doc.getTextWidth(word)));
            return Math.max(5.5,Math.min(size,size*(width-.3)/token));
        }
        function single(value,x,y,size,bold,alignment) {
            l.doc.setFont('POSPrint',bold?'bold':'normal').setFontSize(size).setTextColor(...black);
            l.doc.text(String(value??''),x,y,{align:alignment});
        }
        function pairRows(section, meta=false) {
            const labelWidth=l.content*(meta ? .46 : .61), valueWidth=l.content-labelWidth;
            const labelX=l.startX, valueX=rtl?l.margin:l.w-l.margin;
            for (const [i,[label,value]] of section.values.entries()) {
                const bold=Boolean(section.emphasizeLast && i===section.values.length-1);
                const size=bold?base+1:base;
                const numeric=/^[+\-−]?[\d.,\u0660-\u0669\u06f0-\u06f9\u066b\u066c]+$/u.test(String(value??''));
                const oneLine=numeric || (meta && /^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}$/.test(String(value??'')));
                const valueSize=fit(value,valueWidth-1,size,bold,oneLine);
                const labelSize=fit(label,labelWidth-1,size,bold,true);
                const labelSingle=labelSize>=7.2;
                const height=Math.max(labelSingle?labelSize*.438:l.wrap(label,labelWidth-1,size,bold).length*size*.438,
                    (oneLine?1:l.wrap(value,valueWidth-1,valueSize,bold).length)*valueSize*.438)+.6;
                l.ensure(height+1);
                if(labelSingle) single(label,labelX,l.y+size*.34,labelSize,bold,l.align);
                else l.block(label,labelX,l.y+size*.34,labelWidth-1,size,bold,black);
                if(oneLine) single(value,valueX,l.y+size*.34,valueSize,bold,rtl?'left':'right');
                else l.block(value,valueX,l.y+size*.34,valueWidth-1,valueSize,bold,black,rtl?'left':'right');
                l.y+=height;
            }
            l.y+=1.2;
        }
        function itemTable(section) {
            const n=section.columns.length, padding=.7;
            // Reserve just enough space for each number/heading. The product
            // receives the remainder, rather than sharing an arbitrary fixed grid.
            // Use shaped font measurements and allow additional numeric space
            // for large amounts, preserving at least a useful product column.
            const measure=(value,size,bold)=>{
                l.doc.setFont('POSPrint',bold?'bold':'normal').setFontSize(size);
                return l.doc.getTextWidth(String(value??''));
            };
            const needed=section.columns.slice(1).map((label,i)=>{
                const header=measure(label,Math.max(7,base-.75),true);
                let number=0;
                for(const row of section.rows) number=Math.max(number,measure(row[i+1],base,false));
                return Math.max(6.4,header,number)+1.3;
            });
            let widths;
            if(l.narrow){
                const sum=needed.reduce((a,b)=>a+b,0);
                const minimumNumbers=section.columns.slice(1).reduce((total,label,i)=>{
                    let number=0;
                    for(const row of section.rows) number=Math.max(number,measure(row[i+1],Math.max(7,base*.82),false));
                    return total+Math.max(5.7,number)+1;
                },0);
                // Normal shelf prices (e.g. 300) leave at least 56% of the
                // roll to the name; unusually large totals get additional room.
                const budget=Math.min(sum,Math.max(l.content*.44,Math.min(l.content*.62,minimumNumbers)));
                widths=[l.content-budget,...needed.map(v=>v*budget/sum)];
            } else {
                const weights=section.weights || (n===4?[5.5,1.3,1.6,1.6]:[6,1.5,2.5]);
                const total=weights.reduce((a,b)=>a+b,0);
                widths=weights.map(w=>l.content*w/total);
            }
            const slot=(i)=>rtl?l.w-l.margin-widths.slice(0,i).reduce((a,b)=>a+b,0):l.margin+widths.slice(0,i).reduce((a,b)=>a+b,0);
            const x=(i)=>i===0?slot(i):i===1?slot(i)+(rtl?-1:1)*widths[i]/2:slot(i)+(rtl?-1:1)*widths[i];
            const align=(i)=>i===0?l.align:i===1?'center':rtl?'left':'right';
            function header() {
                const sizes=section.columns.map((v,i)=>fit(v,widths[i]-padding,base-.25,true,true));
                const height=Math.max(...sizes.map(size=>size*.438))+.9;
                l.ensure(height+4);l.rule(l.y);l.y+=1;
                section.columns.forEach((v,i)=>single(v,i===0?x(i):slot(i)+(rtl?-1:1)*widths[i]/2,l.y+base*.34,sizes[i],true,i===0?align(i):'center'));
                l.y+=height;l.rule(l.y);l.y+=1;
            }
            header();
            for (const row of section.rows) {
                const weightSize=row.map((v,i)=>i===0?base:fit(v,widths[i]-padding,base,false,true));
                const lines=row.map((v,i)=>i===0?l.wrap(v,widths[i]-padding,weightSize[i],true):[String(v??'')]);
                const heights=lines.map((v,i)=>v.length*weightSize[i]*.438);
                const height=Math.max(...heights)+1;
                if(l.y+height>l.end && height<l.end-l.top-12){l.doc.addPage();l.y=l.top;header();}
                // Extremely long names may span pages, but amounts are rendered
                // exactly once, aligned to the first line of the same item.
                const firstY=l.y;
                if(height<l.end-l.top-12 || l.y+height<=l.end) {
                    l.block(row[0],x(0),firstY+base*.34,widths[0]-padding,base,true,black,align(0));
                    row.slice(1).forEach((v,j)=>single(v,x(j+1),firstY+base*.34,weightSize[j+1],false,align(j+1)));
                    l.y+=height;
                } else {
                    let index=0;
                    for(const line of lines[0]){
                        if(l.y+base*.438+1>l.end){l.doc.addPage();l.y=l.top;header();}
                        l.block(line,x(0),l.y+base*.34,widths[0]-padding,base,true,black,align(0));
                        if(index++===0) row.slice(1).forEach((v,j)=>single(v,x(j+1),l.y+base*.34,weightSize[j+1],false,align(j+1)));
                        l.y+=base*.438;
                    }
                    l.y+=1;
                }
            }
            l.y+=1;
        }
        data.sections.forEach((section,index)=>{
            if(section.type==='table') itemTable(section);
            else if(section.type==='summary'){
                if(index>0){l.ensure(5);l.rule(l.y);l.y+=1;}
                pairRows(section,index===0);
            } else if(section.type==='text'){
                l.ensure(5);l.rule(l.y);l.y+=1;
                for(const line of l.wrap(section.text,l.content,base-1)){
                    l.ensure(base*.438+2);textLine(line,base-1,false);
                }
            } else if(section.type==='barcode'){
                l.ensure(20);
                const width=Math.min(l.content-6,55);
                try{l.doc.addImage(section.image,'PNG',(l.w-width)/2,l.y+1,width,10);l.y+=12;}catch(_){}
                textLine(section.text,base-1,false);
            }
        });
        return l.finish();
    }

    function build(doc, data, fonts, bidiFactory) {
        validate(data);
        const l = layout(doc, data, fonts, bidiFactory);
        if (data.receiptStyle) return classicReceipt(l, data);
        l.cover();
        for (const section of data.sections) {
            if (section.title) l.heading(section.title, l.narrow ? 18 : 25);
            if (section.note) {
                const height = l.wrap(section.note, l.content, 9).length * 4;
                l.ensure(height + 6);
                l.y += l.block(section.note, l.startX, l.y + 3, l.content, 9, false, l.colors.muted) + 5;
            }
            if (section.type === 'table') {
                if (!section.rows.length) {
                    if (section.empty) l.y += l.block(section.empty, l.startX, l.y + 3, l.content, 9, false, l.colors.muted) + 5;
                    continue;
                }
                if (section.stackedFirst && l.narrow && section.columns.length >= 2) {
                    stackedTable(l, section, data.rtl);
                    continue;
                }
                const size = l.narrow ? 8 : 9, padding = l.narrow ? 0.8 : 1.3;
                l.addTable(section.columns, section.rows, tableWidths(l, section, size, padding),
                    true, size, padding, section.numeric || []);
            } else if (section.type === 'summary') {
                if (section.compact || (section.compactOnThermal && l.narrow)) compactPairs(l, section, data.rtl);
                else if (l.narrow && section.values.length) {
                    l.addTable([], section.values, [l.content * .58, l.content * .42], false, 9, 0.9, [1]);
                } else l.cards(section.values, Boolean(section.emphasizeLast));
            } else if (section.type === 'barcode') {
                const width = Math.min(l.content-8, 55);
                l.ensure(22);
                try {
                    l.doc.addImage(section.image, 'PNG', (l.w-width)/2, l.y+2, width, 10);
                    l.y+=13;
                } catch (_) { /* The text reference remains available. */ }
                l.y+=l.block(section.text, l.w/2, l.y+3, l.content, 9, false, l.colors.ink, 'center')+4;
            } else {
                // Long text spans pages one logical line at a time.
                const size = l.narrow ? 8 : 10;
                for (const lineText of l.wrap(section.text, l.content, size)) {
                    l.ensure(size * 0.438 + 4);
                    l.y += l.block(lineText, l.startX, l.y + 3, l.content, size) + 0.5;
                }
                l.y += 4;
            }
        }
        return l.finish();
    }

    function create(Pdf, data, fonts, bidiFactory, renderer = build) {
        const render = model => renderer(new Pdf({...profile(model), unit: 'mm', compress: true}), model, fonts, bidiFactory);
        const doc = render(data);
        // A short roll document should not waste paper. Measure on a generous
        // page and render again at its natural length; long documents paginate.
        if (data.paper?.startsWith('thermal-') && data.paperHeight == null) {
            const measurement = measuredContent.get(doc);
            if (measurement?.pages === 1 && measurement.height < 290) {
                const height = Math.max(data.receiptStyle ? 50 : 100, Math.ceil(measurement.height));
                const compact = render({...data, paperHeight:height});
                if (!data.receiptStyle || compact.getNumberOfPages() === 1) return compact;
                // Rounding and widow protection can need a few more mm for a
                // barcode/last row. Never introduce a new page just to trim a roll.
                for (let extra=3; height+extra<=300; extra+=3) {
                    const retry=render({...data,paperHeight:height+extra});
                    if(retry.getNumberOfPages()===1) return retry;
                }
                return doc;
            }
        }
        return doc;
    }

    async function fetchPdf(url, signal, renderer = build) {
        const target = new URL(url, root.location.href);
        if (target.origin !== root.location.origin) throw new Error('Invalid print source');
        const response = await root.fetch(target, {credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal,
            headers: {Accept: 'application/json'}});
        const data = await response.json();
        if (!response.ok || data.error) {
            const error = new Error('Print data unavailable');
            if (typeof data.error === 'string') error.publicMessage = data.error;
            throw error;
        }
        return createLocal(data, signal, renderer);
    }

    async function createLocal(data, signal, renderer = build) {
        if (!root.jspdf?.jsPDF || typeof root.posGetPrintFont !== 'function' || typeof root.bidi_js !== 'function') {
            throw new Error('Local print dependencies unavailable');
        }
        signal?.throwIfAborted();
        const fonts = await root.posGetPrintFont(data.printFont);
        signal?.throwIfAborted();
        return create(root.jspdf.jsPDF, data, fonts, root.bidi_js, renderer);
    }

    const boundDialogs = new WeakSet();
    function bindDialog({dialog, launch, form, status, generate, result, open, download, close, scopes, renderer = build, provider = null}) {
        if (![dialog, launch, form, status, generate, result, open, download, close].every(Boolean)) return;
        if (boundDialogs.has(dialog)) return;
        boundDialogs.add(dialog);
        const fieldset = form.querySelector('fieldset');
        let activeUrl = null, request = null;
        function clearResult() {
            if (activeUrl) root.URL.revokeObjectURL(activeUrl);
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
        close.addEventListener('click', () => dialog.close());
        dialog.addEventListener('close', () => request?.abort());
        form.addEventListener('change', () => { clearResult(); status.textContent = ''; });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (generate.disabled) return;
            const scope = new FormData(form).get('scope');
            if (scopes && !scopes.includes(scope)) return;
            clearResult();
            generate.disabled = true;
            if (fieldset) fieldset.disabled = true;
            status.textContent = dialog.dataset.preparing;
            const abort = new AbortController();
            request = abort;
            try {
                const url = new URL(dialog.dataset.url, root.location.href);
                if (scopes) url.searchParams.set('scope', scope);
                const doc = provider ? await createLocal(await provider(scope), abort.signal, renderer) : await fetchPdf(url, abort.signal, renderer);
                if (abort.signal.aborted || !dialog.open) return;
                activeUrl = root.URL.createObjectURL(doc.output('blob'));
                open.href = activeUrl;
                download.href = activeUrl;
                result.hidden = false;
                status.textContent = dialog.dataset.ready;
                open.focus();
            } catch (error) {
                if (!abort.signal.aborted) status.textContent = error.publicMessage || dialog.dataset.error;
            } finally {
                request = null;
                generate.disabled = false;
                if (fieldset) fieldset.disabled = false;
            }
        });
        root.addEventListener('pagehide', () => { request?.abort(); clearResult(); });
    }

    function mountDialog(dialog, renderer = build, provider = null) {
        if (!dialog) return;
        const get = part => dialog.querySelector('[data-print-part="' + part + '"]');
        const scopes = Array.from(dialog.querySelectorAll('input[name="scope"]'), input => input.value);
        bindDialog({
            dialog, launch: document.getElementById(dialog.dataset.launch), form: dialog.querySelector('form'),
            status: get('status'), generate: get('generate'), result: get('result'),
            open: get('open'), download: get('download'), close: get('close'),
            scopes: scopes.length ? scopes : null, renderer, provider,
        });
    }

    root.posPrintCore = Object.freeze({layout, profile, build, create, fetchPdf, bindDialog, mountDialog});
    if (typeof module === 'object' && module.exports) module.exports = root.posPrintCore;
    else document.querySelectorAll('[data-pos-print-dialog="generic"]').forEach(dialog => mountDialog(dialog));
})(typeof window !== 'undefined' ? window : globalThis);
