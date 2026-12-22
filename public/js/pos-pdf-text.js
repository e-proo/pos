/* One Arabic shaping / bidi pass per PDF line, shared by statement and table exports.
 * jsPDF 4.2.1 has an automatic preProcessText shaper. Running that on already
 * reordered text turns visual lam+alef into an erroneous ligature (سالم → سلام).
 */
(function (root) {
    'use strict';
    const rtlText = /[\u0590-\u08ff\ufb1d-\ufdff\ufe70-\ufeff]/u;
    // Isolate entire LTR references, signed amounts, dates and date/time tokens.
    // UBA would otherwise reverse parts of an ISO date or move the minus/# sign
    // to the other side when a token follows Arabic text.
    const ltrRun = /[+#\u2212-]?[A-Za-z0-9\u0660-\u0669\u06f0-\u06f9]+(?:[._:/@,+%#\u066b\u066c-][A-Za-z0-9\u0660-\u0669\u06f0-\u06f9]+|[ \u00a0]+(?:[\/–][ \u00a0]+)?[+#\u2212-]?[A-Za-z0-9\u0660-\u0669\u06f0-\u06f9]+)*(?:%|٪)?/g;
    const installed = new WeakSet();

    function visualLine(value, doc, bidi, rtl) {
        const text = String(value);
        if (!rtlText.test(text)) return text;
        const shaped = doc.processArabic(text);
        const isolated = shaped.replace(ltrRun, token => '\u2066' + token + '\u2069');
        return bidi.getReorderedString(isolated, bidi.getEmbeddingLevels(isolated, rtl ? 'rtl' : 'auto'))
            .replace(/[\u2066-\u2069]/g, '');
    }

    root.posInstallPdfText = function (doc, bidi, rtl) {
        if (installed.has(doc)) return;
        // Only remove the Arabic parser on THIS PDF instance. Leave other
        // preprocessors, UTF-8 font encoding and other documents untouched.
        const events = doc.internal.events;
        const automatic = Object.entries(events.getTopics().preProcessText || {})
            .filter(([, listener]) => listener[0] === doc.processArabic);
        if (automatic.length !== 1 || !events.unsubscribe(automatic[0][0])) {
            throw new Error('Unexpected jsPDF Arabic preprocessing configuration');
        }
        doc.setR2L(false);

        // jsPDF wraps logical text before publishing preProcessText. Reorder each
        // of those lines only, not the entire paragraph before it wraps.
        // Its width calculator also calls the Arabic parser. During alignment,
        // measure the already visual glyph sequence directly instead of shaping
        // a second time. Logical text measured by AutoTable still uses jsPDF.
        let visualLines = null;
        const originalWidth = doc.getStringUnitWidth;
        doc.getStringUnitWidth = function (text, options = {}) {
            options ||= {};
            const font = options.font || this.internal.getFont();
            if (visualLines?.has(text) && typeof font.metadata?.widthOfString === 'function') {
                const fontSize = options.fontSize || this.internal.getFontSize();
                const charSpace = options.charSpace ?? this.internal.getCharSpace();
                return font.metadata.widthOfString(text, fontSize, charSpace) / fontSize;
            }
            return originalWidth.call(this, text, options);
        };
        const originalText = doc.text;
        doc.text = function (...args) {
            const previous = visualLines;
            visualLines = new Set();
            try {
                return originalText.apply(this, args);
            } finally {
                visualLines = previous;
            }
        };
        events.subscribe('preProcessText', payload => {
            const line = value => {
                const visual = visualLine(value, doc, bidi, rtl);
                visualLines?.add(visual);
                return visual;
            };
            payload.text = Array.isArray(payload.text)
                ? payload.text.map(value => Array.isArray(value) ? [line(value[0]), ...value.slice(1)] : line(value))
                : line(payload.text);
            Object.assign(payload.options, {
                isInputVisual: true,
                isInputRtl: false,
                isOutputVisual: true,
                isOutputRtl: false,
                R2L: false
            });
        });
        installed.add(doc);
    };
})(typeof window !== 'undefined' ? window : globalThis);
