/* Refresh the server-rendered register without navigating or losing unsubmitted fields. */
window.PosRegister = (() => {
    const workspace = '[data-pos-register]';
    const editable = [
        '#comment', '#recv_reference', '#sales_invoice_number', '#checkout-amount', '#checkout-method',
        '#checkout-due-date', '#receivable_due_date', '#stock_exception_reason', '#historical_effective_date',
        '#historical_reason', '#payment_types', '[name="reference_code"]', '#amount_tendered',
        '[name="amount_tendered"]', '#purchase-currency', '#purchase-invoice-fields input:not([name="purchase_preview_fingerprint"])',
        '#purchase-invoice-fields select', '[data-pos-invoice-line] [name^="purchase_"]', '#sales_print_after_sale', '#recv_print_after_sale',
        '#email_receipt', '#price_work_orders', '#item'
    ].join(',');
    const fieldKey = (el, index) => {
        const row = el.closest('[data-pos-invoice-line]');
        const line = row ? [row.dataset.posInvoiceLine, Number(row.dataset.purchaseFactor) || 1].join(':') : '';
        return [el.id, el.name, el.type, el.classList.contains('giftcard-input'), line, index].join('|');
    };
    function fields(root) {
        const counts = new Map();
        return Array.from(root.querySelectorAll(editable), el => {
            const key = fieldKey(el, '');
            const index = counts.get(key) || 0;
            counts.set(key, index + 1);
            return [fieldKey(el, index), el];
        });
    }
    const valueOf = el => el.type === 'checkbox' ? el.checked : el.value;
    let pending = 0;
    let tail = Promise.resolve();
    let failure = false;
    let latest = null;
    let resetTender = false;
    let submittedItem = null;
    let resyncing = false;
    let init = null;
    let renderBaseline = new Map();
    let resyncRequired = false;
    const status = (root, message) => {
        const region = root.querySelector('[data-pos-register-status]');
        region.hidden = !message;
        region.classList.toggle('sr-only', !message || message === root.dataset.posWait);
        region.textContent = message || '';
    };
    function mount(root, setup, draft, openPanels, focusKey) {
        const $root = $(root);
        init = setup;
        setup(root);
        $root.find('select.selectpicker').selectpicker?.();
        renderBaseline = new Map(fields(root).map(([key, el]) => [key, valueOf(el)]));
        let discardedCheckoutMethod = false;
        for (const [key, el] of fields(root)) {
            if (!draft?.has(key)) continue;
            const saved = draft.get(key);
            if (el.type === 'checkbox') el.checked = saved;
            else if (el.tagName !== 'SELECT' || [...el.options].some(option => option.value === saved)) {
                el.value = saved;
            } else if (el.id === 'checkout-method') {
                discardedCheckoutMethod = true;
            }
            if (el.id === 'payment_types') {
                $(el).trigger('change');
                if ($(el).data('selectpicker')) $(el).selectpicker('refresh');
            }
        }
        if (discardedCheckoutMethod) {
            // A disabled tender cannot silently turn its remembered amount into cash.
            const amount = root.querySelector('#checkout-amount');
            if (amount) amount.value = '';
        }
        const currency = root.querySelector('#purchase-currency');
        if (currency) {
            currency.dispatchEvent(new Event('pos:currency-restored'));
            root.dispatchEvent(new Event('pos:restored'));
        }
        for (const id of openPanels || []) {
            const details = root.querySelector('#' + id);
            if (details) details.open = true;
        }
        window.PosCheckout?.init();
        const focused = fields(root).find(([key]) => key === focusKey)?.[1];
        if (focused && !focused.disabled && focused.getClientRects().length) focused.focus({ preventScroll: true });

        // Bootstrap's data API initializes toggles on the first load only.
        $root.find('[data-toggle="toggle"]').bootstrapToggle?.();
        root.addEventListener('submit', event => {
            if ((pending || resyncRequired) && !event.target.matches('[data-pos-register-update], [id^="cart_"]')) {
                event.preventDefault();
                event.stopImmediatePropagation();
                status(root, pending ? root.dataset.posWait : root.dataset.posError);
                if (!pending && resyncRequired) void settle(root);
            }
        }, true);
        $root.on('submit.posRegister', 'form', function(event) {
            if (this.matches('[data-pos-register-update], [id^="cart_"]')) {
                event.preventDefault();
                request(root, this.action, this.method, $(this).serialize(), this.id);
            } else if (pending || resyncRequired) {
                event.preventDefault();
                status(root, pending ? root.dataset.posWait : root.dataset.posError);
                if (!pending && resyncRequired) void settle(root);
            }
        });
        $root.on('click.posRegister', 'a[data-pos-register-update]', function(event) {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            request(root, this.href, 'GET', '', this.id);
        });
    }

    function replace(root, next) {
        const sameOperation = root.dataset.posRegister === next.dataset.posRegister
            && root.dataset.posMode === next.dataset.posMode
            && (root.dataset.posDraft === next.dataset.posDraft || !root.dataset.posDraft);
        const sameSupplier = root.dataset.posSupplier === next.dataset.posSupplier || root.dataset.posSupplier === '-1';
        const sameCustomer = root.dataset.posCustomer === next.dataset.posCustomer;
        const draft = new Map();
        const active = document.activeElement;
        let focusKey;
        for (const [key, el] of fields(root)) {
            if (el === active) focusKey = key;
            if (!sameOperation || (resetTender && el.closest('#add_payment_form'))
                || (el.id === 'item' && el.value === submittedItem)
                || (el.matches('#recv_reference, #purchase-currency, #purchase-invoice-fields *, [data-pos-invoice-line] [name^="purchase_"]') && !sameSupplier)
                || (el.matches('#email_receipt, #checkout-due-date, #receivable_due_date, #sales_invoice_number') && !sameCustomer)) continue;
            if (valueOf(el) !== renderBaseline.get(key)) draft.set(key, valueOf(el));
        }

        const openPanels = [...root.querySelectorAll('details[open][id]')].map(panel => panel.id);
        const initializer = next.querySelector('script[data-pos-register-init]');
        if (!initializer) throw new Error('Missing register initializer');
        const source = initializer.textContent;
        initializer.remove();
        $(root).replaceWith(next);
        const script = document.createElement('script');
        script.textContent = source;
        init = null;
        document.head.appendChild(script).remove();
        if (!init) throw new Error('Register did not initialize');
        mount(next, init, draft, openPanels, focusKey);
    }

    function request(root, url, method, data, actionId) {
        if (new URL(url, location.href).origin !== location.origin) return;
        if (resyncRequired) {
            void settle(root);
            return;
        }
        if (!pending) {
            failure = false;
            latest = null;
            resetTender = false;
            submittedItem = null;
        }
        pending += 1;
        root.setAttribute('aria-busy', 'true');
        status(root, root.dataset.posWait);
        tail = tail.then(async () => {
            if (failure) return;
            try {
                const html = await $.ajax({ url, type: method, data, dataType: 'html', timeout: 15000 });
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const next = doc.querySelector(workspace);
                if (!next || next.dataset.posRegister !== root.dataset.posRegister) throw new Error('Unexpected register response');
                latest = next;
                const hasError = next.querySelector('.alert-danger');
                if (!hasError) {
                    resetTender ||= actionId === 'add_payment_form';
                    if (actionId === 'add_item_form') submittedItem = new URLSearchParams(data).get('item');
                }
            } catch {
                failure = true;
            }
        }).finally(() => {
            if (--pending !== 0) return;
            void settle(root);
        });
    }

    async function settle(root) {
        if (resyncing) return;
        try {
            if (failure) {
                // An interrupted write may have reached the server. Re-read the cart, never replay the write.
                resyncRequired = true;
                resyncing = true;
                const html = await $.ajax({ url: root.dataset.posCanonical, type: 'GET', dataType: 'html', timeout: 10000 });
                latest = new DOMParser().parseFromString(html, 'text/html').querySelector(workspace);
                if (!latest || latest.dataset.posRegister !== root.dataset.posRegister) throw new Error('Unexpected register response');
            }
            if (latest) replace(root, latest);
            resyncRequired = false;
        } catch {
            failure = true;
            resyncRequired = true;
        } finally {
            resyncing = false;
            root.removeAttribute('aria-busy');
            const current = document.querySelector(workspace);
            if (failure && current) status(current, current.dataset.posError);
        }
    }

    return {
        configure(setup) { init = setup; },
        start() {
            const root = document.querySelector(workspace);
            if (root && init) mount(root, init);
        }
    };
})();
