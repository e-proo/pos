(() => {
    const form = document.getElementById('supplier-payment-form');
    if (!form) return;
    const byId = id => document.getElementById(id);
    const disclosure = byId('supplier-first-payment');
    const fields = byId('supplier-payment-fields');
    const applied = byId('supplier-invoice-amount');
    const paid = byId('supplier-amount');
    const method = byId('supplier-method');
    const currency = byId('supplier-currency');
    const foreign = byId('supplier-yereq');
    const drawer = byId('supplier-drawer');
    const submit = byId('supplier-payment-submit');
    const full = byId('supplier-pay-full');
    let lastActualPaid = paid.value;
    let wasSame = false;
    function sync() {
        const active = !disclosure || disclosure.open;
        const cash = method.value === 'cash';
        const foreignOption = [...currency.options].find(option => option.value !== 'YER');
        if (cash) currency.value = 'YER';
        if (foreignOption) foreignOption.disabled = cash;
        const same = currency.value === form.dataset.invoiceCurrency;
        if (same && !wasSame) lastActualPaid = paid.value;
        if (!same && wasSame) paid.value = lastActualPaid;
        if (same) paid.value = applied.value;
        wasSame = same;
        for (const field of fields.querySelectorAll('input,select,button')) field.disabled = !active;
        for (const field of [applied, paid, byId('supplier-payment-date'), byId('supplier-ref')]) field.required = active;
        byId('supplier-paid-currency').textContent = currency.value;
        byId('supplier-paid-field').hidden = same;
        paid.required = active && !same;
        if (foreign) {
            byId('supplier-foreign-field').hidden = currency.value === 'YER';
            foreign.disabled = !active || currency.value === 'YER';
            foreign.required = active && currency.value !== 'YER';
        }
        const cashDetails = byId('supplier-cash-details');
        if (cashDetails) cashDetails.hidden = !cash;
        if (drawer) {
            drawer.disabled = !active || !cash;
            drawer.required = active && cash;
        }
        if (disclosure) {
            byId('supplier-first-payment-mode').value = active ? '1' : '0';
            submit.textContent = active ? submit.dataset.paidLabel : submit.dataset.unpaidLabel;
        }
    }
    full.hidden = false;
    byId('supplier-currency-field').hidden = currency.options.length === 1;
    full.addEventListener('click', () => { applied.value = form.dataset.balance; sync(); applied.focus(); });
    disclosure?.addEventListener('toggle', sync);
    applied.addEventListener('input', sync);
    currency.addEventListener('change', sync);
    method.addEventListener('change', sync);
    form.addEventListener('submit', sync);
    sync();
})();
