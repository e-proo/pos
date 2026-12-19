/* global AbortController, FormData, URLSearchParams */
window.PosPurchasePreview = {
    mount(root) {
        const review = root.querySelector('[data-purchase-review]');
        if (!review) return;
        const form = review.closest('form');
        const finishAction = form.action;
        const currency = form.elements.purchase_currency;
        const fields = root.querySelector('#purchase-invoice-fields');
        const fingerprint = form.elements.purchase_preview_fingerprint;
        const status = review.querySelector('[data-purchase-status]');
        const summary = root.querySelector('[data-purchase-invoice-total]');
        const money = value => `${value} YER`;
        const isolate = value => '\u2066' + value + '\u2069';
        const foreign = () => ['SAR', 'USD'].includes(currency.value);
        const validInput = () => form.elements.purchase_invoice_date.value
            && [...fields.querySelectorAll('[name^="purchase_unit_price"], [name^="purchase_discount["], [name^="purchase_charges"]')]
                .every(input => input.value.trim() !== '');
        let timer;
        let request;
        let lastInput;

        function clear() {
            clearTimeout(timer);
            request?.abort();
            request = null;
            fingerprint.value = '';
            const active = foreign();
            fingerprint.disabled = !active;
            review.hidden = !active;
            summary.hidden = !active;
            summary.textContent = review.dataset.wait;
            status.textContent = '';
            for (const el of root.querySelectorAll('[data-purchase-legacy]')) el.hidden = active;
            for (const el of root.querySelectorAll('[data-purchase-cart-cost], [data-purchase-cart-total], [data-purchase-only]')) {
                el.hidden = !active;
                el.textContent = '—';
            }
            for (const el of fields.querySelectorAll('[data-purchase-comparison]')) el.hidden = true;
        }

        function render(data) {
            for (const line of data.lines) {
                const row = root.querySelector(`[data-pos-purchase-row="${line.line}"]`);
                const panel = fields.querySelector(`[data-pos-invoice-line^="${line.line}:"] [data-purchase-comparison]`);
                row.querySelector('[data-purchase-cart-cost]').textContent = money(line.new);
                row.querySelector('[data-purchase-cart-total]').textContent = money(line.line_total);
                for (const el of panel.querySelectorAll('[data-comparison-field]')) {
                    const value = line[el.dataset.comparisonField];
                    el.hidden = value === null;
                    el.querySelector('bdi').textContent = value === null ? ''
                        : el.dataset.comparisonField === 'pack' ? value : money(value);
                }
                panel.querySelector('[data-purchase-below]').hidden = !line.below_cost;
                panel.hidden = false;
            }
            status.textContent = review.dataset.rateLabel + ': ' + isolate(`1 ${data.currency} = ${money(data.rate)} · ${data.date}`);
            summary.textContent = review.dataset.totalLabel + ': ' + isolate(`${data.original_total} ${data.currency} → ${money(data.total)}`);
            fingerprint.value = data.fingerprint;
        }

        function previewInput() {
            const body = new URLSearchParams();
            for (const [key, value] of new FormData(form)) {
                if (key === review.dataset.csrf || key === 'receiving_request_key'
                    || (/^purchase_/.test(key) && key !== 'purchase_preview_fingerprint' && key !== 'purchase_invoice_reference')) {
                    body.append(key, value);
                }
            }
            return body;
        }

        async function load() {
            if (!root.isConnected || !foreign()) return;
            const body = previewInput();
            lastInput = body.toString();
            if (!validInput()) {
                status.textContent = review.dataset.check;
                summary.textContent = '—';
                return;
            }
            status.textContent = review.dataset.wait;
            const controller = new AbortController();
            request = controller;
            const timeout = setTimeout(() => controller.abort(), 12000);
            try {
                const response = await fetch(review.dataset.url, {
                    method: 'POST', body, signal: controller.signal,
                    mode: 'same-origin', headers: { Accept: 'application/json' },
                });
                const data = await response.json();
                if (request !== controller || !root.isConnected) return;
                if (!response.ok) {
                    status.textContent = data.message || review.dataset.retry;
                    summary.textContent = '—';
                    return;
                }
                render(data);
            } catch {
                if (request !== controller || !root.isConnected) return;
                status.textContent = review.dataset.retry;
                summary.textContent = '—';
            } finally {
                clearTimeout(timeout);
                if (request === controller) request = null;
            }
        }

        function schedule() {
            const input = previewInput().toString();
            if (input === lastInput) return;
            lastInput = input;
            clear();
            if (foreign()) timer = setTimeout(load, 350);
        }
        currency.addEventListener('change', schedule);
        for (const event of ['input', 'change']) {
            form.addEventListener(event, ({ target }) => {
                if (fields.contains(target) && target.name?.startsWith('purchase_')
                    && target.name !== 'purchase_invoice_reference') schedule();
            });
        }
        review.querySelector('[data-purchase-refresh]').addEventListener('click', () => {
            clear();
            void load();
        });
        form.addEventListener('submit', event => {
            if (form.action !== finishAction || !foreign() || fingerprint.value) return;
            event.preventDefault();
            if (!request) {
                clearTimeout(timer);
                void load();
            }
            status.focus();
        });
        // The register restores edited fields just after mounting a new cart fragment.
        schedule();
    }
};
