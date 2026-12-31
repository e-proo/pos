window.PosCheckout = (() => {
    'use strict';
    let pageShow;
    function init() {
        if (pageShow) window.removeEventListener('pageshow', pageShow);
        const panel = document.getElementById('pos-checkout');
        if (!panel) return;

        const amount = document.getElementById('checkout-amount');
        const method = document.getElementById('checkout-method');
        const amountHelp = document.getElementById('checkout-cash-help');
        const amountLabel = document.getElementById('checkout-amount-label');
        const form = document.getElementById('buttons_form');
        const feedback = document.getElementById('checkout-feedback');
        const options = document.getElementById('checkout-credit-options');
        const confirm = document.getElementById('checkout-credit-confirm');
        const dueDate = document.getElementById('checkout-due-date');
        const intent = document.getElementById('checkout-intent');
        const shortNote = document.getElementById('checkout-short-note');
        const fullCredit = document.getElementById('checkout-full-credit');
        const buttons = [...document.querySelectorAll('[data-checkout-submit]')];
        const scale = Number(panel.dataset.scale);
        const factor = 10 ** scale;
        const asUnits = (value) => {
            const [whole, fraction = ''] = value.split('.');
            return Number(whole) * factor + Number(fraction.padEnd(scale, '0'));
        };
        const total = asUnits(panel.dataset.total);
        const cashDue = () => (method.value === 'cash' ? asUnits(panel.dataset.cashTotal) : total) - asUnits(panel.dataset.paid);
        const outstanding = total - asUnits(panel.dataset.paid);
        const modern = panel.dataset.modern === '1';
        const formatter = new Intl.NumberFormat(document.documentElement.lang || undefined, {
            ...(modern ? {numberingSystem: 'latn'} : {}),
            minimumFractionDigits: scale,
            maximumFractionDigits: scale
        });
        const cashField = form.elements.namedItem('inventory_request_key');
        const key = cashField ? 'pos.checkout.cash.' + cashField.value : null;

        const parse = (raw) => {
            const text = raw.trim().replace(/[٠-٩۰-۹]/g, (digit) => String(digit.charCodeAt(0) & 15))
                .replace(/[٫,]/g, '.');
            if (text === '') return Math.max(0, cashDue());
            const format = scale ? new RegExp('^[0-9]{1,12}(?:\\.[0-9]{1,' + scale + '})?$') : /^[0-9]{1,12}$/;
            return format.test(text) ? asUnits(text) : null;
        };
        const status = (label, units) => {
            const value = document.createElement('bdi');
            value.textContent = formatter.format(units / factor) + (panel.dataset.currency ? ' ' + panel.dataset.currency : '');
            feedback.replaceChildren(document.createTextNode(label + ': '), value);
        };
        let ready = false;
        let submitted = false;
        function update() {
            const entered = parse(amount.value);
            const short = entered !== null && entered < cashDue();
            const nonCashExcess = entered !== null && method.value !== 'cash' && entered > cashDue();
            const eligible = short && entered < outstanding;
            if (options) options.hidden = !eligible;
            if (confirm && !eligible) confirm.checked = false;
            const approved = eligible && confirm?.checked && panel.dataset.customer === '1';
            if (dueDate) dueDate.disabled = !approved;
            intent.value = approved ? 'credit' : 'pay';
            ready = entered !== null && !nonCashExcess && (!short || approved);
            const tender = method.value;
            amountLabel.textContent = panel.dataset[tender + 'Label'];
            amountHelp.textContent = panel.dataset[tender + 'Help'];
            shortNote.hidden = !short || approved;

            if (entered === null) {
                feedback.textContent = panel.dataset.invalidLabel;
            } else if (nonCashExcess) {
                feedback.textContent = panel.dataset.overLabel;
            } else if (short) {
                status(panel.dataset.balanceLabel, eligible ? outstanding - entered : cashDue() - entered);
            } else if (entered > Math.max(0, cashDue())) {
                status(panel.dataset.changeLabel, entered - cashDue());
            } else if (modern && method.value === 'cash') {
                status(panel.dataset.changeLabel, 0);
            } else {
                feedback.textContent = '';
            }
            if (modern) {
                const creditSelected = eligible && entered === 0;
                feedback.classList.toggle('is-error', entered === null || nonCashExcess || short && !approved);
                const due = formatter.format(Math.max(0, cashDue()) / factor) + (panel.dataset.currency ? ' ' + panel.dataset.currency : '');
                const hero = document.getElementById('pos-sale-hero-value');
                const finishAmount = document.getElementById('pos-sale-finish-amount');
                if (hero) hero.querySelector('bdi').textContent = formatter.format(Math.max(0, cashDue()) / factor);
                if (finishAmount) finishAmount.textContent = due;
                for (const button of panel.querySelectorAll('[data-pos-checkout-method]')) {
                    button.setAttribute('aria-pressed', String(!creditSelected && button.dataset.posCheckoutMethod === method.value));
                }
                fullCredit?.setAttribute('aria-pressed', String(creditSelected));
            }
            amount.setAttribute('aria-invalid', String(entered === null));

            for (const button of buttons) {
                button.disabled = !ready || submitted;
                (button.querySelector('[data-checkout-button-label]') || button.querySelector('span')).textContent = approved ? panel.dataset.creditLabel : panel.dataset.payLabel;
            }
        }
        try {
            if (key && !amount.value) {
                const savedMethod = sessionStorage.getItem(key + '.method') || 'cash';
                if ([...method.options].some(option => option.value === savedMethod)) {
                    amount.value = sessionStorage.getItem(key) || '';
                    method.value = savedMethod;
                }
            }
        } catch { /* optional continuity when choosing a customer */ }
        function remember() {
            try {
                if (key) {
                    sessionStorage.setItem(key, amount.value);
                    sessionStorage.setItem(key + '.method', method.value);
                }
            } catch { /* storage is optional */ }
        }
        amount.addEventListener('input', () => { remember(); update(); });
        method.addEventListener('change', () => { remember(); update(); });
        if (modern) {
            for (const button of panel.querySelectorAll('[data-pos-checkout-method]')) {
                button.addEventListener('click', () => {
                    // A prior zero tender means credit; choosing a payment method again
                    // restores exact payment rather than leaving the credit state selected.
                    if (fullCredit?.getAttribute('aria-pressed') === 'true') amount.value = '';
                    if (confirm) confirm.checked = false;
                    method.value = button.dataset.posCheckoutMethod;
                    method.dispatchEvent(new Event('change', {bubbles:true}));
                });
            }
            const more = panel.querySelector('[data-pos-checkout-more]');
            const details = document.getElementById('checkout-other-payments');
            const syncMore = () => {
                panel.classList.toggle('pos-sale-more-open', Boolean(details?.open));
                more?.setAttribute('aria-expanded', String(Boolean(details?.open)));
            };
            details?.addEventListener('toggle', syncMore);
            more?.addEventListener('click', () => { if (details) details.open = !details.open; syncMore(); });
            syncMore();
            document.getElementById('pos-checkout-exact')?.addEventListener('click', () => {
                amount.value = '';
                remember();
                update();
                amount.focus();
            });
        }
        confirm?.addEventListener('change', update);
        fullCredit?.addEventListener('click', () => {
            amount.value = '0';
            if (confirm) confirm.checked = false;
            // A cash-rounded zero balance may still have an outstanding exact
            // amount. Use the enabled non-cash basis for that rare case.
            if (modern && cashDue() <= 0 && outstanding > 0 && [...method.options].some(option => option.value === 'bank')) {
                method.value = 'bank';
            }
            remember();
            update();
            if (options && !options.hidden) {
                if (confirm?.disabled) document.getElementById('customer')?.focus();
                else confirm?.focus();
            }
        });
        panel.querySelector('.pos-checkout-customer')?.addEventListener('click', () => {
            document.getElementById('customer')?.focus();
        });
        form.addEventListener('submit', (event) => {
            if (submitted || !ready) {
                event.preventDefault();
                return;
            }
            submitted = true;
            update();
        });
        pageShow = () => { submitted = false; update(); };
        window.addEventListener('pageshow', pageShow);
        update();
        // Keep the native selector and disclosure usable until all handlers
        // and initial state are successfully installed.
        if (modern) {
            method.tabIndex = -1;
            method.setAttribute('aria-hidden', 'true');
            document.getElementById('checkout-method-label')?.removeAttribute('for');
            panel.dataset.posCheckoutReady = '1';
        }
    }
    return { init };
})();
