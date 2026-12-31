/* Keep invoice data in the existing cart rows; only the server converts money. */
window.PosPurchasePreview = {
    mount(root) {
        const review = root.querySelector('[data-purchase-review]');
        if (!review) return;
        const form = review.closest('form');
        const finishAction = form.action;
        const currency = form.elements.purchase_currency;
        const fingerprint = form.elements.purchase_preview_fingerprint;
        const status = review.querySelector('[data-purchase-status]');
        const summary = root.querySelector('[data-purchase-invoice-total]');
        const money = value => `${value} YER`;
        const isolate = value => '\u2066' + value + '\u2069';
        const foreign = () => ['SAR', 'USD'].includes(currency.value);
        const rows = [...root.querySelectorAll('[data-pos-purchase-row]')];
        const state = new Map();
        let current = currency.value;
        let timer;
        let request;
        let lastInput;
        const number = value => {
            let result = value.trim().replace(/[٠-٩۰-۹]/g, digit => String(digit.charCodeAt(0) & 15));
            const { group, decimal } = review.dataset;
            if (group && group !== decimal) result = result.split(group).join('');
            if (decimal && decimal !== '.') result = result.replace(decimal, '.');
            return result.replace('٫', '.');
        };

        function hideApplied(row) {
            const line = state.get(row);
            clearTimeout(line.appliedTimer);
            line.appliedTimer = undefined;
            line.applied.hidden = true;
        }

        function flashApplied(row) {
            hideApplied(row);
            const line = state.get(row);
            line.applied.hidden = false;
            line.appliedTimer = setTimeout(() => hideApplied(row), 3000);
        }

        function setCurrency(switching = false) {
            const active = currency.value !== '';
            const isForeign = foreign();
            fingerprint.disabled = !isForeign;
            review.hidden = !isForeign;
            summary.hidden = !isForeign;
            for (const el of root.querySelectorAll('[data-purchase-legacy]')) el.hidden = active;
            for (const row of rows) {
                const { price, base, reference, adjustments, values } = state.get(row);
                if (switching) {
                    if (['SAR', 'USD'].includes(current)) values[current] = price.value;
                    if (reference.value && state.get(row).undo !== null) base.value = state.get(row).undo;
                    reference.value = '';
                    state.get(row).undo = null;
                    if (isForeign) price.value = values[currency.value] ?? '';
                    for (const input of adjustments.querySelectorAll('input,select')) {
                        input.value = input.tagName === 'SELECT' ? 'fixed' : '0';
                    }
                    adjustments.open = false;
                }
                if (isForeign && price.value === '' && !Object.hasOwn(values, currency.value)) {
                    const factor = Number(row.dataset.purchaseFactor) || 1;
                    price.value = JSON.parse(price.dataset.purchaseDefaults)[currency.value]?.[factor] ?? '';
                }
                price.parentElement.hidden = !isForeign;
                if (isForeign) {
                    row.querySelector('[data-purchase-label]').textContent = currency.value === 'SAR' ? review.dataset.costSar : review.dataset.costUsd;
                } else if (active) {
                    price.value = number(base.value);
                }
                price.disabled = !active;
                price.required = isForeign;
                reference.disabled = !isForeign;
                adjustments.hidden = !active;
                for (const el of adjustments.querySelectorAll('input,select')) el.disabled = !active;
                row.querySelector('[data-purchase-yercost-label]').hidden = !isForeign;
                row.querySelector('[data-purchase-cart-total]').hidden = !isForeign;
                if (isForeign && reference.value && state.get(row).undo === null) {
                    state.get(row).undo = base.value;
                    base.value = (row.dataset.purchaseMeasured === '1' ? String(Number(reference.value)*Number(row.dataset.purchaseFactor||1)) : reference.value).replace('.', review.dataset.decimal || '.');
                }
                if (!isForeign || !reference.value) hideApplied(row);
            }
            current = currency.value;
        }

        function clear() {
            clearTimeout(timer);
            request?.abort();
            request = null;
            fingerprint.value = '';
            summary.textContent = review.dataset.wait;
            status.textContent = '';
            for (const row of rows) {
                row.querySelector('[data-purchase-comparison]').hidden = true;
                row.querySelector('[data-purchase-cart-total]').textContent = '—';
            }
        }

        function render(data, complete) {
            for (const line of data.lines) {
                const row = root.querySelector(`[data-pos-purchase-row="${line.line}"]`);
                if (!row) continue;
                const { base, reference, undo } = state.get(row);
                row.querySelector('[data-purchase-cart-total]').textContent = money(line.line_total);
                if (reference.value && Number(reference.value) !== Number(line.new)) {
                    reference.value = '';
                    if (undo !== null) base.value = undo;
                    state.get(row).undo = null;
                }
                if (!reference.value) hideApplied(row);
                const comparison = row.querySelector('[data-purchase-comparison]');
                comparison.querySelector('[data-purchase-cart-cost]').textContent = money(line.new_display ?? line.new);
                comparison.dataset.value = line.new;
                comparison.dataset.display = line.new_display ?? line.new;
                comparison.hidden = !!reference.value || Number(number(base.value)) === Number(line.new_display ?? line.new);
            }
            status.textContent = review.dataset.rateLabel + ': ' + isolate(`1 ${data.currency} = ${money(data.rate)} · ${data.date}`);
            summary.textContent = complete
                ? review.dataset.totalLabel + ': ' + isolate(`${data.original_total} ${data.currency} → ${money(data.total)}`)
                : '—';
            fingerprint.value = data.fingerprint;
        }

        function previewInput() {
            const completeRows = rows.filter(row => {
                const { price, adjustments } = state.get(row);
                return price.value.trim() !== '' && [...adjustments.querySelectorAll('input')].every(input => input.value.trim() !== '');
            });
            const lines = new Set(completeRows.map(row => row.dataset.posPurchaseRow));
            const complete = lines.size === rows.length && lines.size > 0;
            const body = new URLSearchParams();
            for (const [key, value] of new FormData(form)) {
                const line = /^purchase_(?:unit_price|discount|discount_type|charges)\[(\d+)\]$/.exec(key);
                if (key === review.dataset.csrf || key === 'receiving_request_key'
                    || ['purchase_inline', 'purchase_currency', 'purchase_invoice_date'].includes(key)
                    || (line && lines.has(line[1]))) {
                    body.append(key, value);
                }
            }
            if (!complete) body.append('purchase_partial', '1');
            return { body, complete, ready: lines.size > 0 && form.elements.purchase_invoice_date.value !== '' };
        }

        async function load() {
            if (!root.isConnected || !foreign()) return;
            const { body, complete, ready } = previewInput();
            if (!ready) {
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
                render(data, complete);
            } catch {
                if (request !== controller || !root.isConnected) return;
                status.textContent = review.dataset.retry;
                summary.textContent = '—';
            } finally {
                clearTimeout(timeout);
                if (request === controller) request = null;
            }
        }

        function schedule(force = false) {
            if (!foreign()) {
                clear();
                return;
            }
            const input = previewInput().body.toString();
            if (!force && input === lastInput) return;
            lastInput = input;
            clear();
            timer = setTimeout(load, 300);
        }

        for (const row of rows) {
            const price = row.querySelector('[data-purchase-input]');
            const base = row.querySelector('[name="price"]');
            const reference = row.querySelector('[name^="purchase_reference_cost"]');
            const adjustments = row.querySelector('[data-purchase-adjustments]');
            const applied = row.querySelector('[data-purchase-applied]');
            state.set(row, {price, base, reference, adjustments, applied, values: {}, undo: null});
            row.querySelector('[data-purchase-apply]')?.addEventListener('click', () => {
                const value = row.querySelector('[data-purchase-comparison]').dataset.value;
                if (!foreign() || !value || root.querySelector('#historical_effective_date')?.value) return;
                state.get(row).undo = base.value;
                base.value = (row.querySelector('[data-purchase-comparison]').dataset.display || value).replace('.', review.dataset.decimal || '.');
                reference.value = value;
                row.querySelector('[data-purchase-comparison]').hidden = true;
                flashApplied(row);
            });
            base.addEventListener('input', () => {
                if (foreign()) {
                    reference.value = '';
                    hideApplied(row);
                    schedule(true);
                } else if (currency.value === 'YER') {
                    price.value = number(base.value);
                }
            });
        }
        currency.addEventListener('change', () => {
            setCurrency(current !== currency.value);
            schedule(true);
        });
        for (const event of ['input', 'change']) {
            root.addEventListener(event, ({ target }) => {
                if (target.matches('[name="effective_date"]') && target.value) {
                    for (const [row, { reference, base, undo }] of state) {
                        if (reference.value && undo !== null) base.value = undo;
                        reference.value = '';
                        state.get(row).undo = null;
                        hideApplied(row);
                    }
                }
                if (target.matches('[name="purchase_invoice_date"], [data-purchase-input], [data-purchase-adjustments] :is(input, select)')) schedule();
            });
        }
        review.querySelector('[data-purchase-refresh]').addEventListener('click', () => {
            clear();
            void load();
        });
        form.addEventListener('submit', event => {
            if (form.action !== finishAction) return;
            if (currency.value === 'YER') setCurrency();
            if (!foreign() || fingerprint.value) return;
            event.preventDefault();
            if (!request) {
                clearTimeout(timer);
                void load();
            }
            status.focus();
        });
        setCurrency();
        root.addEventListener('pos:restored', () => {
            current = currency.value;
            setCurrency();
            schedule(true);
        });
        schedule();
    }
};
