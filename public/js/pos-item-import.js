/* global XLSX */
(function (root) {
    'use strict';

    const MAX_BYTES = 5 * 1024 * 1024;
    const MAX_ROWS = 20000;
    const MAX_COLUMNS = 256;
    const UNIT = /^Unit (?:[1-9]|1[0-2]) (?:Name|Factor|Price|Barcode)$/;
    const SPECIAL = new Set(['Cost SAR', 'Cost USD', 'Base Unit', 'Purchase Unit']);
    const CUSTOM_SHEET = 'قالب مخصص';
    const isExtended = key => SPECIAL.has(key) || UNIT.test(key);
    const isBarcode = key => key === 'Barcode' || /^Unit \d+ Barcode$/.test(key);
    const isTextIdentifier = key => isBarcode(key) || key === 'HSN';
    const normalizeNumber = value => value.trim().replace(/[٠-٩۰-۹]/g, digit => String(digit.charCodeAt(0) & 15)).replace('٫', '.');

    function shortKeys(labels, units = true) {
        return ['Item Name', 'Category', 'Cost Price', ...(units && Object.hasOwn(labels, 'Cost SAR') ? ['Cost SAR'] : []), 'Unit Price',
            ...Object.keys(labels).filter(key => key.startsWith('location_')), 'Barcode',
            ...(units && Object.hasOwn(labels, 'Base Unit') ? ['Base Unit', 'Unit 1 Name', 'Unit 1 Factor', 'Unit 1 Price', 'Unit 1 Barcode'] : [])];
    }

    function validateCustomKeys(keys, labels) {
        if (!Array.isArray(keys) || !keys.length || keys.length > MAX_COLUMNS || new Set(keys).size !== keys.length
            || keys.some(k => !Object.hasOwn(labels, k)) || (!keys.includes('Item Name') && !keys.includes('Id'))) throw new Error('headers');
        for (let slot = 1; slot <= 12; slot++) {
            if (['Factor','Price','Barcode'].some(k => keys.includes('Unit ' + slot + ' ' + k)) && !keys.includes('Unit ' + slot + ' Name')) throw new Error('headers');
        }
        return keys;
    }

    function template(xlsx, labels, mode = 'full', selected = []) {
        const columns = mode === 'short' ? shortKeys(labels) : mode === 'custom' ? validateCustomKeys(selected, labels) : Object.keys(labels);
        const headers = columns.map(key => labels[key]);
        if (!headers.length || headers.length > MAX_COLUMNS || headers.some(label => typeof label !== 'string')) throw new Error('headers');
        const sheet = xlsx.utils.aoa_to_sheet([headers]);
        sheet['!cols'] = headers.map((label, index) => ({
            wch: columns[index] === 'Item Name' ? 36 : isTextIdentifier(columns[index]) ? 26 : Math.min(42, Math.max(18, label.length + 5))
        }));
        // Keep every product and package barcode as text, including leading zeros.
        const barcodeColumns = columns.map((key, index) => isTextIdentifier(key) ? index : -1).filter(index => index >= 0);
        for (const barcode of barcodeColumns) {
            for (let row = 1; row <= 500; row++) sheet[xlsx.utils.encode_cell({r: row, c: barcode})] = {t:'s', v:'', z:'@'};
        }
        if (barcodeColumns.length) sheet['!ref'] = xlsx.utils.encode_range({s:{r:0,c:0},e:{r:500,c:headers.length-1}});
        const book = xlsx.utils.book_new();
        book.Workbook = {Views: [{RTL: true}]};
        xlsx.utils.book_append_sheet(book, sheet, mode === 'custom' ? CUSTOM_SHEET : 'الأصناف');
        return book;
    }

    function workbookImport(xlsx, buffer, labels, review = false) {
        if (buffer.byteLength < 4 || buffer.byteLength > MAX_BYTES) throw new Error('size');
        const bytes = new Uint8Array(buffer);
        if (bytes[0] !== 0x50 || bytes[1] !== 0x4b || bytes[2] !== 3 || bytes[3] !== 4) throw new Error('format');
        const book = xlsx.read(buffer, {type:'array', sheetRows:MAX_ROWS+2, cellDates:false, cellFormula:true, cellText:true});
        const sheetName = book.SheetNames[0];
        const sheet = book.Sheets[sheetName];
        if (!sheet || !sheet['!ref'] || book.SheetNames.length !== 1) throw new Error('format');
        const range = xlsx.utils.decode_range(sheet['!fullref'] || sheet['!ref']);
        if (range.s.r !== 0 || range.s.c !== 0 || range.e.r > MAX_ROWS || range.e.c >= MAX_COLUMNS) throw new Error('size');
        const aliases = new Map(Object.entries(labels).map(([key,label]) => [label,key]));
        const canonical = Object.keys(labels);
        const legacy = canonical.filter(key => !isExtended(key));
        const cellAt = (r,c) => sheet[xlsx.utils.encode_cell({r,c})];
        const headers = [];
        for (let c = 0; c <= range.e.c; c++) {
            const cell = cellAt(0,c);
            if (!cell || cell.f || cell.F || cell.t !== 's') throw new Error('headers');
            headers.push(aliases.get(cell.v) || cell.v);
        }
        const matches = keys => headers.length === keys.length && new Set(headers).size === keys.length && headers.every(header => keys.includes(header));
        const custom = sheetName === CUSTOM_SHEET;
        const extended = custom || headers.some(isExtended);
        const full = !extended && matches(legacy);
        const short = !extended && !full && matches(shortKeys(labels, false));
        if (custom) validateCustomKeys(headers, labels);
        else if (extended && !matches(canonical) && !matches(shortKeys(labels))) throw new Error('headers');
        else if (!extended && !full && !short) throw new Error('headers');
        // Old short/full files retain their existing server contract. New files
        // preserve actual selected fields rather than filling omitted columns.
        const output = extended ? headers : legacy;
        const csvValue = value => '"' + value.replace(/"/g,'""') + '"';
        const rows = [output.map(csvValue).join(',')];
        const barcodes = new Set(), rowError = (key,row,field = '',barcode = '') => Object.assign(new Error(key),{row,field,barcode});
        const issues = [];
        let last = 0, total = 0, valid = 0;
        for (let r = 1; r <= range.e.r; r++) {
            const raw = key => {
                const index = headers.indexOf(key), cell = index < 0 ? null : cellAt(r,index);
                return cell && cell.v != null ? String(cell.v).slice(0,255) : '';
            };
            try {
                const values = headers.map((header,c) => {
                    const cell = cellAt(r,c);
                    if (!cell) return '';
                    if (cell.f || cell.F || !['s','n','z'].includes(cell.t)) throw rowError('cells',r+1,header);
                    if (cell.v === undefined || cell.v === null || cell.v === '') return '';
                    if ((isBarcode(header) || (extended && header === 'HSN')) && cell.t !== 's') throw rowError('barcode',r+1,header,String(cell.v));
                    return String(cell.v);
                });
                if (!values.some(value => (short || extended) ? value.trim() !== '' : value !== '')) { rows.push(''); continue; }
                const row = new Map(headers.map((header,index) => [header,values[index]]));
                if (short || extended) {
                    const get = key => (row.get(key) ?? '').trim();
                    const isUpdate = extended && get('Id') !== '' && get('Id') !== '0';
                    if (!isUpdate) {
                        const missing = get('Item Name') === '' ? 'Item Name' : get('Unit Price') === '' ? 'Unit Price' :
                            (get('Cost Price') === '' && get('Cost SAR') === '' && get('Cost USD') === '') ? 'Cost Price' : '';
                        if (missing) throw rowError('required',r+1,missing);
                    }
                    if (get('Cost SAR') !== '' && get('Cost USD') !== '') throw rowError('foreign_cost',r+1);
                    for (const key of headers) {
                        const quantity = key.startsWith('location_') || key === 'Reorder Level' || /^Unit \d+ Factor$/.test(key);
                        const price = key === 'Cost Price' || key === 'Unit Price' || /^Unit \d+ Price$/.test(key);
                        const fx = key === 'Cost SAR' || key === 'Cost USD';
                        if (quantity || price || fx) {
                            const value = normalizeNumber(get(key));
                            if (extended && /^Unit \d+ Price$/.test(key) && ['auto','تلقائي'].includes(value.toLowerCase())) { row.set(key,value); continue; }
                            const pattern = quantity ? /^\d{1,12}(?:\.\d{1,3})?$/ : fx ? /^\d{1,13}(?:\.\d{1,8})?$/ : /^\d{1,13}(?:\.\d{1,2})?$/;
                            if (value !== '' && !pattern.test(value)) throw rowError('number',r+1,key);
                            row.set(key,value);
                        } else if (isBarcode(key)) {
                            const barcode = get(key);
                            if (barcode) {
                                const normalized = barcode.toLowerCase();
                                if (!review && barcodes.has(normalized)) throw rowError('duplicate',r+1,key,barcode);
                                barcodes.add(normalized);
                            }
                            row.set(key,barcode);
                        } else if (key === 'Item Name' || key === 'Category' || key === 'Base Unit' || /^Unit \d+ Name$/.test(key)) row.set(key,get(key));
                    }
                    if (extended) {
                        for (let slot = 1; slot <= 12; slot++) {
                            const name = get('Unit '+slot+' Name'),factor = get('Unit '+slot+' Factor');
                            if ((!name && (factor || get('Unit '+slot+' Price') || get('Unit '+slot+' Barcode'))) || (name && !factor && !isUpdate)) throw rowError('unit_fields',r+1,'Unit '+slot+' Name');
                        }
                    }
                }
                rows.push(output.map(header => csvValue(row.get(header) ?? '')).join(','));
                last = r;
                total++;
                valid++;
            } catch (error) {
                if (!review || !Number.isInteger(error.row)) throw error;
                issues.push({row:r+1, name:raw('Item Name'), barcode:error.barcode || raw('Barcode'), field:error.field || '', key:error.message, conflict:{}});
                // Preserve the original row number for the server review.
                rows.push('');
                last = r;
                total++;
            }
        }
        if (!last) throw new Error('format');
        const csv = '\uFEFF' + rows.slice(0,last+1).join('\r\n') + '\r\n';
        if (new TextEncoder().encode(csv).byteLength > MAX_BYTES) throw new Error('size');
        return {csv, schema:extended ? 'extended-v1' : '', ...(review ? {issues,total,valid} : {})};
    }

    function workbookCsv(xlsx, buffer, labels) {
        return workbookImport(xlsx, buffer, labels).csv;
    }
    root.posItemImport = {template, workbookCsv, workbookImport, reviewWorkbook: (xlsx,buffer,labels) => workbookImport(xlsx,buffer,labels,true), shortKeys, validateCustomKeys, MAX_BYTES};
})(typeof window === 'undefined' ? globalThis : window);
