/* Thin UI adapter. All edits use the existing register forms and server response. */
window.PosSalesWorkspace = (() => {
    let observer, shortcutListener;
    function mount(root) {
        root.classList.add('pos-sales-enhanced');
        const dialog = root.querySelector('#pos-sale-discount-dialog');
        const value = root.querySelector('#pos-discount-value');
        const type = root.querySelector('#pos-discount-type');
        let discountForm = null;
        let discountTrigger = null;
        const discountLabel = root.querySelector('#pos-discount-label');
        const discountHelp = root.querySelector('#pos-discount-help');
        const discountSuffix = root.querySelector('#pos-discount-suffix');
        const discountError = root.querySelector('#pos-discount-error');
        let decimalSeparator = '.';
        try {
            const locale = dialog?.dataset.numberLocale.replace(/_/g, '-');
            decimalSeparator = new Intl.NumberFormat(locale).formatToParts(1.1)
                .find(part => part.type === 'decimal')?.value || '.';
        } catch { /* default separator for an unsupported locale */ }
        const localNumber = raw => raw.replace('.', decimalSeparator);
        const canonicalNumber = raw => {
            let text = raw.trim().replace(/[٠-٩۰-۹]/g, digit => String(digit.charCodeAt(0) & 15));
            if (decimalSeparator !== '.') text = text.replace(decimalSeparator, '.');
            text = text.replace('٫', '.');
            if (text === '') return '0';
            return /^[0-9]{1,14}(?:\.[0-9]+)?$/.test(text) ? text : null;
        };
        function discountMessage(message) {
            discountError.textContent = message;
            discountError.hidden = !message;
            value.setAttribute('aria-invalid', String(Boolean(message)));
        }
        function describeDiscount() {
            const percent = type.value === '0';
            discountLabel.textContent = percent ? dialog.dataset.percentLabel : dialog.dataset.fixedLabel;
            discountHelp.textContent = percent ? dialog.dataset.percentHelp : dialog.dataset.fixedHelp;
            discountSuffix.textContent = percent ? '%' : dialog.dataset.currency;
            discountMessage('');
        }
        function validateDiscount() {
            const canonical = canonicalNumber(value.value);
            let message = '';
            if (canonical === null) message = dialog.dataset.invalid;
            else if (type.value === '0' && Number(canonical) > 100) message = dialog.dataset.percentMax;
            else if (type.value === '1' && Number(canonical) > Number(discountTrigger?.dataset.discountUnitPrice)) {
                message = dialog.dataset.fixedMax;
            }
            discountMessage(message);
            if (message) {
                value.focus();
                return null;
            }
            return localNumber(canonical);
        }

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
                discountTrigger = target;
                // The rendered button carries the server's canonical decimal;
                // present it without thousands separators in the configured locale.
                value.value = localNumber(target.dataset.discountAmount
                    .replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, ''));
                type.value = discountForm.elements.namedItem('discount_type').value;
                root.querySelector('#pos-discount-product').textContent = target.closest('tr').querySelector('.pos-sale-product-name')?.textContent || '';
                describeDiscount();
                dialog.showModal();
                value.focus();
                value.select();
            } else if (target.matches('[data-pos-discount-cancel]')) {
                dialog.close();
                discountForm = null;
            } else if (target.id === 'pos-discount-apply') {
                if (!discountForm || root.getAttribute('aria-busy') === 'true') return;
                const discount = validateDiscount();
                if (discount === null) return;
                discountForm.elements.namedItem('discount').value = discount;
                discountForm.elements.namedItem('discount_type').value = type.value;
                const form = discountForm;
                dialog.close();
                discountForm = null;
                $(form).submit();
            }
        });
        dialog?.addEventListener('close', () => {
            discountForm = null;
            if (discountTrigger?.isConnected) discountTrigger.focus({ preventScroll: true });
            discountTrigger = null;
        });
        type?.addEventListener('change', describeDiscount);
        value?.addEventListener('input', () => discountMessage(''));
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
