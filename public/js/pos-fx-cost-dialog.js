(() => {
    const dialog = document.getElementById('fx-cost-source');
    const openButton = document.getElementById('fx-add-source');
    if (!dialog || !openButton) return;

    function open() {
        if (!dialog.open) dialog.showModal();
        const target = dialog.dataset.reviewFocus ? '#fx-margin'
            : dialog.querySelector('[role="alert"]') ? '#fx-item'
            : dialog.querySelector('#fx-invoice-line option:checked')?.value ? '#fx-invoice-line' : '#fx-q';
        (dialog.querySelector(target) || dialog.querySelector('.recv-cost-close button'))?.focus();
    }

    openButton.addEventListener('click', () => {
        if (dialog.dataset.addUrl) location.assign(dialog.dataset.addUrl);
        else open();
    });
    dialog.addEventListener('close', () => (document.getElementById(dialog.dataset.reviewFocus) || openButton).focus());
    if (dialog.dataset.reopen === 'true' || (dialog.dataset.reopen !== 'blocked' && location.hash === '#fx-cost-source')) open();
})();
