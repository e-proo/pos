/* Apply the shared field system to every live POS form, including
 * AJAX-loaded Bootstrap dialogs. No values, names, validation rules, submit
 * handlers or DOM positions are modified. Explicit full forms take priority. */
(() => {
    'use strict';
    const formSelector = 'form';
    const controls = 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="reset"]), select, textarea';
    const compact = '.form-inline, .pos-inline-action, .report-filters, .report-controls, .pos-stock-filter, .pos-credit-filters, .people-activity-filter, .statement-flat-tools, .recv-fx-search, .recv-price-review, .recv-price-picker, [data-pos-register-update], [id^="cart_"], #buttons_form';
    const legacyGroups = 'fieldset, .tab-pane';

    function markLegacyFields(form) {
        form.querySelectorAll(legacyGroups).forEach((group) => {
            if (group.closest('form') !== form) return;
            const children = Array.from(group.children);
            const fields = children.filter((child) => child.matches('.form-group'));
            // Keep data tables, nested layouts, tab shells and unrelated custom
            // workspaces intact. Only simple form groups are a safe grid.
            if (fields.length < 3 || children.some((child) => !child.matches('.form-group, legend, p, ul, .alert, [hidden], #required_fields_message, .error_message_box'))) {
                group.classList.remove('pos-form-legacy-grid');
                fields.forEach((field) => field.classList.remove('pos-form-legacy-span'));
                return;
            }
            group.classList.add('pos-form-legacy-grid');
            fields.forEach((field) => {
                if (field.querySelector('textarea, table, .table-responsive, .checkbox, .radio, [type="checkbox"], [type="radio"], [type="file"], #item_kit_items, [data-pos-unit-profile]') || Array.from(field.children).filter((child) => !child.matches('.control-label, label')).length > 1) {
                    field.classList.add('pos-form-legacy-span');
                }
            });
        });
    }

    function applyClassicDetails(form, variant) {
        if (!variant.startsWith('classic-')) return;
        const required = document.querySelector('meta[name="pos-form-required-message"]')?.content;
        const scope = variant === 'classic-modal' ? form.closest('.modal-body') || form : form;
        if (required) scope.querySelectorAll('#required_fields_message').forEach((note) => {
            if (note.childElementCount === 0 && note.textContent.trim() !== required) {
                note.textContent = required;
            }
        });
        // A second way to cancel should have exactly the same behavior as the
        // existing dialog X; do not bypass close/validation/recovery callbacks.
        if (variant !== 'classic-modal') return;
        const modal = form.closest('.bootstrap-dialog');
        const actions = modal?.querySelector('.bootstrap-dialog-footer-buttons');
        const close = modal?.querySelector('.bootstrap-dialog-close-button button');
        const cancel = document.querySelector('meta[name="pos-form-cancel"]')?.content;
        if (!actions || !close || !cancel || actions.querySelector('.pos-form-cancel')) return;
        const buttons = Array.from(actions.querySelectorAll('button'));
        if (buttons.length !== 1 || !buttons[0].classList.contains('btn-primary')) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-default pos-form-cancel';
        button.textContent = cancel;
        button.addEventListener('click', () => close.click());
        actions.prepend(button);
    }

    function classify(form) {
        if (!(form instanceof HTMLFormElement) || form.classList.contains('pos-form')) return;
        form.classList.add('pos-form-fields');
        let variant = 'standard';
        if (form.id === 'login-form') {
            variant = 'login';
        } else if (!form.querySelector(controls) && !form.querySelector('[form]') && !form.id.startsWith('cart_')) {
            variant = 'action';
        } else if (form.matches(compact) || form.closest('table') || form.closest('.pos-register')) {
            variant = 'compact';
        } else if (form.classList.contains('form-horizontal') && form.closest('.bootstrap-dialog, .modal')) {
            variant = 'classic-modal';
            form.classList.add('pos-form-legacy');
            markLegacyFields(form);
        } else if (form.classList.contains('form-horizontal')) {
            variant = 'classic-page';
            markLegacyFields(form);
        }
        // AJAX capable forms can be moved/replaced. Clear only our own
        // compatibility class when a form is no longer modal.
        if (variant !== 'classic-modal') form.classList.remove('pos-form-legacy');
        form.dataset.posFormVariant = variant;
        applyClassicDetails(form, variant);
    }

    function scan(root) {
        if (root.nodeType === Node.ELEMENT_NODE) {
            if (root.matches(formSelector)) classify(root);
            if (root.matches('input[form], select[form], textarea[form]') && !root.matches('[type="hidden"], [type="submit"], [type="button"], [type="reset"]')) {
                root.classList.add('pos-form-linked-control');
            }
            const containingForm = root.closest(formSelector);
            if (containingForm) classify(containingForm);
            const dialog = root.closest('.bootstrap-dialog');
            if (dialog) dialog.querySelectorAll('form').forEach(classify);
        }
        root.querySelectorAll?.(formSelector).forEach(classify);
        root.querySelectorAll?.('input[form], select[form], textarea[form]').forEach((control) => {
            if (!control.matches('[type="hidden"], [type="submit"], [type="button"], [type="reset"]')) control.classList.add('pos-form-linked-control');
        });
    }

    function start() {
        if (!document.body?.matches('.pos-modern, .pos-login')) return;
        scan(document);
        const observer = new MutationObserver((records) => {
            // Observe child additions only; our class changes cannot loop.
            const roots = new Set();
            records.forEach((record) => record.addedNodes.forEach((node) => {
                if (node.nodeType === Node.ELEMENT_NODE) roots.add(node);
            }));
            roots.forEach((node) => { if (node.isConnected) scan(node); });
        });
        observer.observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
})();
