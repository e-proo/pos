/* global bidi_js, jQuery, XLSX, posExportFonts */
(function ($) {
    'use strict';

    const tableExport = $.fn.tableExport;
    const rtlText = /[\u0590-\u08ff\ufb1d-\ufdff\ufe70-\ufeff]/u;

    if (typeof tableExport !== 'function') {
        return;
    }

    const bidi = bidi_js();

    function configurePdf(options, rtl, needsUnicode) {
        options.jspdf ??= {};
        const pdf = options.jspdf;
        if (needsUnicode) {
            const existing = pdf.onDocCreated;
            pdf.onDocCreated = function (doc) {
                existing?.call(this, doc);
                Object.entries(posExportFonts).forEach(([style, content]) => {
                    const file = 'POS-PrintFont-' + style + '.ttf';
                    doc.addFileToVFS(file, content);
                    doc.addFont(file, 'POSPrintFont', style);
                });
                doc.setFont('POSPrintFont', 'normal');
                const drawText = doc.text;
                doc.text = function (text, x, y, settings) {
                    const visualOrder = line => {
                        if (!rtlText.test(line)) {
                            return line;
                        }
                        const shaped = doc.processArabic(line);
                        return bidi.getReorderedString(shaped, bidi.getEmbeddingLevels(shaped, rtl ? 'rtl' : 'auto'));
                    };
                    text = Array.isArray(text) ? text.map(visualOrder) : visualOrder(text);
                    settings = {
                        ...settings,
                        isInputVisual: true,
                        isInputRtl: false,
                        isOutputVisual: true,
                        isOutputRtl: false
                    };
                    return drawText.call(this, text, x, y, settings);
                };
            };
        }

        if (rtl) {
            const {left = 20, right = 10} = pdf.margins || {};
            pdf.margins = {...pdf.margins, left: right, right: left};
            pdf.autotable ??= {};
            pdf.autotable.tableExport ??= {};
            const existing = pdf.autotable.tableExport.onBeforeAutotable;
            pdf.autotable.tableExport.onBeforeAutotable = function (table, columns, rows, settings) {
                existing?.call(this, table, columns, rows, settings);
                // The exporter indexes styles, links and rendered values by numeric column key.
                const order = columns.map(column => column.key).reverse();
                const cells = settings.tableExport.teCells;
                columns.reverse().forEach((column, index) => {
                    column.key = index;
                });
                rows.forEach((row, index) => {
                    const values = order.map(key => row[key]);
                    const metadata = order.map(key => cells[index + ':' + key]);
                    row.splice(0, row.length, ...values);
                    metadata.forEach((cell, column) => {
                        cells[index + ':' + column] = cell;
                    });
                });
            };
        }
    }

    function exportRtlWorkbook(tables, options) {
        const write = XLSX.write;
        // TableExport calls the writer synchronously. Set native sheet direction before
        // serialization so the original cell types, formats and column order stay intact.
        XLSX.write = function (book, settings) {
            book.Workbook ??= {};
            book.Workbook.Views ??= [];
            book.Workbook.Views[0] = {...book.Workbook.Views[0], RTL: true};
            return write.call(this, book, settings);
        };
        try {
            return tableExport.call(tables, options);
        } finally {
            XLSX.write = write;
        }
    }

    $.fn.tableExport = function (settings) {
        if (!settings || !this.length) {
            return tableExport.apply(this, arguments);
        }
        const rtl = getComputedStyle(this[0]).direction === 'rtl';
        const options = $.extend(true, {}, settings);

        if (options.type === 'pdf') {
            // The configured Arabic/Latin font applies even to a numeric-only or English table.
            configurePdf(options, rtl, Boolean(window.posPrintFonts) || rtl || Array.from(this).some(table => rtlText.test(table.textContent)));
        }
        if (rtl && ['excel', 'xls', 'xlsx'].includes(options.type)) {
            options.mso = {...options.mso, rtl: true};
            if (options.type === 'xlsx' || options.mso.fileFormat === 'xlsx') {
                return exportRtlWorkbook(this, options);
            }
        }
        // CSV, TXT, JSON, XML and SQL keep logical field order and UTF-8 text.
        return tableExport.call(this, options);
    };
})(jQuery);
