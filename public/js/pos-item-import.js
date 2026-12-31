/* global XLSX */
(function (root) {
    'use strict';

    const MAX_BYTES = 5 * 1024 * 1024;
    const MAX_ROWS = 20000;
    const MAX_COLUMNS = 256;

    function shortKeys(labels) {
        return ['Item Name', 'Category', 'Cost Price', 'Unit Price',
            ...Object.keys(labels).filter((key) => key.startsWith('location_')), 'Barcode'];
    }

    function template(xlsx, labels, mode = 'full') {
        const columns = mode === 'short' ? shortKeys(labels) : Object.keys(labels);
        const headers = columns.map((key) => labels[key]);
        if (!headers.length || headers.length > MAX_COLUMNS || headers.some((label) => typeof label !== 'string')) {
            throw new Error('headers');
        }
        const sheet = xlsx.utils.aoa_to_sheet([headers]);
        sheet['!cols'] = headers.map((label, index) => ({
            wch: columns[index] === 'Item Name' ? 36 : columns[index] === 'Barcode' ? 26 : Math.min(42, Math.max(18, label.length + 5))
        }));
        // Preformat barcode as text so Excel retains leading zeros and long identifiers.
        const barcode = columns.indexOf('Barcode');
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
        const canonical = Object.keys(labels);
        const headers = [];
        const cellAt = (r, c) => sheet[xlsx.utils.encode_cell({r, c})];
        for (let c = 0; c <= range.e.c; c++) {
            const cell = cellAt(0, c);
            if (!cell || cell.f || cell.F || cell.t !== 's') {
                throw new Error('headers');
            }
            headers.push(aliases.get(cell.v) || cell.v);
        }
        const matches = (keys) => headers.length === keys.length
            && new Set(headers).size === keys.length
            && headers.every((header) => keys.includes(header));
        const full = matches(canonical);
        const short = !full && matches(shortKeys(labels));
        if (!full && !short) throw new Error('headers');

        // Expand only the exact short schema to the existing CSV contract.
        // In particular the canonical ID is always blank in short imports.
        // The server remains responsible for grants, duplicates and atomic saves.
        const csvValue = (value) => '"' + value.replace(/"/g, '""') + '"';
        const rows = [canonical.map(csvValue).join(',')];
        const barcodes = new Set();
        const rowError = (key, row) => Object.assign(new Error(key), {row});
        const required = ['Item Name', 'Cost Price', 'Unit Price'];
        const normalizeNumber = (value) => value.trim().replace(/[٠-٩۰-۹]/g, (digit) => String(digit.charCodeAt(0) & 15)).replace('٫', '.');
        let last = 0;
        for (let r = 1; r <= range.e.r; r++) {
            const values = headers.map((header, c) => {
                const cell = cellAt(r, c);
                if (!cell) return '';
                if (cell.f || cell.F || !['s', 'n', 'z'].includes(cell.t)) {
                    throw rowError('cells', r + 1);
                }
                if (cell.v === undefined || cell.v === null || cell.v === '') return '';
                if (header === 'Barcode' && cell.t !== 's') throw rowError('barcode', r + 1);
                return String(cell.v);
            });
            const populated = values.some((value) => short ? value.trim() !== '' : value !== '');
            if (!populated) {
                rows.push('');
                continue;
            }

            const row = new Map(headers.map((header, index) => [header, values[index]]));
            if (short) {
                for (const key of required) {
                    const value = row.get(key).trim();
                    if (value === '') throw rowError('required', r + 1);
                    row.set(key, value);
                }
                row.set('Category', row.get('Category').trim());
                const numbers = ['Cost Price', 'Unit Price', ...headers.filter((key) => key.startsWith('location_'))];
                for (const key of numbers) {
                    const value = normalizeNumber(row.get(key));
                    const quantity = key.startsWith('location_');
                    const pattern = quantity ? /^\d{1,12}(?:\.\d{1,3})?$/ : /^\d{1,13}(?:\.\d{1,2})?$/;
                    if (value === '' && quantity) {
                        row.set(key, '');
                        continue; // existing importer uses zero for new items
                    }
                    if (!pattern.test(value)) throw rowError('number', r + 1);
                    row.set(key, value);
                }
                const barcode = row.get('Barcode').trim();
                if (barcode) {
                    const normalized = barcode.toLowerCase();
                    if (barcodes.has(normalized)) throw rowError('duplicate', r + 1);
                    barcodes.add(normalized);
                }
                row.set('Barcode', barcode);
            }
            rows.push(canonical.map((header) => csvValue(row.get(header) ?? '')).join(','));
            last = r;
        }
        if (!last) throw new Error('format');
        const csv = '\uFEFF' + rows.slice(0, last + 1).join('\r\n') + '\r\n';
        if (new TextEncoder().encode(csv).byteLength > MAX_BYTES) throw new Error('size');
        return csv;
    }

    root.posItemImport = {template, workbookCsv, MAX_BYTES};
})(typeof window === 'undefined' ? globalThis : window);
