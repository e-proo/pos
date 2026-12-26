/* global XLSX */
(function (root) {
    'use strict';

    const MAX_BYTES = 5 * 1024 * 1024;
    const MAX_ROWS = 20000;
    const MAX_COLUMNS = 256;

    function template(xlsx, labels) {
        const headers = Object.values(labels);
        if (!headers.length || headers.length > MAX_COLUMNS) {
            throw new Error('headers');
        }
        const sheet = xlsx.utils.aoa_to_sheet([headers]);
        sheet['!cols'] = headers.map((label) => ({wch: Math.min(42, Math.max(18, label.length + 5))}));
        // Preformat barcode as text so Excel retains leading zeros and long identifiers.
        const barcode = Object.keys(labels).indexOf('Barcode');
        if (barcode >= 0) {
            for (let row = 1; row <= 500; row++) {
                sheet[xlsx.utils.encode_cell({r: row, c: barcode})] = {t: 's', v: '', z: '@'};
            }
            sheet['!ref'] = xlsx.utils.encode_range({s: {r: 0, c: 0}, e: {r: 500, c: headers.length - 1}});
        }
        const book = xlsx.utils.book_new();
        book.Workbook = {Views: [{RTL: true}]};
        xlsx.utils.book_append_sheet(book, sheet, 'الأصناف');
        return book;
    }

    function workbookCsv(xlsx, buffer, labels) {
        if (buffer.byteLength < 4 || buffer.byteLength > MAX_BYTES) {
            throw new Error('size');
        }
        const bytes = new Uint8Array(buffer);
        if (bytes[0] !== 0x50 || bytes[1] !== 0x4b || bytes[2] !== 3 || bytes[3] !== 4) {
            throw new Error('format');
        }
        const book = xlsx.read(buffer, {type: 'array', sheetRows: MAX_ROWS + 2, cellDates: false, cellFormula: true, cellText: true});
        const sheet = book.Sheets[book.SheetNames[0]];
        if (!sheet || !sheet['!ref']) {
            throw new Error('format');
        }
        const range = xlsx.utils.decode_range(sheet['!fullref'] || sheet['!ref']);
        if (range.s.r !== 0 || range.s.c !== 0 || range.e.r > MAX_ROWS || range.e.c >= MAX_COLUMNS) {
            throw new Error('size');
        }
        const aliases = new Map(Object.entries(labels).map(([key, label]) => [label, key]));
        const keys = new Set(Object.keys(labels));
        const headers = [];
        const cellAt = (r, c) => sheet[xlsx.utils.encode_cell({r, c})];
        for (let c = 0; c <= range.e.c; c++) {
            const cell = cellAt(0, c);
            if (!cell || cell.f || cell.F || cell.t !== 's') {
                throw new Error('headers');
            }
            headers.push(aliases.get(cell.v) || cell.v);
        }
        if (headers.length !== keys.size || new Set(headers).size !== keys.size || headers.some((header) => !keys.has(header))) {
            throw new Error('headers');
        }
        const csvValue = (value) => '"' + value.replace(/"/g, '""') + '"';
        const rows = [headers.map(csvValue).join(',')];
        let last = 0;
        for (let r = 1; r <= range.e.r; r++) {
            const values = headers.map((header, c) => {
                const cell = cellAt(r, c);
                if (!cell) return '';
                if (cell.f || cell.F || !['s', 'n', 'z'].includes(cell.t)) {
                    throw new Error('cells');
                }
                if (cell.v === undefined || cell.v === null || cell.v === '') return '';
                if (header === 'Barcode' && cell.t !== 's') throw new Error('barcode');
                return String(cell.v);
            });
            const populated = values.some((value) => value !== '');
            rows.push(populated ? values.map(csvValue).join(',') : '');
            if (populated) last = r;
        }
        if (!last) throw new Error('format');
        const csv = '\uFEFF' + rows.slice(0, last + 1).join('\r\n') + '\r\n';
        if (new TextEncoder().encode(csv).byteLength > MAX_BYTES) throw new Error('size');
        return csv;
    }

    root.posItemImport = {template, workbookCsv, MAX_BYTES};
})(typeof window === 'undefined' ? globalThis : window);
