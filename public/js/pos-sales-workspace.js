/* Thin UI adapter. All edits use the existing register forms and server response. */
window.PosSalesWorkspace = (() => {
    let observer, shortcutListener;
    function mount(root) {
        root.classList.add('pos-sales-enhanced');
        const dialog = root.querySelector('#pos-sale-discount-dialog');
        const value = root.querySelector('#pos-discount-value');
        const type = root.querySelector('#pos-discount-type');
        let discountForm = null;

        root.addEventListener('click', event => {
            const target = event.target.closest('button');
            if (!target) return;
            if (target.matches('[data-pos-quantity]')) {
                if (root.getAttribute('aria-busy') === 'true') return;
                const stepper = target.closest('.pos-sale-stepper');
                const input = stepper.querySelector('[name="quantity"]');
                const form = input.form;
                if (!form || !form.id.startsWith('cart_')) return;
                // Canonical quantities have at most three decimal places. Use
                // integer milli-units; the server remains the validator.
                const current = Math.round(Number(stepper.dataset.quantityCurrent) * 1000);
                const step = Math.round(Number(stepper.dataset.quantityStep) * 1000);
                const next = current + Number(target.dataset.posQuantity) * step;
                if (!Number.isSafeInteger(next) || next <= 0) return;
                input.value = String(next / 1000);
                $(form).submit();
            } else if (target.matches('[data-pos-discount-line]') && dialog) {
                if (root.getAttribute('aria-busy') === 'true') return;
                discountForm = root.querySelector('#cart_' + target.dataset.posDiscountLine);
                if (!discountForm) return;
                value.value = discountForm.elements.namedItem('discount').value;
                type.value = discountForm.elements.namedItem('discount_type').value;
                root.querySelector('#pos-discount-product').textContent = target.closest('tr').querySelector('.pos-sale-product-name')?.textContent || '';
                dialog.showModal();
                value.focus();
                value.select();
            } else if (target.matches('[data-pos-discount-cancel]')) {
                dialog.close();
                discountForm = null;
            } else if (target.id === 'pos-discount-apply') {
                if (!discountForm || root.getAttribute('aria-busy') === 'true') return;
                discountForm.elements.namedItem('discount').value = value.value;
                discountForm.elements.namedItem('discount_type').value = type.value;
                const form = discountForm;
                dialog.close();
                discountForm = null;
                $(form).submit();
            }
        });
        dialog?.addEventListener('close', () => { discountForm = null; });
        value?.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                root.querySelector('#pos-discount-apply').click();
            }
        });
        if (shortcutListener) document.removeEventListener('keydown', shortcutListener);
        shortcutListener = event => {
            if (!root.isConnected || event.altKey || event.ctrlKey || event.metaKey || document.querySelector('.modal.in, dialog[open]')) return;
            if (event.key === 'F2') {
                event.preventDefault();
                root.querySelector('#item')?.focus();
            } else if (event.key === 'F4') {
                event.preventDefault();
                root.querySelector('#checkout-amount')?.focus();
            } else if (event.key === 'F9') {
                event.preventDefault();
                const finish = root.querySelector('.pos-sale-primary-finish');
                if (finish && !finish.disabled) finish.click();
            }
        };
        document.addEventListener('keydown', shortcutListener);
        observer?.disconnect();
        if ('IntersectionObserver' in window) {
            const summary = root.querySelector('#overall_sale');
            if (summary) {
                observer = new IntersectionObserver(entries => {
                    root.classList.toggle('pos-sale-checkout-visible', entries[0].intersectionRatio > 0.65);
                }, { threshold: [0, .65, 1] });
                observer.observe(summary);
            }
        }
    }
    return { mount };
})();
